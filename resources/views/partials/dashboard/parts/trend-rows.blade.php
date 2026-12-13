{{-- Figures as compact rows: the label, a small line of the last days, and the value. --}}
@php
    $shown = array_values(array_filter(array_map(fn (string $key): ?array => $this->figures[$key] ?? null, $keys)));
@endphp
<ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
    @foreach ($shown as $figure)
        @php($points = $figure['trend'] === null ? null : \App\Support\Sparkline::points($figure['trend']))
        <li class="flex items-center justify-between gap-3 py-2.5" wire:key="trend-row-{{ $figure['key'] }}">
            @if ($figure['href'])
                <x-ui.link href="{{ $figure['href'] }}" wire:navigate class="min-w-0 truncate font-normal">{{ $figure['label'] }}</x-ui.link>
            @else
                <span class="min-w-0 truncate text-zinc-700 dark:text-zinc-300">{{ $figure['label'] }}</span>
            @endif
            <span class="flex shrink-0 items-center gap-3">
                @if ($points)
                    <svg viewBox="0 0 120 24" preserveAspectRatio="none" aria-hidden="true" class="h-5 w-14 text-green-600 dark:text-signal rtl:-scale-x-100">
                        <polyline points="{{ $points }}" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke" />
                    </svg>
                @endif
                <span @class(['min-w-12 text-end font-semibold tabular-nums',
                    'text-red-700 dark:text-red-300' => $figure['tone'] === 'red', 'text-amber-700 dark:text-amber-300' => $figure['tone'] === 'amber',
                    'text-zinc-900 dark:text-white' => ! in_array($figure['tone'], ['red', 'amber'], true)])>{{ $figure['value'] }}</span>
            </span>
        </li>
    @endforeach
</ul>
