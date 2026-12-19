@props([
    // 0-100. Values above 100 fill the whole bar.
    'percent' => 0,
    // Text after the bar, for example "512 MiB". Defaults to the percentage.
    'value' => null,
    // Accessible name, for example "CPU of web".
    'label' => 'Usage',
    // sm fits a table row, md a summary card.
    'size' => 'sm',
])

@php
    $percent = max(0, (float) $percent);
    $width = min(100, $percent);
    $fill = match (true) {
        $percent >= 85 => 'bg-red-500',
        $percent >= 60 => 'bg-warning',
        default => 'bg-emerald-500',
    };
    $height = $size === 'md' ? 'h-2' : 'h-1.5';
@endphp

<div {{ $attributes->class(['flex min-w-0 items-center gap-2']) }}>
    <div role="meter" aria-label="{{ $label }}" aria-valuemin="0" aria-valuemax="100"
        aria-valuenow="{{ round($width, 1) }}" aria-valuetext="{{ $value ?? round($percent, 1) . '%' }}"
        @class(['relative min-w-10 flex-1 overflow-hidden rounded-full bg-neutral-200 dark:bg-white/[0.08]', $height])>
        <div @class(['absolute inset-y-0 left-0 rounded-full transition-[width] duration-300', $fill])
            style="width: {{ $width }}%"></div>
    </div>
    <span class="w-16 shrink-0 text-right font-mono text-[11px] tabular-nums text-neutral-600 dark:text-fg-dim">
        {{ $value ?? number_format($percent, 1) . '%' }}
    </span>
</div>
