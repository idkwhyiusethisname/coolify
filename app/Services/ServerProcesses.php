<?php

namespace App\Services;

use App\Models\Server;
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
    public const INSTANCE_CONTAINERS = ContainerResources::INSTANCE_CONTAINERS;

    private const MARKER = '@@coolify-processes:';

    /** Printed by the signal command when the checks passed and `kill` succeeded. */
    private const SIGNAL_SENT = '@@coolify-signal-sent';

    /** Shown in place of a command line or logs when the remote secrets of the resource could not be fetched. */
    public const HIDDEN_TEXT = '[hidden: the remote secrets of this resource could not be fetched, so this text could not be redacted]';

    /** Start time as `LC_ALL=C ps -o lstart` prints it, with single spaces: "Thu Dec 17 08:00:00 2026". */
    public const STARTED_AT_PATTERN = '/^[A-Z][a-z]{2} [A-Z][a-z]{2} \d{1,2} \d{2}:\d{2}:\d{2} \d{4}$/';

    private ?ContainerResources $resources = null;

    /** @var array<string, array{labels: Collection, name: string}> */
    private array $containerLabels = [];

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
        $output = instant_remote_process($this->snapshotCommands(), $this->server, false, timeout: 60);
        if (blank($output)) {
            // Every step ends with `|| true` and prints a marker, so no output means the SSH call failed.
            throw new RuntimeException('Could not read the processes of this server. Check that it is reachable and try again.');
        }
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
                // A process of a container of this Coolify instance cannot be signaled from here.
                $process['instance'] = (bool) ($container['instance'] ?? false);
                $process['resource'] = $container['resource'] ?? null;
                $process['command'] = $this->redact($process['command'], $container['id'] ?? null);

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

        // One attempt: a retry after a lost answer could restart or stop the container twice.
        instant_remote_process([remoteCommandWithTimeout("docker {$action} ".escapeshellarg($container['id']), 60)], $this->server, timeout: 75, maxAttempts: 1);
    }

    /**
     * Send a signal to one host process: the one that has this PID and this start time. A PID that
     * the host gave to another process since the snapshot is refused, and so is a process of a
     * container of this Coolify instance. The checks and `kill` run in one shell command, so no
     * other process can take the PID between a separate lookup and the signal.
     *
     * @param  string  $startedAt  The `started_at` of the process in the snapshot.
     */
    public function signalProcess(int $pid, string $signal, string $startedAt): void
    {
        if (! in_array($signal, self::SIGNALS, true)) {
            throw new InvalidArgumentException('Unknown signal. Use one of: '.implode(', ', self::SIGNALS).'.');
        }
        if (! preg_match(self::STARTED_AT_PATTERN, $startedAt)) {
            throw new InvalidArgumentException('Enter the started_at of the process as the process list gives it, for example "Thu Dec 17 08:00:00 2026".');
        }
        $this->assertSignalablePid($pid);

        $checks = ["[ \"$(LC_ALL=C ps -o lstart= -p {$pid} | tr -s ' ' | sed 's/^ //')\" = ".escapeshellarg($startedAt).' ]'];
        $protected = $this->protectedContainerIds();
        if ($protected !== []) {
            // grep -c prints 0 only when it read the file and found no match; an unreadable file prints nothing.
            $checks[] = "[ \"$(grep -cE '".implode('|', $protected)."' /proc/{$pid}/cgroup 2>/dev/null)\" = 0 ]";
        }
        $command = implode(' && ', [...$checks, "kill -s {$signal} {$pid}", 'echo '.self::SIGNAL_SENT]).' || true';

        // One attempt: a retry after a lost answer could signal a process that took the PID since.
        $output = instant_remote_process([$command], $this->server, timeout: 30, maxAttempts: 1) ?? '';
        if (! str_contains($output, self::SIGNAL_SENT)) {
            throw new RuntimeException("Process {$pid} was not signaled: it exited or its PID now belongs to another process, it belongs to this Coolify instance, or the server refused the signal. Refresh and try again.");
        }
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

        $inspect = json_decode(trim($sections['inspect'] ?? ''), true);
        if (! is_array($inspect) || data_get($inspect, 'Id') === null) {
            throw new RuntimeException("Could not inspect {$container['name']}. It may have been removed. Refresh and try again.");
        }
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
            'processes' => $topLines->map(function (string $line) use ($container) {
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
                    'command' => $this->redact($parts[6], $container['id']),
                ];
            })->filter()->values()->all(),
            'logs' => $this->redact(rtrim($sections['logs'] ?? ''), $container['id']),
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
            "LC_ALL=C ps -o pid=,ppid=,user:32=,pcpu=,pmem=,rss=,etimes=,lstart=,args= -p {$pid} || true",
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
            "LC_ALL=C ps -o pid=,ppid=,user:32=,pcpu=,pmem=,rss=,etimes=,lstart=,args= --ppid {$pid} || true",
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
        $process['command'] = $this->redact($process['command'], $container['id'] ?? null);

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
            'children' => $this->parseProcesses($sections['children'] ?? '', null)
                ->map(fn (array $child) => [...$child, 'command' => $this->redact($child['command'], $container['id'] ?? null)])
                ->values()
                ->all(),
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
            'LC_ALL=C ps -eo pid=,ppid=,user:32=,pcpu=,pmem=,rss=,etimes=,lstart=,args= --sort=-pcpu | head -n '.self::PROCESS_LIMIT,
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
        $owners = $this->resources();

        return format_docker_command_output_to_json($psSection)
            // The ID goes into the page's click handlers, so only full Docker IDs are kept.
            ->filter(fn (array $row) => preg_match('/^[0-9a-f]{64}$/', (string) data_get($row, 'ID')) === 1)
            ->map(function (array $row) use ($stats, $owners, $host) {
                $id = (string) data_get($row, 'ID');
                $stat = $stats->get($id) ?? $stats->first(fn ($stat) => str_starts_with($id, (string) data_get($stat, 'ID')) && data_get($stat, 'ID') !== '');
                [$memoryUsed, $memoryLimit] = array_pad(array_map('trim', explode('/', (string) data_get($stat, 'MemUsage', ''))), 2, '');
                $name = ltrim((string) str((string) data_get($row, 'Names'))->before(','), '/');
                $running = data_get($row, 'State') === 'running';
                $cpu = $running ? (float) rtrim((string) data_get($stat, 'CPUPerc', '0'), '%') : 0.0;
                $labels = ContainerResources::labels((string) data_get($row, 'Labels', ''));
                $this->containerLabels[$id] = ['labels' => $labels, 'name' => $name];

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
                    'resource' => $owners->resolve($labels, $name),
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
                // pid ppid user pcpu pmem rss etimes, then lstart (5 words), then the command line.
                $parts = preg_split('/\s+/', trim($line), 13);
                if (count($parts) < 13 || ! ctype_digit($parts[0])) {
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
                    'started_at' => implode(' ', array_slice($parts, 7, 5)),
                    'name' => basename((string) strtok($parts[12], ' ')),
                    'command' => $parts[12],
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @param  bool  $strict  Throw when `docker ps` fails, instead of returning no containers.
     * @return Collection<int, array<string, mixed>>
     */
    private function listContainers(bool $strict = false): Collection
    {
        $output = instant_remote_process([remoteCommandWithTimeout("docker ps -a --no-trunc --format '{{json .}}'", 20)], $this->server, $strict, timeout: 35) ?? '';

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
        $matches = $this->listContainers()->filter(fn (array $container) => str_starts_with($container['id'], $containerId));
        if ($matches->isEmpty()) {
            throw new RuntimeException('This container is not on the server anymore. Refresh and try again.');
        }
        if ($matches->count() > 1) {
            throw new InvalidArgumentException('This ID matches more than one container. Enter more of the ID.');
        }

        return $matches->first();
    }

    private function isInstanceContainer(string $name): bool
    {
        return $this->resources()->isInstanceContainer($name);
    }

    private function resources(): ContainerResources
    {
        return $this->resources ??= ContainerResources::for($this->server);
    }

    /**
     * Full IDs of the containers of this Coolify instance, read fresh from the server. On localhost
     * the lookup must succeed and find them, or no signal is sent: a failed `docker ps` must not
     * read as "nothing to protect".
     *
     * @return list<string>
     */
    private function protectedContainerIds(): array
    {
        if (! $this->server->isLocalhost()) {
            return [];
        }

        $ids = $this->listContainers(strict: true)->where('instance', true)->pluck('id')
            ->filter(fn (string $id) => preg_match('/^[0-9a-f]{64}$/', $id) === 1)
            ->values()
            ->all();
        if ($ids === []) {
            throw new RuntimeException('Could not find the containers of this Coolify instance, so no process was signaled. Try again.');
        }

        return $ids;
    }

    /**
     * Hide the environment values and credentials of the container's resource, as the resource
     * log pages do. Text of a container without a resource is returned as it is. When a remote
     * secret of the resource cannot be fetched, its value cannot be found in the text, so the
     * whole text is hidden.
     */
    private function redact(string $text, ?string $containerId): string
    {
        $container = $containerId !== null ? ($this->containerLabels[$containerId] ?? null) : null;
        if ($container === null || $text === '') {
            return $text;
        }
        $secrets = $this->resources()->redactionSecrets($container['labels'], $container['name']);
        if (($secrets['unresolved'] ?? []) !== []) {
            return self::HIDDEN_TEXT;
        }

        return sanitizeLogsForExport($text, $secrets);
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
