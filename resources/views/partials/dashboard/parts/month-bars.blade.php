{{-- Invoiced and collected (or sales) for the last 6 months, side by side; the current month is still running. --}}
@php
    $months = $this->moneyMonths;
    $series = $months === [] ? [] : array_values(array_intersect(['invoiced', 'collected', 'sales'], array_keys($months[0])));
    $scale = \App\Support\Dashboard\Chart::scale(collect($months)->flatMap(fn (array $month): array => array_map(fn (string $name): float => $month[$name], $series))->all());
    $fills = ['invoiced' => 'bg-indigo-600 dark:bg-indigo-400', 'collected' => 'bg-green-700 dark:bg-green-500', 'sales' => 'bg-green-700 dark:bg-green-500'];
    $names = ['invoiced' => __('Invoiced'), 'collected' => __('Collected'), 'sales' => __('Sales')];
    $money = \App\Support\Money::fromSettings();
@endphp
<x-ui.card :class="$cardClass ?? ''">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-ui.heading>{{ count($series) > 1 ? __('Invoiced and collected') : __('Sales') }}</x-ui.heading>
        @if (count($series) > 1)
            <div class="flex items-center gap-4 text-xs text-zinc-600 dark:text-zinc-400">
                @foreach ($series as $name)
                    <span class="flex items-center gap-1.5"><span @class(['size-2.5 rounded-sm', $fills[$name]])></span>{{ $names[$name] }}</span>
                @endforeach
            </div>
        @endif
    </div>
    @if ($scale['max'] <= 0)
        <x-ui.text muted class="mt-4">{{ __('No money in the last 6 months yet.') }}</x-ui.text>
    @else
        <div class="mt-6 ps-11">
            <div class="relative h-44">
                @include('partials.dashboard.parts.axis', ['scale' => $scale])
                <div class="relative flex h-full items-end gap-3 sm:gap-6">
                    @foreach ($months as $month)
                        <div class="flex h-full flex-1 items-end justify-center gap-1" wire:key="month-bar-{{ $month['month'] }}">
                            @foreach ($series as $name)
                                <div @class(['w-full max-w-7 rounded-t', $fills[$name], 'opacity-80' => $loop->parent->last])
                                    style="height: {{ \App\Support\Dashboard\Chart::percent($month[$name], $scale['max']) }}%"
                                    title="{{ $month['label'] }}: {{ $names[$name] }} {{ $money->format((string) $month[$name]) }}"></div>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="mt-2 flex gap-3 text-center text-xs text-zinc-600 sm:gap-6 dark:text-zinc-400">
                @foreach ($months as $month)
                    <span class="flex-1">{{ $month['label'] }}{{ $loop->last ? '*' : '' }}</span>
                @endforeach
            </div>
        </div>
        <p class="mt-3 text-xs text-zinc-500 dark:text-zinc-400">{{ __('* This month so far.') }}</p>
        <ul class="sr-only">
            @foreach ($months as $month)
                <li>{{ $month['label'] }}: @foreach ($series as $name){{ $names[$name] }} {{ $money->format((string) $month[$name]) }}{{ $loop->last ? '' : ', ' }}@endforeach</li>
            @endforeach
        </ul>
    @endif
</x-ui.card>
