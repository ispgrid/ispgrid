{{-- D, Renewals radar: customers from joining to expiring, who expires in the next two weeks, and how many renew on
     time. --}}
@php
    $funnel = array_values(array_filter(array_map(fn (string $key): ?array => $this->figures[$key] ?? null, ['new-month', 'active', 'expiring', 'expired', 'disabled'])));
    $busiest = collect($this->forecast)->sortByDesc('total')->first();
    $onTime = $this->onTime;
    $latest = collect($onTime)->whereNotNull('percent')->last();
    $onTimeLine = \App\Support\Dashboard\Chart::line(array_map(fn (array $month): ?float => $month['percent'] === null ? null : (float) $month['percent'], $onTime), 100.0);
@endphp
<section class="grid grid-cols-1 gap-6">
    @include('partials.dashboard.parts.header', ['subtitle' => __('Who joins, renews and leaves.')])

    <ol class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        @foreach ($funnel as $figure)
            <li class="relative" wire:key="funnel-{{ $figure['key'] }}">
                <x-ui.stat :label="$figure['label']" :value="$figure['value']" :href="$figure['href']" :tone="$figure['tone']" :icon="$figure['icon']" class="h-full" />
                @unless ($loop->last)
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" class="absolute top-1/2 -end-3 z-10 hidden size-4 -translate-y-1/2 text-zinc-300 lg:block rtl:rotate-180 dark:text-zinc-600"><path fill-rule="evenodd" d="M8.22 5.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06-1.06L11.94 10 8.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" /></svg>
                @endunless
            </li>
        @endforeach
    </ol>

    @include('partials.dashboard.parts.addon-cards')

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card class="lg:col-span-2">
            <x-ui.heading>{{ __('Expiring in the next 14 days') }}</x-ui.heading>
            @if ($busiest !== null && $busiest['total'] > 0)
                <x-ui.text muted class="mt-1 text-sm">{{ trans_choice('{1} Busiest day: :day, 1 expires.|[2,*] Busiest day: :day, :count expire.', $busiest['total'], ['day' => $busiest['label']]) }}</x-ui.text>
            @endif
            <div class="mt-4">@include('partials.dashboard.parts.forecast-bars', ['days' => 14])</div>
        </x-ui.card>
        <x-ui.card>
            <x-ui.heading>{{ __('Renewed on time') }}</x-ui.heading>
            @if ($latest === null)
                <x-ui.text muted class="mt-3">{{ __('No renewals in the last 6 months yet.') }}</x-ui.text>
            @else
                <p class="mt-3 text-4xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $latest['percent'] }}%</p>
                <x-ui.text muted class="text-sm">{{ trans_choice('{1} Of 1 renewal in :month|[2,*] Of :count renewals in :month', $latest['renewals'], ['month' => $latest['label'], 'count' => number_format($latest['renewals'])]) }}</x-ui.text>
                @if ($onTimeLine['lines'] !== [])
                    <svg viewBox="0 0 {{ \App\Support\Dashboard\Chart::WIDTH }} {{ \App\Support\Dashboard\Chart::HEIGHT }}" preserveAspectRatio="none" aria-hidden="true"
                        class="mt-4 h-16 w-full overflow-visible text-green-700 dark:text-signal rtl:-scale-x-100">
                        @foreach ($onTimeLine['lines'] as $points)
                            <polyline points="{{ $points }}" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
                        @endforeach
                    </svg>
                    <div class="mt-1.5 flex justify-between text-[11px] text-zinc-500 dark:text-zinc-400">
                        @foreach ($onTime as $month)
                            <span title="{{ $month['percent'] === null ? '' : $month['percent'].'%' }}">{{ $month['label'] }}</span>
                        @endforeach
                    </div>
                @endif
            @endif
            <dl class="mt-6 grid gap-2 border-t border-zinc-100 pt-4 text-sm dark:border-zinc-800">
                @isset($this->figures['renewed-today'])
                    <div class="flex justify-between gap-3">
                        <dt class="text-zinc-600 dark:text-zinc-400">{{ $this->figures['renewed-today']['label'] }}</dt>
                        <dd class="font-medium tabular-nums text-zinc-900 dark:text-white">{{ $this->figures['renewed-today']['value'] }}</dd>
                    </div>
                @endisset
                <div class="flex justify-between gap-3">
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Auto renewals that did not happen') }}</dt>
                    <dd @class(['font-medium tabular-nums', 'text-amber-700 dark:text-amber-300' => $this->attention['skipped'] !== [], 'text-zinc-900 dark:text-white' => $this->attention['skipped'] === []])>{{ count($this->attention['skipped']) }}</dd>
                </div>
            </dl>
        </x-ui.card>
    </div>

    @can('viewAny', \App\Models\Account::class)
        <x-ui.card>
            <x-ui.heading>{{ __('Expiring today') }}</x-ui.heading>
            @if ($this->expiringToday === [])
                <x-ui.text muted class="mt-3">{{ __('Nobody expires today.') }}</x-ui.text>
            @else
                <x-ui.table class="mt-4">
                    <x-slot:head>
                        <x-ui.th>{{ __('Customer') }}</x-ui.th>
                        <x-ui.th>{{ __('Plan') }}</x-ui.th>
                        <x-ui.th>{{ __('Expires') }}</x-ui.th>
                        <x-ui.th>{{ __('Renewal') }}</x-ui.th>
                    </x-slot:head>
                    @foreach ($this->expiringToday as $customer)
                        <tr wire:key="expiring-today-{{ $customer['username'] }}">
                            <x-ui.td>
                                <x-ui.link href="{{ $customer['href'] }}" wire:navigate>{{ $customer['username'] }}</x-ui.link>
                                @if ($customer['name'])
                                    <span class="block text-xs text-zinc-600 dark:text-zinc-400">{{ $customer['name'] }}</span>
                                @endif
                            </x-ui.td>
                            <x-ui.td>{{ $customer['plan'] }}</x-ui.td>
                            <x-ui.td class="tabular-nums">{{ $customer['expires'] }}</x-ui.td>
                            <x-ui.td>
                                @if ($customer['renewal'])
                                    <x-ui.badge color="green">{{ __('Set') }}</x-ui.badge>
                                @else
                                    <x-ui.badge color="amber">{{ __('None') }}</x-ui.badge>
                                @endif
                            </x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    @endcan

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        @include('partials.dashboard.parts.attention-list', ['items' => $this->attentionItems])
        @include('partials.dashboard.parts.money-today')
    </div>
</section>
