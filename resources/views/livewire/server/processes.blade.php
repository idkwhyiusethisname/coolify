<div wire:init="load" @if ($autoRefresh) wire:poll.10s="refreshIfAuto" @endif>
    <x-slot:title>
        {{ data_get_str($server, 'name')->limit(10) }} > Processes | Coolify
    </x-slot>

    <livewire:server.navbar :server="$server" />

    <div
        class="server-settings-workspace application-settings-workspace mt-4 grid w-full max-w-none min-w-0 gap-8 lg:mt-0 xl:grid-cols-[210px_minmax(0,1fr)] xl:gap-8">
        <x-server.sidebar :server="$server" activeMenu="processes" />

        <div class="application-settings-form flex w-full min-w-0 flex-col gap-6">
            {{-- Server totals --}}
            <x-application.settings-section id="server-processes-usage-section" title="Usage"
                helper="CPU and memory of the whole server, of all running containers, and of each resource. CPU of a process is its share of all cores.">
                <x-slot:actions>
                    <label class="flex cursor-pointer items-center gap-1.5 text-[12px] text-neutral-600 dark:text-fg-dim">
                        <input type="checkbox" wire:model.live="autoRefresh" class="rounded border-neutral-300 dark:border-white/20">
                        Auto refresh (10s)
                    </label>
                    <x-forms.button wire:click="load">
                        <x-reicon name="refresh" class="size-3.5" />
                        Refresh
                    </x-forms.button>
                </x-slot:actions>

                @if (!$loaded)
                    <div role="status">
                        <span class="sr-only">Reading processes from the server</span>
                        <x-skeleton.table flush :rows="3" />
                    </div>
                @elseif ($error !== null || $host === [])
                    <x-empty size="sm" title="Could not read usage" :description="$error ?? 'The server did not answer. Check that it is reachable and refresh.'" icon-name="graph" />
                @else
                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="flex flex-col gap-1">
                            <div class="flex items-baseline justify-between text-[12px]">
                                <span class="font-medium text-neutral-950 dark:text-fg">Server CPU</span>
                                <span class="text-neutral-500 dark:text-fg-faint">
                                    {{ $host['cpu_count'] }} {{ Str::plural('core', $host['cpu_count']) }}
                                    @if (count($host['load']) === 3)
                                        · load {{ implode(' / ', $host['load']) }}
                                    @endif
                                </span>
                            </div>
                            <x-usage-bar size="md" label="Server CPU" :percent="$host['cpu_percent']" />
                        </div>
                        <div class="flex flex-col gap-1">
                            <div class="flex items-baseline justify-between text-[12px]">
                                <span class="font-medium text-neutral-950 dark:text-fg">Server memory</span>
                                <span class="text-neutral-500 dark:text-fg-faint">
                                    {{ formatBytes($host['memory_used_bytes'], 1) }} of {{ formatBytes($host['memory_total_bytes'], 1) }}
                                </span>
                            </div>
                            <x-usage-bar size="md" label="Server memory" :percent="$host['memory_percent']" />
                        </div>
                        <div class="flex flex-col gap-1">
                            <div class="flex items-baseline justify-between text-[12px]">
                                <span class="font-medium text-neutral-950 dark:text-fg">Containers CPU</span>
                                <span class="text-neutral-500 dark:text-fg-faint">{{ $runningCount }} running</span>
                            </div>
                            <x-usage-bar size="md" label="CPU of all containers" :percent="$containerCpuPercent" />
                        </div>
                        <div class="flex flex-col gap-1">
                            <div class="flex items-baseline justify-between text-[12px]">
                                <span class="font-medium text-neutral-950 dark:text-fg">Containers memory</span>
                                <span class="text-neutral-500 dark:text-fg-faint">{{ formatBytes($containerMemoryBytes, 1) }}</span>
                            </div>
                            <x-usage-bar size="md" label="Memory of all containers"
                                :percent="$host['memory_total_bytes'] > 0 ? $containerMemoryBytes / $host['memory_total_bytes'] * 100 : 0" />
                        </div>
                    </div>

                    @if ($resourceTotals->isNotEmpty())
                        <div class="mt-5">
                            <h4 class="mb-2 text-[12px] font-medium text-neutral-950 dark:text-fg">By resource</h4>
                            <div class="flex flex-col divide-y divide-neutral-200 dark:divide-white/[0.08]">
                                @foreach ($resourceTotals as $total)
                                    <div wire:key="total-{{ $total['type'] }}-{{ $total['name'] }}"
                                        class="grid grid-cols-[minmax(8rem,1fr)_minmax(8rem,1fr)_minmax(8rem,1fr)] items-center gap-4 py-2">
                                        <div class="flex min-w-0 items-center gap-1.5 text-[12px]">
                                            @if ($total['link'])
                                                <a href="{{ $total['link'] }}" wire:navigate class="truncate font-medium text-neutral-950 hover:underline dark:text-fg">{{ $total['name'] }}</a>
                                            @else
                                                <span class="truncate font-medium text-neutral-950 dark:text-fg">{{ $total['name'] }}</span>
                                            @endif
                                            <span class="shrink-0 text-[11px] text-neutral-500 dark:text-fg-faint">{{ $total['type'] }} · {{ $total['containers'] }}</span>
                                        </div>
                                        <x-usage-bar :label="'CPU of ' . $total['name']" :percent="$total['cpu_percent']" />
                                        <x-usage-bar :label="'Memory of ' . $total['name']"
                                            :percent="$host['memory_total_bytes'] > 0 ? $total['memory_bytes'] / $host['memory_total_bytes'] * 100 : 0"
                                            :value="formatBytes($total['memory_bytes'], 1)" />
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endif
            </x-application.settings-section>

            {{-- Containers and host processes --}}
            <x-application.settings-section id="server-processes-section" title="Processes"
                helper="Containers show their current use from docker stats. Host processes show CPU averaged since they started, the busiest {{ \App\Services\ServerProcesses::PROCESS_LIMIT }} first."
                flush>
                <div class="flex flex-wrap items-center gap-3 border-b border-neutral-200 p-3 dark:border-white/[0.08]">
                    <div role="tablist" class="flex gap-1">
                        @foreach (['containers' => 'Containers (' . count($containers) . ')', 'processes' => 'Host processes (' . count($processes) . ')'] as $key => $tabLabel)
                            <button type="button" role="tab" wire:click="setTab('{{ $key }}')"
                                aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                                @class([
                                    'rounded-md px-2.5 py-1 text-[12px] font-medium transition-colors',
                                    'bg-neutral-100 text-neutral-950 dark:bg-white/[0.08] dark:text-fg' => $tab === $key,
                                    'text-neutral-500 hover:text-neutral-950 dark:text-fg-faint dark:hover:text-fg' => $tab !== $key,
                                ])>{{ $tabLabel }}</button>
                        @endforeach
                    </div>
                    <div class="relative w-full max-w-xs">
                        <x-reicon name="search"
                            class="pointer-events-none absolute top-1/2 left-2.5 z-10 size-3.5 -translate-y-1/2 text-neutral-400 dark:text-fg-faint" />
                        <input wire:model.live.debounce.300ms="search" type="search"
                            placeholder="Search by name, command, PID or resource" aria-label="Search processes"
                            class="h-8! w-full rounded-lg! border-neutral-200! bg-white! py-0! pr-8! pl-8! text-[12px]! shadow-none! placeholder:text-neutral-400 focus:border-accent! focus:ring-0! dark:border-white/[0.08]! dark:bg-white/[0.035]! dark:text-fg! dark:placeholder:text-fg-faint">
                    </div>
                    <select wire:model.live="owner" aria-label="Filter by owner"
                        class="h-8 rounded-lg border-neutral-200 py-0 text-[12px] dark:border-white/[0.08] dark:bg-white/[0.035] dark:text-fg">
                        <option value="all">All</option>
                        <option value="resources">Linked to a resource</option>
                        <option value="other">Not linked</option>
                    </select>
                    @if ($tab === 'containers')
                        <label class="flex cursor-pointer items-center gap-1.5 text-[12px] text-neutral-600 dark:text-fg-dim">
                            <input type="checkbox" wire:model.live="showStopped" class="rounded border-neutral-300 dark:border-white/20">
                            Show stopped
                        </label>
                    @endif
                </div>

                @if (!$loaded)
                    <div role="status">
                        <span class="sr-only">Reading processes from the server</span>
                        <x-skeleton.table flush :rows="8" />
                    </div>
                @elseif ($rows->isEmpty())
                    <div class="p-6">
                        <x-empty size="sm" :title="$error !== null ? 'Could not read the server' : (trim($search) !== '' ? 'No matching processes' : 'Nothing to show')"
                            :description="$error ?? 'Try another search or filter, or refresh.'" icon-name="layers" />
                    </div>
                @else
                    <div class="data-table overflow-x-auto transition-opacity" wire:loading.class="opacity-50 pointer-events-none"
                        wire:target="setSort,setTab,load,containerAction,signalProcess">
                        <div @class(['data-table-header server-processes-table-grid', 'process-row' => $tab === 'processes'])>
                            @if ($tab === 'processes')
                                <x-table.sort-header label="PID" asc="pid_asc" desc="pid_desc" action="setSort" :current="$sort" />
                            @endif
                            <x-table.sort-header label="Name" asc="name_asc" desc="name_desc" action="setSort" :current="$sort" />
                            <x-table.sort-header label="Resource" asc="resource_asc" desc="resource_desc" action="setSort" :current="$sort" />
                            <x-table.sort-header label="CPU" asc="cpu_asc" desc="cpu_desc" first="desc" action="setSort" :current="$sort" />
                            <x-table.sort-header label="Memory" asc="memory_asc" desc="memory_desc" first="desc" action="setSort" :current="$sort" />
                            @if ($tab === 'processes')
                                <x-table.sort-header label="Uptime" asc="uptime_asc" desc="uptime_desc" first="desc" action="setSort" :current="$sort" />
                            @endif
                            <span class="text-right">Actions</span>
                        </div>

                        @foreach ($rows as $row)
                            @php
                                $isProcess = $tab === 'processes';
                                $key = $isProcess ? 'pid-' . $row['pid'] : 'container-' . $row['id'];
                                $memoryPercent = $isProcess ? $row['memory_percent'] : $row['memory_percent_of_host'];
                                $cpuPercent = $isProcess ? $row['cpu_percent'] : $row['cpu_percent_of_host'];
                            @endphp
                            <div wire:key="{{ $key }}"
                                @class([
                                    'data-table-row border-b border-neutral-200 last:border-b-0 dark:border-white/[0.08]',
                                    'server-processes-table-grid' => true,
                                    'process-row' => $isProcess,
                                ])>
                                @if ($isProcess)
                                    <div class="font-mono text-[11px] text-neutral-600 dark:text-fg-dim">{{ $row['pid'] }}</div>
                                @endif
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5">
                                        @unless ($isProcess)
                                            <x-status-badge size="sm" :status="$row['state']" :type="$row['state'] === 'running' ? 'success' : ($row['state'] === 'exited' ? 'error' : 'warning')" />
                                        @endunless
                                        <span class="truncate text-[12px] font-medium text-neutral-950 dark:text-fg" title="{{ $row['name'] }}">{{ $row['name'] }}</span>
                                    </div>
                                    <div class="truncate font-mono text-[10.5px] text-neutral-500 dark:text-fg-faint"
                                        title="{{ $isProcess ? $row['command'] : $row['image'] }}">
                                        {{ $isProcess ? $row['user'] . ' · ' . $row['command'] : $row['image'] . ' · ' . $row['status'] }}
                                    </div>
                                </div>
                                <div class="min-w-0 text-[11px]">
                                    @if ($row['resource'])
                                        @if ($row['resource']['link'])
                                            <a href="{{ $row['resource']['link'] }}" wire:navigate
                                                class="block truncate font-medium text-neutral-950 hover:underline dark:text-fg"
                                                title="Open {{ $row['resource']['name'] }}">{{ $row['resource']['name'] }}</a>
                                        @else
                                            <span class="block truncate font-medium text-neutral-950 dark:text-fg">{{ $row['resource']['name'] }}</span>
                                        @endif
                                        <span class="block truncate text-neutral-500 dark:text-fg-faint">
                                            {{ collect([$row['resource']['type'], $row['resource']['part'], $row['resource']['project'], $row['resource']['environment']])->filter()->implode(' · ') }}
                                        </span>
                                    @elseif ($isProcess && $row['container_name'])
                                        <span class="block truncate text-neutral-600 dark:text-fg-dim">{{ $row['container_name'] }}</span>
                                        <span class="block text-neutral-500 dark:text-fg-faint">container</span>
                                    @else
                                        <span class="text-neutral-400 dark:text-fg-faint">{{ $isProcess ? 'host' : '—' }}</span>
                                    @endif
                                </div>
                                <x-usage-bar :label="'CPU of ' . $row['name']" :percent="$cpuPercent" />
                                <x-usage-bar :label="'Memory of ' . $row['name']" :percent="$memoryPercent"
                                    :value="formatBytes($row['memory_bytes'], 1)" />
                                @if ($isProcess)
                                    <div class="text-[11px] text-neutral-600 dark:text-fg-dim">
                                        {{ \Carbon\CarbonInterval::seconds($row['elapsed_seconds'])->cascade()->forHumans(short: true, parts: 2) }}
                                    </div>
                                @endif
                                <div class="flex items-center justify-end gap-1">
                                    @if ($isProcess)
                                        <button type="button" class="icon-button" wire:click="investigateProcess({{ $row['pid'] }})"
                                            title="Investigate" aria-label="Investigate process {{ $row['pid'] }}">
                                            <x-reicon name="eye" class="size-3.5" />
                                        </button>
                                        @if ($row['pid'] > 1 && !$row['instance'])
                                            <x-modal-confirmation title="Stop process {{ $row['pid'] }}?"
                                                submitAction="signalProcess({{ $row['pid'] }}, 'TERM')" :actions="[
                                                    'Send SIGTERM to ' . $row['name'] . ' (PID ' . $row['pid'] . ').',
                                                    'The process can clean up before it exits. Its parent or a service manager can start it again.',
                                                ]" :confirmWithText="false" :confirmWithPassword="false"
                                                step2ButtonText="Terminate" isErrorButton>
                                                <x-slot:trigger>
                                                    <button type="button" class="icon-button text-amber-600 dark:text-amber-400"
                                                        title="Terminate (SIGTERM)" aria-label="Terminate process {{ $row['pid'] }}">
                                                        <x-reicon name="stop" class="size-3.5" />
                                                    </button>
                                                </x-slot:trigger>
                                            </x-modal-confirmation>
                                            <x-modal-confirmation title="Kill process {{ $row['pid'] }}?"
                                                submitAction="signalProcess({{ $row['pid'] }}, 'KILL')" :actions="[
                                                    'Send SIGKILL to ' . $row['name'] . ' (PID ' . $row['pid'] . ').',
                                                    'The process stops at once without cleaning up. Unsaved data is lost.',
                                                ]" :confirmWithText="false" :confirmWithPassword="false"
                                                step2ButtonText="Kill" isErrorButton>
                                                <x-slot:trigger>
                                                    <button type="button" class="icon-button text-red-500 dark:text-red-400"
                                                        title="Kill (SIGKILL)" aria-label="Kill process {{ $row['pid'] }}">
                                                        <x-reicon name="x" class="size-3.5" />
                                                    </button>
                                                </x-slot:trigger>
                                            </x-modal-confirmation>
                                        @endif
                                    @else
                                        <button type="button" class="icon-button" wire:click="investigateContainer('{{ $row['id'] }}')"
                                            title="Investigate" aria-label="Investigate {{ $row['name'] }}">
                                            <x-reicon name="eye" class="size-3.5" />
                                        </button>
                                        @unless ($row['instance'])
                                            @if ($row['state'] === 'running')
                                                <button type="button" class="icon-button" wire:click="containerAction('{{ $row['id'] }}', 'restart')"
                                                    title="Restart" aria-label="Restart {{ $row['name'] }}">
                                                    <x-reicon name="restart" class="size-3.5" />
                                                </button>
                                                <x-modal-confirmation title="Stop {{ $row['name'] }}?"
                                                    submitAction="containerAction('{{ $row['id'] }}', 'stop')" :actions="[
                                                        'Stop the container ' . $row['name'] . '.',
                                                        $row['resource'] ? 'Coolify shows ' . $row['resource']['name'] . ' as stopped or degraded until it starts again.' : 'Nothing starts it again unless its restart policy does.',
                                                    ]" :confirmWithText="false" :confirmWithPassword="false"
                                                    step2ButtonText="Stop" isErrorButton>
                                                    <x-slot:trigger>
                                                        <button type="button" class="icon-button text-amber-600 dark:text-amber-400"
                                                            title="Stop" aria-label="Stop {{ $row['name'] }}">
                                                            <x-reicon name="stop" class="size-3.5" />
                                                        </button>
                                                    </x-slot:trigger>
                                                </x-modal-confirmation>
                                                <x-modal-confirmation title="Kill {{ $row['name'] }}?"
                                                    submitAction="containerAction('{{ $row['id'] }}', 'kill')" :actions="[
                                                        'Kill the container ' . $row['name'] . ' at once, without a graceful shutdown.',
                                                        'Unsaved data in the container is lost.',
                                                    ]" :confirmWithText="false" :confirmWithPassword="false"
                                                    step2ButtonText="Kill" isErrorButton>
                                                    <x-slot:trigger>
                                                        <button type="button" class="icon-button text-red-500 dark:text-red-400"
                                                            title="Kill" aria-label="Kill {{ $row['name'] }}">
                                                            <x-reicon name="x" class="size-3.5" />
                                                        </button>
                                                    </x-slot:trigger>
                                                </x-modal-confirmation>
                                            @else
                                                <button type="button" class="icon-button text-emerald-600 dark:text-emerald-400"
                                                    wire:click="containerAction('{{ $row['id'] }}', 'start')"
                                                    title="Start" aria-label="Start {{ $row['name'] }}">
                                                    <x-reicon name="play-circle" class="size-3.5" />
                                                </button>
                                            @endif
                                        @endunless
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <x-table-pagination :from="$rows->firstItem()" :to="$rows->lastItem()" :total="$rows->total()"
                        :current-page="$rows->currentPage()" :last-page="$rows->lastPage()"
                        wire-target="previousPage,nextPage,perPage" previous-action="previousPage" next-action="nextPage">
                        <x-slot:pageSize>
                            <x-page-size-select model="perPage" livewire storage-key="coolify.page-size.server-processes" />
                        </x-slot:pageSize>
                    </x-table-pagination>
                @endif
            </x-application.settings-section>
        </div>
    </div>

    {{-- Investigate panel --}}
    @if ($investigation)
        <div class="fixed inset-0 z-50 flex justify-end bg-black/40" wire:key="investigation"
            x-data="{ opener: null, init() { this.opener = document.activeElement }, destroy() { if (this.opener?.isConnected) this.opener.focus() } }"
            x-on:keydown.escape.window="$wire.closeInvestigation()">
            <div class="absolute inset-0" wire:click="closeInvestigation" aria-hidden="true"></div>
            <aside role="dialog" aria-modal="true" aria-labelledby="investigation-title" x-trap.inert.noscroll="true"
                class="relative flex h-full w-full max-w-2xl flex-col overflow-y-auto bg-white p-5 shadow-xl dark:bg-coolgray-100">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h3 id="investigation-title" class="truncate text-[15px] font-semibold text-neutral-950 dark:text-fg">
                            {{ $investigation['name'] }}
                            @if ($investigation['kind'] === 'process')
                                <span class="font-mono text-[12px] font-normal text-neutral-500">PID {{ $investigation['pid'] }}</span>
                            @endif
                        </h3>
                        @if ($investigation['resource'] ?? null)
                            <p class="text-[12px] text-neutral-500 dark:text-fg-faint">
                                Runs
                                @if ($investigation['resource']['link'])
                                    <a href="{{ $investigation['resource']['link'] }}" wire:navigate class="font-medium text-neutral-950 underline dark:text-fg">{{ $investigation['resource']['name'] }}</a>
                                @else
                                    {{ $investigation['resource']['name'] }}
                                @endif
                                ({{ $investigation['resource']['type'] }})
                            </p>
                        @endif
                    </div>
                    <button type="button" class="icon-button" wire:click="closeInvestigation" aria-label="Close">
                        <x-reicon name="x" class="size-4" />
                    </button>
                </div>

                @php
                    $details = $investigation['kind'] === 'container'
                        ? [
                            'Container ID' => $investigation['short_id'],
                            'Image' => $investigation['image'],
                            'State' => $investigation['status'],
                            'Health' => $investigation['health'],
                            'Started' => $investigation['started_at'],
                            'Restarts' => $investigation['restart_count'],
                            'Restart policy' => $investigation['restart_policy'],
                            'Last exit code' => $investigation['state'] === 'running' ? null : $investigation['exit_code'],
                            'Killed for memory (OOM)' => $investigation['oom_killed'] ? 'Yes' : null,
                            'Memory limit' => $investigation['memory_limit_configured_bytes'] ? formatBytes($investigation['memory_limit_configured_bytes']) : 'None',
                            'CPU limit' => $investigation['cpu_limit'] ? $investigation['cpu_limit'] . ' cores' : 'None',
                            'Ports' => implode(', ', $investigation['ports']) ?: null,
                            'Networks' => implode(', ', $investigation['networks']) ?: null,
                        ]
                        : [
                            'Command' => $investigation['command'],
                            'User' => $investigation['user'],
                            'Parent PID' => $investigation['parent_pid'],
                            'State' => $investigation['state'],
                            'Threads' => $investigation['threads'],
                            'Memory (RSS)' => formatBytes($investigation['memory_bytes']),
                            'Peak virtual memory' => $investigation['memory_peak_bytes'] ? formatBytes($investigation['memory_peak_bytes']) : null,
                            'Swap' => $investigation['memory_swap_bytes'] ? formatBytes($investigation['memory_swap_bytes']) : null,
                            'Executable' => $investigation['executable'],
                            'Working directory' => $investigation['working_directory'],
                            'Open files' => $investigation['open_files'],
                            'Container' => $investigation['container_name'],
                            'Running for' => \Carbon\CarbonInterval::seconds($investigation['elapsed_seconds'])->cascade()->forHumans(short: true, parts: 3),
                        ];
                @endphp
                <dl class="grid grid-cols-[10rem_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-[12px]">
                    @foreach ($details as $term => $detail)
                        @if (filled($detail))
                            <dt class="text-neutral-500 dark:text-fg-faint">{{ $term }}</dt>
                            <dd class="break-all text-neutral-950 dark:text-fg">{{ $detail }}</dd>
                        @endif
                    @endforeach
                </dl>

                @php
                    $children = $investigation['kind'] === 'container' ? $investigation['processes'] : $investigation['children'];
                @endphp
                @if ($children !== [])
                    <h4 class="mt-5 mb-2 text-[12px] font-medium text-neutral-950 dark:text-fg">
                        {{ $investigation['kind'] === 'container' ? 'Processes in the container' : 'Child processes' }}
                    </h4>
                    <div class="flex flex-col divide-y divide-neutral-200 rounded-lg border border-neutral-200 dark:divide-white/[0.08] dark:border-white/[0.08]">
                        @foreach ($children as $child)
                            <div class="grid grid-cols-[4rem_minmax(0,1fr)_4rem_5rem] items-center gap-3 px-3 py-1.5 text-[11px]">
                                <span class="font-mono text-neutral-600 dark:text-fg-dim">{{ $child['pid'] }}</span>
                                <span class="truncate font-mono text-neutral-950 dark:text-fg" title="{{ $child['command'] }}">{{ $child['command'] }}</span>
                                <span class="text-right tabular-nums text-neutral-600 dark:text-fg-dim">{{ $child['cpu_percent'] }}%</span>
                                <span class="text-right tabular-nums text-neutral-600 dark:text-fg-dim">{{ formatBytes($child['memory_bytes'], 1) }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($investigation['kind'] === 'container')
                    <h4 class="mt-5 mb-2 text-[12px] font-medium text-neutral-950 dark:text-fg">Last 100 log lines</h4>
                    <pre class="max-h-96 overflow-auto rounded-lg bg-neutral-950 p-3 font-mono text-[11px] leading-relaxed whitespace-pre-wrap text-neutral-100">{{ $investigation['logs'] !== '' ? $investigation['logs'] : 'No logs.' }}</pre>
                @endif

                <div class="mt-5 flex flex-wrap gap-2">
                    @if ($investigation['resource']['link'] ?? null)
                        <a href="{{ $investigation['resource']['link'] }}" wire:navigate class="button">
                            <x-reicon name="external-link" class="size-3.5" /> Open resource
                        </a>
                    @endif
                    @can('canAccessTerminal')
                        <a href="{{ route('server.command', ['server_uuid' => $server->uuid]) }}" class="button">
                            <x-reicon name="browser-terminal" class="size-3.5" /> Open terminal
                        </a>
                    @endcan
                </div>
            </aside>
        </div>
    @endif
</div>
