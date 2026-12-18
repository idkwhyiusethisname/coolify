<?php

namespace App\Services;

use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reads the containers and host processes of a server with their CPU and memory use, links each
 * one to the Coolify resource that runs it, and stops or signals them.
 *
 * One SSH call reads everything for a snapshot. Its sections are separated by marker lines, so a
 * failing part (for example `docker stats` on a busy daemon) leaves the other sections usable.
 */
class ServerProcesses
{
    public const CONTAINER_ACTIONS = ['start', 'stop', 'restart', 'kill'];

    public const SIGNALS = ['TERM', 'KILL'];

    /** Host processes read per snapshot, the busiest first. */
    public const PROCESS_LIMIT = 300;

    /** Containers of the Coolify instance itself. Stopping them from Coolify stops this page too. */
    public const INSTANCE_CONTAINERS = ['coolify', 'coolify-db', 'coolify-redis', 'coolify-realtime'];

    private const MARKER = '@@coolify-processes:';

    public function __construct(private Server $server) {}

    public static function for(Server $server): self
    {
        return new self($server);
    }

    /**
     * @return array{
     *     host: array{cpu_count: int, cpu_percent: float, memory_total_bytes: int, memory_used_bytes: int, memory_percent: float, load: array<int, float>},
     *     containers: list<array<string, mixed>>,
     *     processes: list<array<string, mixed>>,
     * }
     */
    public function snapshot(): array
    {
        $output = instant_remote_process($this->snapshotCommands(), $this->server, false, timeout: 60) ?? '';
        $sections = $this->sections($output);

        $host = $this->parseHost($sections['host'] ?? '');
        $containerIdByPid = $this->parseCgroups($sections['cgroups'] ?? '');
        $containers = $this->parseContainers($sections['containers'] ?? '', $sections['stats'] ?? '', $host);
        $containersById = collect($containers)->keyBy('id');

        $processes = $this->parseProcesses($sections['processes'] ?? '', $host)
            ->map(function (array $process) use ($containerIdByPid, $containersById) {
                $container = $containersById->get($containerIdByPid[$process['pid']] ?? '');
                $process['container_id'] = $container['id'] ?? null;
                $process['container_name'] = $container['name'] ?? null;
                $process['resource'] = $container['resource'] ?? null;

                return $process;
            })
            ->values()
            ->all();

        return [
            'host' => $host,
            'containers' => $containers,
            'processes' => $processes,
        ];
    }

    /**
     * Start, stop, restart, or kill one container.
     */
    public function containerAction(string $containerId, string $action): void
    {
        if (! in_array($action, self::CONTAINER_ACTIONS, true)) {
            throw new InvalidArgumentException('Unknown action. Use one of: '.implode(', ', self::CONTAINER_ACTIONS).'.');
        }
        $container = $this->findContainer($containerId);
        if ($this->isInstanceContainer($container['name'])) {
            throw new RuntimeException("{$container['name']} runs this Coolify instance and cannot be changed from here.");
        }

        instant_remote_process([remoteCommandWithTimeout("docker {$action} ".escapeshellarg($container['id']), 60)], $this->server, timeout: 75);
    }

    /**
     * Send a signal to one host process.
     */
    public function signalProcess(int $pid, string $signal): void
    {
        if (! in_array($signal, self::SIGNALS, true)) {
            throw new InvalidArgumentException('Unknown signal. Use one of: '.implode(', ', self::SIGNALS).'.');
        }
        $this->assertSignalablePid($pid);

        instant_remote_process(["kill -s {$signal} {$pid}"], $this->server);
    }

