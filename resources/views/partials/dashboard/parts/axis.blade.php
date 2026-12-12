{{-- The left-hand numbers of a bar chart and the faint lines behind the bars, from Chart::scale. --}}
<div aria-hidden="true" class="pointer-events-none absolute inset-0">
    @foreach ($scale['ticks'] as $tick)
        <div class="absolute inset-x-0 border-t border-zinc-100 dark:border-zinc-800" style="bottom: {{ \App\Support\Dashboard\Chart::percent($tick, $scale['max']) }}%">
            <span class="absolute -top-2 -start-11 w-9 text-end text-[11px] leading-none tabular-nums text-zinc-500 dark:text-zinc-400">{{ \Illuminate\Support\Number::abbreviate($tick, maxPrecision: 1) }}</span>
        </div>
    @endforeach
</div>
