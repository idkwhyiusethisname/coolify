<div wire:init="load">
    <x-slot:title>
        {{ data_get_str($server, 'name')->limit(10) }} > Storage | Coolify
    </x-slot>

    <livewire:server.navbar :server="$server" />

    @php
        $colors = [
            'containers' => 'bg-red-500',
            'volumes' => 'bg-orange-400',
            'images' => 'bg-yellow-400',
            'build_cache' => 'bg-emerald-500',
            'coolify_data' => 'bg-neutral-400 dark:bg-neutral-500',
            'other' => 'bg-neutral-300 dark:bg-neutral-600',
        ];
    @endphp

    <div
        class="server-settings-workspace application-settings-workspace mt-4 grid w-full max-w-none min-w-0 gap-8 lg:mt-0 xl:grid-cols-[210px_minmax(0,1fr)] xl:gap-8">
        <x-server.sidebar :server="$server" activeMenu="storage" />

        <div class="application-settings-form flex w-full min-w-0 flex-col gap-6">
            <x-application.settings-section id="server-storage-usage-section" title="Disk"
                helper="How the disk that holds Docker is used. Images share layers, so they are counted once in total and not per container.">
                <x-slot:actions>
                    <x-forms.button wire:click="load">
                        <x-reicon name="refresh" class="size-3.5" />
                        Refresh
                    </x-forms.button>
                </x-slot:actions>

                @if (!$loaded)
                    <div role="status">
                        <span class="sr-only">Reading disk usage from the server</span>
                        <x-skeleton.table flush :rows="2" />
                    </div>
                @elseif ($error !== null || ($disk['size_bytes'] ?? 0) === 0)
                    <x-empty size="sm" title="Could not read disk usage" :description="$error ?? 'The server did not answer. Check that it is reachable and refresh.'" icon-name="storages" />
                @else
                    <div class="flex flex-col gap-3">
                        <div class="flex items-baseline justify-between gap-3">
                            <span class="text-[15px] font-semibold text-neutral-950 dark:text-fg">{{ $disk['mount'] }}</span>
                            <span class="text-[13px] text-neutral-500 dark:text-fg-faint">
                                {{ formatBytes($disk['used_bytes'], 2) }} of {{ formatBytes($disk['size_bytes'], 2) }} used
                            </span>
                        </div>

                        {{-- One bar split by kind, the free space last --}}
                        <div role="img"
                            aria-label="{{ collect($segments)->map(fn ($segment) => $segment['label'] . ' ' . formatBytes($segment['bytes'], 1))->push('Free ' . formatBytes($disk['free_bytes'], 1))->implode(', ') }}"
                            class="flex h-7 w-full overflow-hidden rounded-lg bg-neutral-100 dark:bg-white/[0.06]">
                            @foreach ($segments as $segment)
                                @if ($segment['percent'] > 0)
                                    <div wire:key="segment-{{ $segment['key'] }}"
                                        @class(['h-full border-r border-white last:border-r-0 dark:border-coolgray-100', $colors[$segment['key']] ?? 'bg-neutral-300'])
                                        style="width: {{ $segment['percent'] }}%"
                                        title="{{ $segment['label'] }}: {{ formatBytes($segment['bytes'], 2) }}"></div>
                                @endif
                            @endforeach
                            <div class="flex h-full min-w-0 flex-1 items-center justify-center px-2 text-[13px] font-medium tabular-nums text-neutral-700 dark:text-fg">
                                <span class="truncate">{{ formatBytes($disk['free_bytes'], 2) }}</span>
                            </div>
                        </div>

                        <ul class="flex flex-wrap gap-x-4 gap-y-1.5">
                            @foreach ($segments as $segment)
                                <li class="flex items-center gap-1.5 text-[12px] text-neutral-700 dark:text-fg-dim">
                                    <span @class(['size-2.5 rounded-full', $colors[$segment['key']] ?? 'bg-neutral-300'])></span>
                                    {{ $segment['label'] }}
                                    <span class="text-neutral-500 tabular-nums dark:text-fg-faint">{{ formatBytes($segment['bytes'], 1) }}</span>
                                </li>
                            @endforeach
                            <li class="flex items-center gap-1.5 text-[12px] text-neutral-700 dark:text-fg-dim">
                                <span class="size-2.5 rounded-full border border-neutral-300 bg-neutral-100 dark:border-white/20 dark:bg-white/[0.06]"></span>
                                Free
                                <span class="text-neutral-500 tabular-nums dark:text-fg-faint">{{ formatBytes($disk['free_bytes'], 1) }}</span>
                            </li>
                        </ul>
                    </div>
                @endif
            </x-application.settings-section>

            <x-application.settings-section id="server-storage-list-section" title="Usage"
                helper="Writable layer (files a container wrote outside its volumes) and named volumes. A volume shared by several containers counts for each of them in the container view."
                flush>
                <div class="flex flex-wrap items-center gap-3 border-b border-neutral-200 p-3 dark:border-white/[0.08]">
                    <div role="tablist" class="flex gap-1">
                        @foreach (['resources' => 'By resource', 'containers' => 'Containers (' . count($containers) . ')', 'volumes' => 'Volumes (' . count($volumes) . ')'] as $key => $tabLabel)
                            <button type="button" role="tab" wire:click="setView('{{ $key }}')"
                                aria-selected="{{ $view === $key ? 'true' : 'false' }}"
                                @class([
                                    'rounded-md px-2.5 py-1 text-[12px] font-medium transition-colors',
                                    'bg-neutral-100 text-neutral-950 dark:bg-white/[0.08] dark:text-fg' => $view === $key,
                                    'text-neutral-500 hover:text-neutral-950 dark:text-fg-faint dark:hover:text-fg' => $view !== $key,
                                ])>{{ $tabLabel }}</button>
                        @endforeach
                    </div>
                    <div class="relative w-full max-w-xs">
                        <x-reicon name="search"
                            class="pointer-events-none absolute top-1/2 left-2.5 z-10 size-3.5 -translate-y-1/2 text-neutral-400 dark:text-fg-faint" />
                        <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search by name"
                            aria-label="Search storage"
                            class="h-8! w-full rounded-lg! border-neutral-200! bg-white! py-0! pr-8! pl-8! text-[12px]! shadow-none! placeholder:text-neutral-400 focus:border-accent! focus:ring-0! dark:border-white/[0.08]! dark:bg-white/[0.035]! dark:text-fg! dark:placeholder:text-fg-faint">
                    </div>
                    <ul class="ml-auto flex gap-3 text-[11px] text-neutral-500 dark:text-fg-faint">
                        <li class="flex items-center gap-1"><span class="size-2 rounded-full bg-red-500"></span> Writable layer</li>
                        <li class="flex items-center gap-1"><span class="size-2 rounded-full bg-orange-400"></span> Volumes</li>
                    </ul>
                </div>

                @if (!$loaded)
                    <div role="status">
                        <span class="sr-only">Reading disk usage from the server</span>
                        <x-skeleton.table flush :rows="6" />
                    </div>
                @elseif ($rows->isEmpty())
                    <div class="p-6">
                        <x-empty size="sm" :title="$error !== null ? 'Could not read the server' : (trim($search) !== '' ? 'No matches' : 'Nothing stored')"
                            :description="$error ?? 'Containers and volumes on this server appear here.'" icon-name="storages" />
                    </div>
                @else
                    <div class="flex flex-col divide-y divide-neutral-200 dark:divide-white/[0.08]" wire:loading.class="opacity-50"
                        wire:target="setView,load">
                        @foreach ($rows as $row)
                            <div wire:key="{{ $row['key'] }}"
                                class="grid grid-cols-[minmax(10rem,1fr)_minmax(10rem,1.4fr)_5.5rem] items-center gap-4 px-4 py-2.5">
                                <div class="min-w-0">
                                    @if ($row['link'])
                                        <a href="{{ $row['link'] }}" wire:navigate
                                            class="block truncate text-[12px] font-medium text-neutral-950 hover:underline dark:text-fg">{{ $row['name'] }}</a>
                                    @else
                                        <span class="block truncate text-[12px] font-medium text-neutral-950 dark:text-fg">{{ $row['name'] }}</span>
                                    @endif
                                    <span class="block truncate text-[11px] text-neutral-500 dark:text-fg-faint" title="{{ $row['detail'] }}">{{ $row['detail'] }}</span>
                                </div>
                                {{-- Bar length is relative to the largest row; colors split writable layer and volumes. --}}
                                <div role="img"
                                    aria-label="{{ $row['name'] }}: writable layer {{ formatBytes($row['writable_bytes'], 1) }}, volumes {{ formatBytes($row['volume_bytes'], 1) }}"
                                    class="flex h-2.5 w-full overflow-hidden rounded-full bg-neutral-100 dark:bg-white/[0.06]">
                                    @if ($row['writable_bytes'] > 0)
                                        <div class="h-full bg-red-500" style="width: {{ $row['writable_bytes'] / $largest * 100 }}%"
                                            title="Writable layer: {{ formatBytes($row['writable_bytes'], 2) }}"></div>
                                    @endif
                                    @if ($row['volume_bytes'] > 0)
                                        <div class="h-full bg-orange-400" style="width: {{ $row['volume_bytes'] / $largest * 100 }}%"
                                            title="Volumes: {{ formatBytes($row['volume_bytes'], 2) }}"></div>
                                    @endif
                                </div>
                                <span class="text-right font-mono text-[12px] tabular-nums text-neutral-700 dark:text-fg">
                                    {{ formatBytes($row['total_bytes'], 2) }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-application.settings-section>
        </div>
    </div>
</div>
