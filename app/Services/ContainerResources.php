<?php

namespace App\Services;

use App\Models\EnvironmentVariable;
use App\Models\Server;
use App\Models\Service;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Finds the Coolify resource (application, service, or database) that runs a container of a
 * server, from the container labels and name. Loads the resources of the server once.
 */
class ContainerResources
{
    /** Containers of the Coolify instance itself, on the localhost server. */
    public const INSTANCE_CONTAINERS = ['coolify', 'coolify-db', 'coolify-redis', 'coolify-realtime'];

    /** Containers that Coolify runs on every server. */
    private const SYSTEM_CONTAINERS = ['coolify-proxy', 'coolify-sentinel', 'coolify-log-drain', 'coolify-cloudflared'];

    private ?Closure $resolver = null;

    /** @var array<string, array{known: array<int, string>, locked: array<int, string>}> */
    private array $secrets = [];

    public function __construct(private Server $server) {}

    public static function for(Server $server): self
    {
        return new self($server);
    }

    /**
     * Labels as `docker ps --format {{json .}}` prints them. format_docker_labels_to_json() fails on a container without labels.
     */
    public static function labels(string $labels): Collection
    {
        return trim($labels) === '' ? collect() : format_docker_labels_to_json($labels);
    }

    public function isInstanceContainer(string $name): bool
    {
        return $this->server->isLocalhost() && in_array($name, self::INSTANCE_CONTAINERS, true);
    }

    /**
     * @return array{type: string, name: string, uuid: ?string, link: ?string, part: ?string, project: ?string, environment: ?string}|null
     */
    public function resolve(Collection $labels, string $name): ?array
    {
        $owner = $this->owner($labels, $name);

        return $owner === null ? null : $owner['resource'];
    }

    /**
     * The values to redact from the logs and command lines of a container: the environment values
     * and credentials of its resource, as the resource log pages redact them.
     *
     * @return array{known: array<int, string>, locked: array<int, string>}
     */
    public function redactionSecrets(Collection $labels, string $name, bool $resolveRemoteSecrets = true): array
    {
        $owner = $this->owner($labels, $name);
        if ($owner === null || $owner['model'] === null) {
            return ['known' => [], 'locked' => []];
        }
        $key = $owner['model']::class.':'.$owner['model']->getKey().':'.(int) $owner['preview'].':'.(int) $resolveRemoteSecrets;

        return $this->secrets[$key] ??= EnvironmentVariable::logRedactionSecretsFor($owner['model'], includePreview: $owner['preview'], resolveRemoteSecrets: $resolveRemoteSecrets);
    }

    /**
     * @return array{model: ?Model, preview: bool, resource: array<string, mixed>}|null
     */
    private function owner(Collection $labels, string $name): ?array
    {
        $this->resolver ??= $this->resolver();

        return ($this->resolver)($labels, $name);
    }

    private function resolver(): Closure
    {
        $applications = $this->server->applications();
        $databases = $this->server->databases();
        // One query per model class, not one per resource. The database list mixes model classes.
        foreach ([$applications, $databases] as $resources) {
            $resources->groupBy(fn (Model $resource) => $resource::class)
                ->each(fn (Collection $group) => EloquentCollection::make($group->all())->loadMissing('environment.project'));
        }
        $services = Service::query()->where('server_id', $this->server->id)
            ->with(['applications', 'databases', 'environment.project'])
            ->get();

        $describe = fn ($resource, string $type, ?string $part = null, bool $preview = false) => [
            'model' => $resource,
            'preview' => $preview,
            'resource' => [
                'type' => $type,
                'name' => (string) $resource->name,
                'uuid' => (string) $resource->uuid,
                'link' => $resource->link(),
                'part' => $part,
                'project' => data_get($resource, 'environment.project.name'),
                'environment' => data_get($resource, 'environment.name'),
            ],
        ];

        return function (Collection $labels, string $name) use ($applications, $databases, $services, $describe) {
            if (isContainerOfType($labels, 'application') && ($application = resolveContainerOwner($applications, $labels, 'application'))) {
                $pullRequestId = (int) $labels->get('coolify.pullRequestId', 0);

                return $describe($application, 'application', $pullRequestId > 0 ? "Preview #{$pullRequestId}" : null, $pullRequestId > 0);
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
            if ($this->isInstanceContainer($name) || in_array($name, self::SYSTEM_CONTAINERS, true) || $labels->get('coolify.proxy') === 'true') {
                return [
                    'model' => null,
                    'preview' => false,
                    'resource' => ['type' => 'system', 'name' => $name, 'uuid' => null, 'link' => null, 'part' => null, 'project' => null, 'environment' => null],
                ];
            }

            return null;
        };
    }
}