    /**
     * Details, recent logs, and the processes inside one container.
     *
     * @return array<string, mixed>
     */
    public function investigateContainer(string $containerId, int $logLines = 100): array
    {
        $container = $this->findContainer($containerId);
        $id = escapeshellarg($container['id']);
        $logLines = max(1, min(1000, $logLines));

        $output = instant_remote_process([
            'echo '.escapeshellarg(self::MARKER.'inspect'),
            remoteCommandWithTimeout("docker inspect --format '{{json .}}' {$id}", 20).' || true',
            'echo '.escapeshellarg(self::MARKER.'top'),
            remoteCommandWithTimeout("docker top {$id} -eo pid,user,pcpu,pmem,rss,etimes,args", 20).' 2>/dev/null || true',
            'echo '.escapeshellarg(self::MARKER.'logs'),
            remoteCommandWithTimeout("docker logs --tail {$logLines} --timestamps {$id}", 20).' 2>&1 || true',
        ], $this->server, false, timeout: 75) ?? '';
        $sections = $this->sections($output);

        $inspect = json_decode(trim($sections['inspect'] ?? ''), true) ?: [];
        $topLines = collect(explode("\n", trim($sections['top'] ?? '')))->filter()->slice(1);

        return [
            ...$container,
            'started_at' => data_get($inspect, 'State.StartedAt'),
            'finished_at' => data_get($inspect, 'State.FinishedAt'),
            'exit_code' => data_get($inspect, 'State.ExitCode'),
            'oom_killed' => (bool) data_get($inspect, 'State.OOMKilled', false),
            'health' => data_get($inspect, 'State.Health.Status'),
            'restart_count' => (int) data_get($inspect, 'RestartCount', 0),
            'restart_policy' => data_get($inspect, 'HostConfig.RestartPolicy.Name'),
            'memory_limit_configured_bytes' => (int) data_get($inspect, 'HostConfig.Memory', 0) ?: null,
            'cpu_limit' => ($nanoCpus = (int) data_get($inspect, 'HostConfig.NanoCpus', 0)) > 0 ? round($nanoCpus / 1e9, 2) : null,
            'ports' => collect(data_get($inspect, 'NetworkSettings.Ports') ?? [])
                ->map(fn ($bindings, $port) => collect($bindings ?? [])->map(fn ($binding) => data_get($binding, 'HostIp').':'.data_get($binding, 'HostPort').' -> '.$port)->all() ?: [$port])
                ->flatten()->values()->all(),
            'networks' => array_keys(data_get($inspect, 'NetworkSettings.Networks') ?? []),
            'processes' => $topLines->map(function (string $line) {
                $parts = preg_split('/\s+/', trim($line), 7);
                if (count($parts) < 7) {
                    return null;
                }

                return [
                    'pid' => (int) $parts[0],
                    'user' => $parts[1],
                    'cpu_percent' => (float) $parts[2],
                    'memory_percent' => (float) $parts[3],
                    'memory_bytes' => (int) $parts[4] * 1024,
                    'elapsed_seconds' => (int) $parts[5],
                    'command' => $parts[6],
                ];
            })->filter()->values()->all(),
            'logs' => rtrim($sections['logs'] ?? ''),
        ];
    }

