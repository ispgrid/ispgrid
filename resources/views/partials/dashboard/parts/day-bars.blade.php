{{-- Collected (or sales) on each day of this month, today in dark green. --}}
@php
    $days = $this->moneyPerDay;
    $scale = \App\Support\Dashboard\Chart::scale($days);
    $money = \App\Support\Money::fromSettings();
@endphp
@if ($scale['max'] > 0)
    <div class="ps-11">
        <div class="relative h-24">
            @include('partials.dashboard.parts.axis', ['scale' => $scale])
            <div class="relative flex h-full items-end gap-0.5">
                @foreach ($days as $amount)
                    <div @class(['flex-1 rounded-t-sm', 'bg-green-800 dark:bg-signal' => $loop->last, 'bg-green-300 dark:bg-green-800' => ! $loop->last])
                        style="height: {{ \App\Support\Dashboard\Chart::percent($amount, $scale['max']) }}%"
                        title="{{ now()->startOfMonth()->addDays($loop->index)->translatedFormat('j M') }}: {{ $money->format((string) $amount) }}"></div>
                @endforeach
            </div>
        </div>
        <div class="mt-1.5 flex justify-between text-[11px] text-zinc-500 dark:text-zinc-400">
            <span>{{ now()->startOfMonth()->translatedFormat('j M') }}</span>
            <span>{{ __('Today') }}</span>
        </div>
    </div>
@else
    <x-ui.text muted>{{ __('Nothing yet this month.') }}</x-ui.text>
@endif
