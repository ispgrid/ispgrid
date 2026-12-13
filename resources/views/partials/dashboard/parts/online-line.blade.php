{{-- The highest number online in each of the last 24 hours, with its peak marked. $values defaults to the total. --}}
@php
    $hours = $this->onlineByHour;
    $values = $values ?? $hours['total'];
    $scale = \App\Support\Dashboard\Chart::scale($values);
    $line = \App\Support\Dashboard\Chart::line($values, $scale['max'] ?: 1.0);
    $height = $height ?? 'h-40';
@endphp
@if ($line['lines'] === [])
    <x-ui.text muted>{{ __('The chart fills in as the hours go by.') }}</x-ui.text>
@else
    <div @class(['ps-11' => $axis ?? true])>
        <div @class(['relative', $height])>
            @if ($axis ?? true)
                @include('partials.dashboard.parts.axis', ['scale' => $scale])
            @endif
            <svg viewBox="0 0 {{ \App\Support\Dashboard\Chart::WIDTH }} {{ \App\Support\Dashboard\Chart::HEIGHT }}" preserveAspectRatio="none" aria-hidden="true"
                class="absolute inset-0 size-full overflow-visible text-green-700 dark:text-signal rtl:-scale-x-100">
                @foreach ($line['areas'] as $area)
                    <polygon points="{{ $area }}" fill="currentColor" fill-opacity=".1" />
                @endforeach
                @foreach ($line['lines'] as $points)
                    <polyline points="{{ $points }}" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
                @endforeach
            </svg>
            @if ($line['peak'] && ($axis ?? true))
                <span class="absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-green-700 dark:border-zinc-900 dark:bg-signal rtl:translate-x-1/2"
                    style="inset-inline-start: {{ $line['peak']['x'] }}%; top: {{ $line['peak']['y'] * 100 / \App\Support\Dashboard\Chart::HEIGHT }}%"
                    title="{{ __('Peak :count at :hour', ['count' => number_format($line['peak']['value']), 'hour' => $hours['labels'][$line['peak']['index']]]) }}"></span>
            @endif
        </div>
        @if ($axis ?? true)
            <div class="mt-1.5 flex justify-between text-[11px] text-zinc-500 dark:text-zinc-400">
                <span>{{ $hours['labels'][0] }}</span>
                <span>{{ $hours['labels'][intdiv(count($hours['labels']), 2)] }}</span>
                <span>{{ __('Now') }}</span>
            </div>
        @endif
    </div>
    @if ($line['peak'] && ($axis ?? true))
        <p class="mt-2 text-xs text-zinc-600 dark:text-zinc-400">{{ __('Peak :count at :hour', ['count' => number_format($line['peak']['value']), 'hour' => $hours['labels'][$line['peak']['index']]]) }}</p>
    @endif
@endif