    /**
     * Details of one host process: its state, memory, executable, working directory, open files,
     * children, and the container it belongs to. The environment is not read: it can hold secrets.
     *
     * @return array<string, mixed>
     */
    public function investigateProcess(int $pid): array
    {
        $this->assertValidPid($pid);
        $output = instant_remote_process([
            'echo '.escapeshellarg(self::MARKER.'ps'),
            "ps -o pid=,ppid=,user:32=,pcpu=,pmem=,rss=,etimes=,args= -p {$pid} || true",
            'echo '.escapeshellarg(self::MARKER.'status'),
            "cat /proc/{$pid}/status 2>/dev/null || true",
            'echo '.escapeshellarg(self::MARKER.'exe'),
            "readlink /proc/{$pid}/exe 2>/dev/null || true",
            'echo '.escapeshellarg(self::MARKER.'cwd'),
            "readlink /proc/{$pid}/cwd 2>/dev/null || true",
            'echo '.escapeshellarg(self::MARKER.'fds'),
            "ls /proc/{$pid}/fd 2>/dev/null || true",
            'echo '.escapeshellarg(self::MARKER.'cgroup'),
            "cat /proc/{$pid}/cgroup 2>/dev/null || true",
            'echo '.escapeshellarg(self::MARKER.'children'),
            "ps -o pid=,ppid=,user:32=,pcpu=,pmem=,rss=,etimes=,args= --ppid {$pid} || true",
        ], $this->server, false, timeout: 45) ?? '';
        $sections = $this->sections($output);

        $process = $this->parseProcesses($sections['ps'] ?? '', null)->first();
        if (! $process) {
            throw new RuntimeException("Process {$pid} is not running on this server.");
        }

        $status = collect(explode("\n", $sections['status'] ?? ''))
            ->mapWithKeys(function (string $line) {
                [$key, $value] = array_pad(explode(':', $line, 2), 2, '');

                return [trim($key) => trim($value)];
            });
        $kilobytes = fn (string $key) => ($value = (int) $status->get($key, 0)) > 0 ? $value * 1024 : null;

        $containerId = preg_match('/docker[-\/]([0-9a-f]{64})/', $sections['cgroup'] ?? '', $matches) ? $matches[1] : null;
        $container = $containerId ? $this->listContainers()->firstWhere('id', $containerId) : null;

        return [
            ...$process,
            'parent_pid' => (int) $status->get('PPid', 0),
            'state' => $status->get('State'),
            'threads' => (int) $status->get('Threads', 0),
            'memory_peak_bytes' => $kilobytes('VmPeak'),
            'memory_swap_bytes' => $kilobytes('VmSwap'),
            'executable' => trim($sections['exe'] ?? '') ?: null,
            'working_directory' => trim($sections['cwd'] ?? '') ?: null,
            'open_files' => collect(explode("\n", trim($sections['fds'] ?? '')))->filter(fn ($line) => $line !== '')->count(),
            'container_id' => $container['id'] ?? null,
            'container_name' => $container['name'] ?? null,
            'resource' => $container['resource'] ?? null,
            'children' => $this->parseProcesses($sections['children'] ?? '', null)->values()->all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function snapshotCommands(): array
    {
        $marker = fn (string $name) => 'echo '.escapeshellarg(self::MARKER.$name);

        return [
            $marker('host'),
            'nproc || true',
            "awk '/^MemTotal:|^MemAvailable:/ {print $2}' /proc/meminfo || true",
            'cat /proc/loadavg || true',
            // Two samples one second apart give the current CPU use of the whole server.
            'head -n 1 /proc/stat || true',
            'sleep 1',
            'head -n 1 /proc/stat || true',
            $marker('containers'),
            remoteCommandWithTimeout("docker ps -a --no-trunc --format '{{json .}}'", 20).' || true',
            $marker('stats'),
            remoteCommandWithTimeout("docker stats --no-stream --no-trunc --format '{{json .}}'", 25).' || true',
            $marker('processes'),
            'ps -eo pid=,ppid=,user:32=,pcpu=,pmem=,rss=,etimes=,args= --sort=-pcpu | head -n '.self::PROCESS_LIMIT,
            $marker('cgroups'),
            "grep -s -o -m1 -E 'docker[-/][0-9a-f]{64}' /proc/[0-9]*/cgroup || true",
        ];
    }

    /**
     * @return array<string, string>
     */
    private function sections(string $output): array
    {
        $sections = [];
        $current = null;
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, self::MARKER)) {
                $current = trim(substr($line, strlen(self::MARKER)));
                $sections[$current] = '';

                continue;
            }
            if ($current !== null) {
                $sections[$current] .= $line."\n";
            }
        }

