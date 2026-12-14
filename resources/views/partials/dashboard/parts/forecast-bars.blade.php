{{-- Who expires on each coming day: with a renewal set (green) and without one (amber, hatched). $days limits it. --}}
@php
    $forecastDays = array_slice($this->forecast, 0, $days ?? 14);
    $scale = \App\Support\Dashboard\Chart::scale(array_column($forecastDays, 'total'));
    $hatch = 'background-image: repeating-linear-gradient(135deg, rgb(217 119 6 / .55) 0 2px, transparent 2px 5px)';
@endphp
<div>
    <div class="flex flex-wrap items-center gap-4 text-xs text-zinc-600 dark:text-zinc-400">
        <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-green-600"></span>{{ __('Renewal set') }}</span>
        <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-amber-100 dark:bg-amber-950" style="{{ $hatch }}"></span>{{ __('No renewal') }}</span>
    </div>
    @if ($scale['max'] <= 0)
        <x-ui.text muted class="mt-3">{{ __('Nobody expires in these days.') }}</x-ui.text>
    @else
        <div class="mt-4 ps-11">
            <div class="relative h-36">
                @include('partials.dashboard.parts.axis', ['scale' => $scale])
                <div class="relative flex h-full items-end gap-1 sm:gap-2">
                    @foreach ($forecastDays as $day)
                        <div class="flex h-full flex-1 flex-col justify-end" wire:key="forecast-{{ $day['day'] }}"
                            title="{{ $day['label'] }}: {{ trans_choice('{0} nobody expires|{1} 1 expires, :none without a renewal|[2,*] :count expire, :none without a renewal', $day['total'], ['none' => $day['none']]) }}">
                            @if ($day['none'] > 0)
                                <div @class(['rounded-t bg-amber-100 dark:bg-amber-950', 'mb-0.5' => $day['total'] > $day['none']]) style="height: {{ \App\Support\Dashboard\Chart::percent($day['none'], $scale['max']) }}%; {{ $hatch }}"></div>
                            @endif
                            @if ($day['total'] > $day['none'])
                                <div @class(['bg-green-600', 'rounded-t' => $day['none'] === 0])
                                    style="height: {{ \App\Support\Dashboard\Chart::percent($day['total'] - $day['none'], $scale['max']) }}%"></div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="mt-2 flex gap-1 text-center text-[11px] text-zinc-500 sm:gap-2 dark:text-zinc-400">
                @foreach ($forecastDays as $day)
                    <span class="min-w-0 flex-1 sm:truncate"><span class="tracking-tighter sm:hidden">{{ $day['short'] }}</span><span class="hidden sm:inline">{{ $day['label'] }}</span></span>
                @endforeach
            </div>
        </div>
        <ul class="sr-only">
            @foreach ($forecastDays as $day)
                <li>{{ $day['label'] }}: {{ trans_choice('{0} nobody expires|{1} 1 expires, :none without a renewal|[2,*] :count expire, :none without a renewal', $day['total'], ['none' => $day['none']]) }}</li>
            @endforeach
        </ul>
    @endif
</div>
