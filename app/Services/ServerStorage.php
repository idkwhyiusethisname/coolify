<?php

namespace App\Services;

use App\Models\Server;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Reads how the disk of a server is used: by container writable layers, Docker volumes, images,
 * build cache, the Coolify data directory, and everything else, and which container uses how much.
 *
 * Image layers can be shared, so the image total comes from `docker system df` and is not split
 * by container. A volume that several containers mount counts for each of them in the
 * per-container list, and once in the totals.
 */
class ServerStorage
{
    public const DATA_DIRECTORY = '/data/coolify';

    private const MARKER = '@@coolify-storage:';

    public function __construct(private Server $server) {}

    public static function for(Server $server): self
    {
        return new self($server);
    }

    /**
     * @return array{
     *     disk: array{size_bytes: int, used_bytes: int, free_bytes: int, mount: ?string, used_percent: float},
     *     segments: list<array{key: string, label: string, bytes: int, percent: float}>,
     *     containers: list<array<string, mixed>>,
     *     volumes: list<array<string, mixed>>,
     * }
     */
    public function snapshot(): array
    {
        $output = instant_remote_process($this->commands(), $this->server, false, timeout: 120);
        if (blank($output)) {
            // Every step ends with `|| true` and prints a marker, so no output means the SSH call failed.
            throw new RuntimeException('Could not read the storage of this server. Check that it is reachable and try again.');
        }
        $sections = $this->sections($output);
        if (array_key_exists('containers-failed', $sections)) {
            throw new RuntimeException('Could not list the containers of this server. Check that Docker is running and try again.');
        }

        $docker = $this->parseDisk($sections['disk-docker'] ?? '');
        $data = $this->parseDisk($sections['disk-data'] ?? '');
        $totals = $this->parseTotals($sections['df'] ?? '');
        $verbose = json_decode(trim($sections['df-verbose'] ?? ''), true) ?: [];

        $volumes = collect(data_get($verbose, 'Volumes') ?? [])
            ->map(fn (array $volume) => [
                'name' => (string) data_get($volume, 'Name'),
                'bytes' => $this->sizeToBytes((string) data_get($volume, 'Size')),
                'links' => (int) data_get($volume, 'Links', 0),
            ])
            ->keyBy('name');

        $containers = $this->parseContainers($sections['containers'] ?? '', collect(data_get($verbose, 'Containers') ?? []), $volumes);

        // Coolify data is counted only when it is on the disk that holds Docker.
        $dataBytes = $data['mount'] !== null && $data['mount'] === $docker['mount']
            ? (int) trim($sections['data'] ?? '0')
            : 0;

        $named = [
            'containers' => ['Containers', $totals['Containers'] ?? (int) collect($containers)->sum('writable_bytes')],
            'volumes' => ['Volumes', $totals['Local Volumes'] ?? (int) $volumes->sum('bytes')],
            'images' => ['Images', $totals['Images'] ?? 0],
            'build_cache' => ['Build cache', $totals['Build Cache'] ?? 0],
            'coolify_data' => ['Coolify data', $dataBytes],
        ];
        $known = array_sum(array_column($named, 1));
        $named['other'] = ['Other', max(0, $docker['used_bytes'] - $known)];

        $segments = collect($named)
            ->map(fn (array $segment, string $key) => [
                'key' => $key,
                'label' => $segment[0],
                'bytes' => (int) $segment[1],
                'percent' => $docker['size_bytes'] > 0 ? round($segment[1] / $docker['size_bytes'] * 100, 2) : 0.0,
            ])
            ->values()
            ->all();

        return [
            'disk' => $docker,
            'segments' => $segments,
            'containers' => $containers,
            'volumes' => $volumes
                ->map(fn (array $volume) => [
                    ...$volume,
                    'containers' => collect($containers)->filter(fn ($container) => in_array($volume['name'], $container['volumes'], true))->pluck('name')->values()->all(),
                ])
                ->sortByDesc('bytes')
                ->values()
                ->all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function commands(): array
    {
        $marker = fn (string $name) => 'echo '.escapeshellarg(self::MARKER.$name);
        $data = escapeshellarg(self::DATA_DIRECTORY);

        return [
            $marker('disk-docker'),
            // Falls back to / when Docker does not answer.
            "df -P -B1 \"$(docker info --format '{{.DockerRootDir}}' 2>/dev/null || echo /)\" | tail -n 1 || true",
            $marker('disk-data'),
            "df -P -B1 {$data} 2>/dev/null | tail -n 1 || true",
            $marker('df'),
            remoteCommandWithTimeout("docker system df --format '{{json .}}'", 60).' || true',
            $marker('df-verbose'),
            remoteCommandWithTimeout("docker system df -v --format '{{json .}}'", 90).' || true',
            $marker('containers'),
            // A failed listing prints its own marker, so it does not read as a server without containers.
            remoteCommandWithTimeout("docker ps -a --no-trunc --format '{{json .}}'", 20).' || echo '.escapeshellarg(self::MARKER.'containers-failed'),
            $marker('data'),
            remoteCommandWithTimeout("du -sx -B1 {$data}", 60)." 2>/dev/null | cut -f1 || true",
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
     * A data line of `df -P -B1`: filesystem, size, used, available, capacity, mount point.
     *
     * @return array{size_bytes: int, used_bytes: int, free_bytes: int, mount: ?string, used_percent: float}
     */
    private function parseDisk(string $section): array
    {
        $fields = preg_split('/\s+/', trim($section), 6);
        if (count($fields) < 6 || ! ctype_digit($fields[1])) {
            return ['size_bytes' => 0, 'used_bytes' => 0, 'free_bytes' => 0, 'mount' => null, 'used_percent' => 0.0];
        }
        $size = (int) $fields[1];
        $used = (int) $fields[2];

        return [
            'size_bytes' => $size,
            'used_bytes' => $used,
            'free_bytes' => (int) $fields[3],
            'mount' => $fields[5],
            'used_percent' => $size > 0 ? round($used / $size * 100, 1) : 0.0,
        ];
    }

    /**
     * Totals of `docker system df` by type: Images, Containers, Local Volumes, Build Cache.
     *
     * @return array<string, int>
     */
    private function parseTotals(string $section): array
    {
        return format_docker_command_output_to_json($section)
            ->mapWithKeys(fn (array $row) => [(string) data_get($row, 'Type') => $this->sizeToBytes((string) data_get($row, 'Size'))])
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $sizes  Containers of `docker system df -v`
     * @param  Collection<string, array{name: string, bytes: int, links: int}>  $volumes
     * @return list<array<string, mixed>>
     */
    private function parseContainers(string $psSection, Collection $sizes, Collection $volumes): array
    {
        $resources = ContainerResources::for($this->server);

        return format_docker_command_output_to_json($psSection)
            ->map(function (array $row) use ($sizes, $volumes, $resources) {
                $id = (string) data_get($row, 'ID');
                $name = ltrim((string) str((string) data_get($row, 'Names'))->before(','), '/');
                $size = $sizes->first(fn ($size) => data_get($size, 'Names') === $name
                    || (filled(data_get($size, 'ID')) && str_starts_with($id, (string) data_get($size, 'ID'))));
                // `docker ps` prints "12.3kB (virtual 300MB)": the first value is the writable layer.
                $writable = $this->sizeToBytes((string) str((string) data_get($size, 'Size', ''))->before(' ('));
                $mounts = collect(explode(',', (string) data_get($row, 'Mounts', '')))
                    ->map(fn ($mount) => trim($mount))
                    ->filter(fn ($mount) => $volumes->has($mount))
                    ->unique()
                    ->values()
                    ->all();
                $volumeBytes = (int) collect($mounts)->sum(fn ($mount) => $volumes[$mount]['bytes']);

                return [
                    'id' => $id,
                    'short_id' => substr($id, 0, 12),
                    'name' => $name,
                    'image' => (string) data_get($row, 'Image'),
                    'state' => (string) data_get($row, 'State'),
                    'writable_bytes' => $writable,
                    'volume_bytes' => $volumeBytes,
                    'total_bytes' => $writable + $volumeBytes,
                    'volumes' => $mounts,
                    'resource' => $resources->resolve(ContainerResources::labels((string) data_get($row, 'Labels', '')), $name),
                ];
            })
            ->sortByDesc('total_bytes')
            ->values()
            ->all();
    }

    /**
     * Docker prints sizes with decimal units ("52.5MB", "1.2GB", "0B") and sometimes binary ones ("1GiB").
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
