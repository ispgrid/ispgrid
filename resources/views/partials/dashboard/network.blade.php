{{-- E, Network ops: who was online over the last 24 hours, each NAS, loops, IP ranges and the heaviest users. --}}
@php
    $today = $this->networkToday;
    $online = $this->figures['online'] ?? null;
    $change = $today['bytes_yesterday'] > 0 ? (int) round(($today['bytes_today'] - $today['bytes_yesterday']) * 100 / $today['bytes_yesterday']) : null;
    $moneyKeys = isset($this->figures['collected-today']) ? ['collected-today', 'collected-month', 'dues'] : ['sales-today', 'sales-month', 'sales-last-month'];
@endphp
<section class="grid grid-cols-1 gap-6">
    @include('partials.dashboard.parts.header', ['subtitle' => __('The last 24 hours.')])
    @include('partials.dashboard.parts.addon-cards')

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-4">
        <x-ui.card class="lg:col-span-3">
            <x-ui.heading>{{ __('Online, last 24 hours') }}</x-ui.heading>
            <div class="mt-5">@include('partials.dashboard.parts.online-line', ['height' => 'h-48'])</div>
        </x-ui.card>
        <x-ui.card>
            <dl class="grid gap-4 text-sm">
                @if ($online !== null)
                    <div>
                        <dt class="text-zinc-600 dark:text-zinc-400">{{ $online['label'] }}</dt>
                        <dd class="text-3xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $online['value'] }}</dd>
                    </div>
                @endif
                <div class="flex justify-between gap-3">
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Sessions today') }}</dt>
                    <dd class="tabular-nums text-zinc-900 dark:text-white">{{ number_format($today['sessions']) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Refused logins today') }}</dt>
                    <dd @class(['tabular-nums', 'font-medium text-amber-700 dark:text-amber-300' => $today['refused'] > 0, 'text-zinc-900 dark:text-white' => $today['refused'] === 0])>{{ number_format($today['refused']) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Data today') }}</dt>
                    <dd class="tabular-nums text-zinc-900 dark:text-white">{{ $today['data_today'] }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Data yesterday') }}</dt>
                    <dd class="tabular-nums text-zinc-900 dark:text-white">{{ $today['data_yesterday'] }}</dd>
                </div>
                @if ($change !== null)
                    <x-ui.text muted class="text-xs">{{ $change >= 0 ? __(':percent% more than yesterday so far', ['percent' => $change]) : __(':percent% less than yesterday so far', ['percent' => -$change]) }}</x-ui.text>
                @endif
            </dl>
        </x-ui.card>
    </div>

    @if ($this->routers !== [])
        <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($this->routers as $router)
                <li wire:key="nas-tile-{{ $router['id'] }}" @class(['rounded-xl border bg-white p-4 dark:bg-zinc-900',
                    'border-zinc-200 dark:border-zinc-700' => $router['up'], 'border-red-300 dark:border-red-900' => ! $router['up']])>
                    <div class="flex items-center justify-between gap-2">
                        <span class="flex min-w-0 items-center gap-2">
                            <span @class(['size-2 shrink-0 rounded-full', 'bg-signal' => $router['up'], 'bg-red-500' => ! $router['up']])></span>
                            @if ($router['href'])
                                <x-ui.link href="{{ $router['href'] }}" wire:navigate class="truncate">{{ $router['name'] }}</x-ui.link>
                            @else
                                <span class="truncate font-medium text-zinc-900 dark:text-white">{{ $router['name'] }}</span>
                            @endif
                        </span>
                        @if ($router['up'])
                            <span class="shrink-0 text-sm tabular-nums text-zinc-600 dark:text-zinc-400">{{ __(':count online', ['count' => number_format($router['online'])]) }}</span>
                        @else
                            <span class="shrink-0 text-sm font-medium text-red-700 dark:text-red-400">{{ __('Down :for', ['for' => $router['down_for']]) }}</span>
                        @endif
                    </div>
                    <div class="mt-3">
                        @include('partials.dashboard.parts.online-line', ['values' => $this->onlineByHour['nas'][$router['id']] ?? [], 'axis' => false, 'height' => 'h-10'])
                    </div>
                </li>
            @endforeach
        </ul>
    @else
        @include('partials.dashboard.parts.nas-list')
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        @include('partials.dashboard.parts.bar-list', [
            'title' => __('Login loops'),
            'empty' => __('No customer is stuck in a login loop.'),
            'rows' => array_map(fn (array $loop): array => ['label' => $loop['username'], 'href' => $loop['href'], 'value' => $loop['count'],
                'display' => trans_choice('{1} 1 try|[2,*] :count tries', $loop['count'], ['count' => number_format($loop['count'])]), 'tone' => 'red'], $this->attention['looping']),
        ])
        @can('manage-ip-ranges')
            @include('partials.dashboard.parts.bar-list', [
                'title' => __('IP ranges'),
                'empty' => __('No IP range yet.'),
                'link' => ['href' => route('ip-ranges.index'), 'label' => __('Open IP ranges')],
                'rows' => array_map(fn (array $range): array => ['label' => $range['range'], 'value' => $range['used'], 'percent' => $range['percent'],
                    'display' => __(':used of :total used', ['used' => number_format($range['used']), 'total' => number_format($range['total'])]),
                    'tone' => $range['percent'] >= \App\Support\Dashboard\NeedsAttention::FULL_PERCENT ? 'red' : null], array_slice($this->ranges, 0, 6)),
            ])
        @endcan
        @if ($this->usage !== null)
            <x-ui.card>
                <x-ui.heading>{{ __('Top users today') }}</x-ui.heading>
                @if ($this->usage['today'] === [])
                    <x-ui.text muted class="mt-3">{{ __('No usage yet.') }}</x-ui.text>
                @else
                    <ol class="mt-3 divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                        @foreach ($this->usage['today'] as $user)
                            <li class="flex items-center justify-between gap-3 py-2" wire:key="top-user-{{ $loop->index }}">
                                @if ($user['href'])
                                    <x-ui.link href="{{ $user['href'] }}" wire:navigate class="min-w-0 truncate">{{ $user['username'] }}</x-ui.link>
                                @else
                                    <span class="min-w-0 truncate">{{ $user['username'] }}</span>
                                @endif
                                <span class="shrink-0 tabular-nums text-zinc-600 dark:text-zinc-400">{{ $user['data'] }}</span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-ui.card>
        @endif
    </div>

    @if ($this->attentionItems !== [])
        @include('partials.dashboard.parts.attention-list', ['items' => $this->attentionItems])
    @endif

    @include('partials.dashboard.parts.refused-logins')
    @include('partials.dashboard.parts.figures', ['keys' => $moneyKeys, 'grid' => 'grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4'])
</section>
