<?php

namespace App\Livewire\Server;

use App\Models\Server;
use App\Services\ServerProcesses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The containers and host processes of a server with their CPU and memory use, linked to the
 * resources that run them. Command lines and logs can hold secrets, so the page needs the
 * `update` permission on the server (team admins and owners).
 */
class Processes extends Component
{
    use AuthorizesRequests;
    use WithPagination;

    public Server $server;

    public array $parameters = [];

    #[Locked]
    public array $host = [];

    #[Locked]
    public array $containers = [];

    #[Locked]
    public array $processes = [];

    public bool $loaded = false;

    /**
     * Why the last read failed. The tables are empty while it is set, so no old data shows as current.
     */
    #[Locked]
    public ?string $error = null;

    /** containers or processes */
    public string $tab = 'containers';

    public string $search = '';

    /** all, resources (linked to a Coolify resource), or other */
    public string $owner = 'all';

    public bool $showStopped = false;

    public bool $autoRefresh = false;

    /**
     * Column sort such as "cpu_desc".
     */
    public string $sort = 'cpu_desc';

    public int $perPage = 25;

    /**
     * The container or process shown in the investigate panel.
     */
    #[Locked]
    public ?array $investigation = null;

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
                throw new \RuntimeException('The server is not reachable. Validate the server to read its processes.');
            }
            $snapshot = ServerProcesses::for($this->server)->snapshot();
            $this->host = $snapshot['host'];
            $this->containers = $snapshot['containers'];
            $this->processes = $snapshot['processes'];
            $this->error = null;
        } catch (\Throwable $e) {
            $this->host = [];
            $this->containers = [];
            $this->processes = [];
            $this->error = $e->getMessage();
            handleError($e, $this);
        } finally {
            $this->loaded = true;
        }
    }

    public function refreshIfAuto(): void
    {
        if ($this->autoRefresh && $this->investigation === null) {
            $this->load();
        }
    }

    public function setTab(string $tab): void
    {
        if (! in_array($tab, ['containers', 'processes'], true)) {
            return;
        }
        $this->tab = $tab;
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        if (! array_key_exists(str($sort)->beforeLast('_')->value(), $this->sortColumns())
            || ! in_array(str($sort)->afterLast('_')->value(), ['asc', 'desc'], true)) {
            return;
        }
        $this->sort = $sort;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedOwner(): void
    {
        if (! in_array($this->owner, ['all', 'resources', 'other'], true)) {
            $this->owner = 'all';
        }
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->perPage = max(1, min(100, $this->perPage));
        $this->resetPage();
    }

    /**
     * @param  string  $password  Sent by the confirmation modal; this page asks for no password.
     */
    public function containerAction(string $containerId, string $action, string $password = ''): void
    {
        try {
            $this->authorize('update', $this->server);
            $container = collect($this->containers)->firstWhere('id', $containerId);
            if (! $container) {
                throw new \RuntimeException('Unknown container, refresh the page and try again.');
            }
            $context = [
                'team_id' => $this->server->team_id,
                'server_uuid' => $this->server->uuid,
                'server_name' => $this->server->name,
                'container' => $container['name'],
                'action' => $action,
            ];
            auditLog('ui.server.container_action_requested', $context);
            ServerProcesses::for($this->server)->containerAction($containerId, $action);
            auditLog('ui.server.container_action', $context);
            $this->dispatch('success', ucfirst($action)." sent to {$container['name']}.");
            $this->load();
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    /**
     * @param  string  $password  Sent by the confirmation modal; this page asks for no password.
     */
    public function signalProcess(int|string $pid, string $signal = 'TERM', string $password = ''): void
    {
        $pid = (int) $pid;
        try {
            $this->authorize('update', $this->server);
            $process = collect($this->processes)->firstWhere('pid', $pid);
            if (! $process) {
                throw new \RuntimeException('Unknown process, refresh the page and try again.');
            }
            $context = [
                'team_id' => $this->server->team_id,
                'server_uuid' => $this->server->uuid,
                'server_name' => $this->server->name,
                'pid' => $pid,
                'process' => $process['name'],
                'started_at' => $process['started_at'],
                'signal' => $signal,
            ];
            auditLog('ui.server.process_signal_requested', $context);
            // The start time from the snapshot makes the server refuse a PID that another process took since.
            ServerProcesses::for($this->server)->signalProcess($pid, $signal, $process['started_at']);
            auditLog('ui.server.process_signaled', $context);
            $this->dispatch('success', "Sent SIG{$signal} to {$process['name']} ({$pid}).");
            $this->load();
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function investigateContainer(string $containerId): void
    {
        try {
            $this->authorize('update', $this->server);
            $this->investigation = ['kind' => 'container', ...ServerProcesses::for($this->server)->investigateContainer($containerId)];
        } catch (\Throwable $e) {
            $this->investigation = null;
            handleError($e, $this);
        }
    }

    public function investigateProcess(int|string $pid): void
    {
        $pid = (int) $pid;
        try {
            $this->authorize('update', $this->server);
            $this->investigation = ['kind' => 'process', ...ServerProcesses::for($this->server)->investigateProcess($pid)];
        } catch (\Throwable $e) {
            $this->investigation = null;
            handleError($e, $this);
        }
    }

    public function closeInvestigation(): void
    {
        $this->investigation = null;
    }

    /**
     * @return array<string, \Closure(array): mixed>
     */
    private function sortColumns(): array
    {
        return [
            'name' => fn (array $row) => strtolower($row['name']),
            'cpu' => fn (array $row) => $row['cpu_percent'],
            'memory' => fn (array $row) => $row['memory_bytes'],
            'resource' => fn (array $row) => strtolower((string) data_get($row, 'resource.name', '~')),
            'pid' => fn (array $row) => $row['pid'] ?? 0,
            'uptime' => fn (array $row) => $row['elapsed_seconds'] ?? 0,
        ];
    }

    /**
     * The resources on this server with their total CPU and memory, the busiest first.
     *
     * @return Collection<int, array{name: string, type: string, link: ?string, cpu_percent: float, memory_bytes: int, containers: int}>
     */
    private function resourceTotals(): Collection
    {
        return collect($this->containers)
            ->filter(fn (array $container) => $container['state'] === 'running' && $container['resource'] !== null)
            ->groupBy(fn (array $container) => $container['resource']['type'].':'.($container['resource']['uuid'] ?? $container['resource']['name']))
            ->map(fn (Collection $group) => [
                'name' => $group->first()['resource']['name'],
                'type' => $group->first()['resource']['type'],
                'link' => $group->first()['resource']['link'],
                'cpu_percent' => round($group->sum('cpu_percent_of_host'), 2),
                'memory_bytes' => (int) $group->sum('memory_bytes'),
                'containers' => $group->count(),
            ])
            ->sortByDesc(fn (array $row) => [$row['memory_bytes'], $row['cpu_percent']])
            ->values();
    }

    public function render()
    {
        $rows = collect($this->tab === 'processes' ? $this->processes : $this->containers);

        if ($this->tab === 'containers' && ! $this->showStopped) {
            $rows = $rows->where('state', 'running');
        }
        if ($this->owner === 'resources') {
            $rows = $rows->filter(fn (array $row) => $row['resource'] !== null && $row['resource']['type'] !== 'system');
        } elseif ($this->owner === 'other') {
            $rows = $rows->filter(fn (array $row) => $row['resource'] === null || $row['resource']['type'] === 'system');
        }

        $search = trim($this->search);
        if ($search !== '') {
            $rows = $rows->filter(fn (array $row) => str(implode(' ', array_filter([
                $row['name'], $row['command'] ?? null, $row['image'] ?? null, $row['user'] ?? null,
                isset($row['pid']) ? (string) $row['pid'] : null, $row['short_id'] ?? null, $row['container_name'] ?? null,
                data_get($row, 'resource.name'), data_get($row, 'resource.project'),
            ])))->contains($search, ignoreCase: true));
        }

        $column = $this->sortColumns()[str($this->sort)->beforeLast('_')->value()] ?? null;
        if ($column) {
            $rows = $rows->sortBy(fn (array $row) => $column($row), descending: str($this->sort)->endsWith('_desc'));
        }

        $this->perPage = max(1, min(100, $this->perPage));
        $lastPage = max(1, (int) ceil($rows->count() / $this->perPage));
        $page = max(1, min((int) $this->getPage(), $lastPage));
        if ($page !== $this->getPage()) {
            $this->setPage($page);
        }

        $running = collect($this->containers)->where('state', 'running');

        return view('livewire.server.processes', [
            'rows' => new LengthAwarePaginator($rows->forPage($page, $this->perPage)->values(), $rows->count(), $this->perPage, $page),
            'resourceTotals' => $this->resourceTotals(),
            'containerCpuPercent' => round(min(100, $running->sum('cpu_percent_of_host')), 1),
            'containerMemoryBytes' => (int) $running->sum('memory_bytes'),
            'runningCount' => $running->count(),
        ]);
    }
}
