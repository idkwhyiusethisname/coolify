<?php

namespace App\Livewire\Server;

use App\Models\Server;
use App\Services\ServerStorage;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * How the disk of a server is used, as one bar split by kind (containers, volumes, images, build
 * cache, Coolify data, other, free), and which container and resource uses how much.
 */
class Storage extends Component
{
    use AuthorizesRequests;

    public Server $server;

    public array $parameters = [];

    #[Locked]
    public array $disk = [];

    #[Locked]
    public array $segments = [];

    #[Locked]
    public array $containers = [];

    #[Locked]
    public array $volumes = [];

    public bool $loaded = false;

    /**
     * Why the last read failed. The bar and lists are empty while it is set, so no old data shows as current.
     */
    #[Locked]
    public ?string $error = null;

    /** containers, resources, or volumes */
    public string $view = 'resources';

    public string $search = '';

    public function mount(string $server_uuid)
    {
        try {
            $this->server = Server::ownedByCurrentTeam()->whereUuid($server_uuid)->firstOrFail();
            $this->authorize('update', $this->server);
            $this->parameters = get_route_parameters();
        } catch (\Throwable) {
            return redirect()->route('server.index');
        }
    }

    public function load(): void
    {
        $this->authorize('update', $this->server);
        try {
            if (! $this->server->isFunctional()) {
                throw new \RuntimeException('The server is not reachable. Validate the server to read its storage.');
            }
            $snapshot = ServerStorage::for($this->server)->snapshot();
            $this->disk = $snapshot['disk'];
            $this->segments = $snapshot['segments'];
            $this->containers = $snapshot['containers'];
            $this->volumes = $snapshot['volumes'];
            $this->error = null;
        } catch (\Throwable $e) {
            $this->disk = [];
            $this->segments = [];
            $this->containers = [];
            $this->volumes = [];
            $this->error = $e->getMessage();
            handleError($e, $this);
        } finally {
            $this->loaded = true;
        }
    }

    public function setView(string $view): void
    {
        if (in_array($view, ['containers', 'resources', 'volumes'], true)) {
            $this->view = $view;
        }
    }

    /**
     * The containers grouped by the resource that runs them, the largest first. Containers
     * without a resource are one row each.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function resourceRows(): Collection
    {
        return collect($this->containers)
            ->groupBy(fn (array $container) => $container['resource']
                ? $container['resource']['type'].':'.($container['resource']['uuid'] ?? $container['resource']['name'])
                : 'container:'.$container['id'])
            ->map(function (Collection $group) {
                $resource = $group->first()['resource'];
                // A volume that two containers of one resource mount counts once.
                $volumeBytes = (int) $group->flatMap(fn ($container) => $container['volumes'])->unique()
                    ->sum(fn ($name) => (int) data_get(collect($this->volumes)->firstWhere('name', $name), 'bytes', 0));
                $writable = (int) $group->sum('writable_bytes');

                return [
                    'key' => $resource ? $resource['type'].'-'.($resource['uuid'] ?? $resource['name']) : 'container-'.$group->first()['id'],
                    'name' => $resource['name'] ?? $group->first()['name'],
                    'detail' => $resource
                        ? collect([$resource['type'], $resource['project'], $resource['environment']])->filter()->implode(' · ')
                        : 'container · '.$group->first()['image'],
                    'link' => $resource['link'] ?? null,
                    'writable_bytes' => $writable,
                    'volume_bytes' => $volumeBytes,
                    'total_bytes' => $writable + $volumeBytes,
                    'count' => $group->count(),
                ];
            })
            ->sortByDesc('total_bytes')
            ->values();
    }

    public function render()
    {
        $rows = match ($this->view) {
            'containers' => collect($this->containers)->map(fn (array $container) => [
                'key' => 'container-'.$container['id'],
                'name' => $container['name'],
                'detail' => collect([$container['resource']['name'] ?? null, $container['image'], $container['state']])->filter()->implode(' · '),
                'link' => $container['resource']['link'] ?? null,
                'writable_bytes' => $container['writable_bytes'],
                'volume_bytes' => $container['volume_bytes'],
                'total_bytes' => $container['total_bytes'],
                'count' => 1,
            ]),
            'volumes' => collect($this->volumes)->map(fn (array $volume) => [
                'key' => 'volume-'.$volume['name'],
                'name' => $volume['name'],
                'detail' => $volume['containers'] === [] ? 'Not used by any container' : 'Used by '.implode(', ', $volume['containers']),
                'link' => null,
                'writable_bytes' => 0,
                'volume_bytes' => $volume['bytes'],
                'total_bytes' => $volume['bytes'],
                'count' => count($volume['containers']),
            ]),
            default => $this->resourceRows(),
        };

        $search = trim($this->search);
        if ($search !== '') {
            $rows = $rows->filter(fn (array $row) => str($row['name'].' '.$row['detail'])->contains($search, ignoreCase: true));
        }

        return view('livewire.server.storage', [
            'rows' => $rows->values(),
            'largest' => max(1, (int) $rows->max('total_bytes')),
        ]);
    }
}