        return $sections;
    }

    /**
     * @return array{cpu_count: int, cpu_percent: float, memory_total_bytes: int, memory_used_bytes: int, memory_percent: float, load: array<int, float>}
     */
    private function parseHost(string $section): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $section)), fn ($line) => $line !== ''));
        $cpuCount = max(1, (int) ($lines[0] ?? 1));
        $total = (int) ($lines[1] ?? 0) * 1024;
        $available = (int) ($lines[2] ?? 0) * 1024;
        $used = max(0, $total - $available);
        $load = array_map('floatval', array_slice(preg_split('/\s+/', $lines[3] ?? '') ?: [], 0, 3));

        return [
            'cpu_count' => $cpuCount,
            'cpu_percent' => $this->cpuPercent($lines[4] ?? '', $lines[5] ?? ''),
            'memory_total_bytes' => $total,
            'memory_used_bytes' => $used,
            'memory_percent' => $total > 0 ? round($used / $total * 100, 1) : 0.0,
            'load' => $load,
        ];
    }

    /**
     * CPU use between two `cpu` lines of /proc/stat. Idle time is the idle and iowait columns.
     */
    private function cpuPercent(string $first, string $second): float
    {
        $ticks = function (string $line): ?array {
            $fields = preg_split('/\s+/', trim($line));
            if (($fields[0] ?? '') !== 'cpu' || count($fields) < 6) {
                return null;
            }
            $values = array_map('intval', array_slice($fields, 1, 8));

            return ['total' => array_sum($values), 'idle' => $values[3] + $values[4]];
        };
        $before = $ticks($first);
        $after = $ticks($second);
        if ($before === null || $after === null || $after['total'] <= $before['total']) {
            return 0.0;
        }
        $total = $after['total'] - $before['total'];

        return round(max(0, min(100, ($total - ($after['idle'] - $before['idle'])) / $total * 100)), 1);
    }

    /**
     * @return array<int, string> host PID => full container ID
     */
    private function parseCgroups(string $section): array
    {
        preg_match_all('#/proc/(\d+)/cgroup:docker[-/]([0-9a-f]{64})#', $section, $matches, PREG_SET_ORDER);

        return collect($matches)->mapWithKeys(fn ($match) => [(int) $match[1] => $match[2]])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseContainers(string $psSection, string $statsSection, array $host): array
    {
        $stats = format_docker_command_output_to_json($statsSection)->keyBy(fn ($row) => (string) data_get($row, 'ID'));
        $owners = $this->ownerResolver();

        return format_docker_command_output_to_json($psSection)
            ->map(function (array $row) use ($stats, $owners, $host) {
                $id = (string) data_get($row, 'ID');
                $stat = $stats->get($id) ?? $stats->first(fn ($stat) => str_starts_with($id, (string) data_get($stat, 'ID')) && data_get($stat, 'ID') !== '');
                [$memoryUsed, $memoryLimit] = array_pad(array_map('trim', explode('/', (string) data_get($stat, 'MemUsage', ''))), 2, '');
                $name = ltrim((string) str((string) data_get($row, 'Names'))->before(','), '/');
                $running = data_get($row, 'State') === 'running';
                $cpu = $running ? (float) rtrim((string) data_get($stat, 'CPUPerc', '0'), '%') : 0.0;

                return [
                    'id' => $id,
                    'short_id' => substr($id, 0, 12),
                    'name' => $name,
                    'image' => (string) data_get($row, 'Image'),
                    'state' => (string) data_get($row, 'State'),
                    'status' => (string) data_get($row, 'Status'),
                    'cpu_percent' => round($cpu, 2),
                    // `docker stats` gives 100% per core; this is the share of the whole server.
                    'cpu_percent_of_host' => round(min(100, $cpu / max(1, $host['cpu_count'])), 2),
                    'memory_bytes' => $running ? $this->sizeToBytes($memoryUsed) : 0,
                    'memory_limit_bytes' => $running ? $this->sizeToBytes($memoryLimit) : 0,
                    'memory_percent' => $running ? round((float) rtrim((string) data_get($stat, 'MemPerc', '0'), '%'), 2) : 0.0,
                    'memory_percent_of_host' => $running && $host['memory_total_bytes'] > 0
                        ? round($this->sizeToBytes($memoryUsed) / $host['memory_total_bytes'] * 100, 2)
                        : 0.0,
                    'instance' => $this->isInstanceContainer($name),
                    'resource' => $owners($this->labels((string) data_get($row, 'Labels', '')), $name),
                ];
            })
            ->sortByDesc(fn (array $container) => [$container['state'] === 'running', $container['cpu_percent'], $container['memory_bytes']])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function parseProcesses(string $section, ?array $host): Collection
    {
        return collect(explode("\n", $section))
            ->map(function (string $line) use ($host) {
                $parts = preg_split('/\s+/', trim($line), 8);
                if (count($parts) < 8 || ! ctype_digit($parts[0])) {
                    return null;
                }
                $rss = (int) $parts[5] * 1024;
                $cpu = (float) $parts[3];

                return [
                    'pid' => (int) $parts[0],
                    'parent_pid' => (int) $parts[1],
                    'user' => $parts[2],
                    // `ps` gives 100% per core, averaged over the lifetime of the process.
                    'cpu_percent' => $host ? round(min(100, $cpu / max(1, $host['cpu_count'])), 2) : $cpu,
                    'memory_percent' => (float) $parts[4],
                    'memory_bytes' => $rss,
                    'elapsed_seconds' => (int) $parts[6],
                    'name' => basename((string) strtok($parts[7], ' ')),
                    'command' => $parts[7],
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * A closure that finds the resource of a container from its labels and name.
     *
     * @return \Closure(Collection, string): ?array{type: string, name: string, uuid: ?string, link: ?string, part: ?string, project: ?string, environment: ?string}
     */
    private function ownerResolver(): \Closure
    {
        $applications = $this->server->applications()->each->loadMissing('environment.project');
        $databases = $this->server->databases()->each->loadMissing('environment.project');
        $services = Service::query()->where('server_id', $this->server->id)
            ->with(['applications', 'databases', 'environment.project'])
            ->get();

        $describe = fn ($resource, string $type, ?string $part = null) => [
            'type' => $type,
            'name' => (string) $resource->name,
            'uuid' => (string) $resource->uuid,
            'link' => $resource->link(),
            'part' => $part,
            'project' => data_get($resource, 'environment.project.name'),
            'environment' => data_get($resource, 'environment.name'),
        ];

        return function (Collection $labels, string $name) use ($applications, $databases, $services, $describe) {
            if (isContainerOfType($labels, 'application') && ($application = resolveContainerOwner($applications, $labels, 'application'))) {
                $pullRequestId = (int) $labels->get('coolify.pullRequestId', 0);

                return $describe($application, 'application', $pullRequestId > 0 ? "Preview #{$pullRequestId}" : null);
            }
            if ($labels->get('coolify.type') === 'service') {
                [$service, , $part] = resolveServiceContainerOwner($services, $labels);
                if ($service) {
                    return $describe($service, 'service', $part?->name);
                }
            }
            $database = resolveContainerOwner($databases, $labels, 'database') ?? $databases->firstWhere('uuid', $name);
            if ($database) {
                return $describe($database, 'database');
            }
            if ($this->isInstanceContainer($name) || in_array($name, ['coolify-proxy', 'coolify-sentinel', 'coolify-log-drain', 'coolify-cloudflared'], true)
                || $labels->get('coolify.proxy') === 'true') {
                return ['type' => 'system', 'name' => $name, 'uuid' => null, 'link' => null, 'part' => null, 'project' => null, 'environment' => null];
            }

            return null;
        };
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function listContainers(): Collection
    {
        $output = instant_remote_process([remoteCommandWithTimeout("docker ps -a --no-trunc --format '{{json .}}'", 20)], $this->server, false, timeout: 35) ?? '';

        return collect($this->parseContainers($output, '', ['cpu_count' => 1, 'memory_total_bytes' => 0]));
    }

    /**
     * @return array<string, mixed>
     */
    private function findContainer(string $containerId): array
    {
        if (! preg_match('/^[0-9a-f]{12,64}$/', $containerId)) {
            throw new InvalidArgumentException('Enter a container ID: 12 to 64 hexadecimal characters.');
        }
        $container = $this->listContainers()->first(fn (array $container) => str_starts_with($container['id'], $containerId));
        if (! $container) {
            throw new RuntimeException('This container is not on the server anymore. Refresh and try again.');
        }

        return $container;
    }

    /**
     * Labels of `docker ps --format {{json .}}`. format_docker_labels_to_json() fails on a container without labels.
     */
    private function labels(string $labels): Collection
    {
        return trim($labels) === '' ? collect() : format_docker_labels_to_json($labels);
    }

    private function isInstanceContainer(string $name): bool
    {
        return $this->server->isLocalhost() && in_array($name, self::INSTANCE_CONTAINERS, true);
    }

    private function assertValidPid(int $pid): void
    {
        if ($pid < 1 || $pid > 4194304) {
            throw new InvalidArgumentException('Enter a process ID between 1 and 4194304.');
        }
    }

    private function assertSignalablePid(int $pid): void
    {
        $this->assertValidPid($pid);
        if ($pid === 1) {
            throw new RuntimeException('Process 1 is the init system of the server and cannot be stopped from here.');
        }
    }

    /**
     * Docker prints memory with binary units ("12.5MiB / 1.94GiB") and sometimes decimal ones ("1.2GB").
     */
    private function sizeToBytes(string $size): int
    {
        if (! preg_match('/^([\d.]+)\s*([kKMGTP]?)(i?)B$/', trim($size), $matches)) {
            return 0;
        }
        $base = $matches[3] === 'i' ? 1024 : 1000;
        $exponent = $matches[2] === '' ? 0 : strpos('KMGTP', strtoupper($matches[2])) + 1;

        return (int) round((float) $matches[1] * $base ** $exponent);
    }
}
