{{-- C, Money first: this month's money in front, then the customers and the network. Without View sales it shows
     what needs attention and the renewals ahead instead. --}}
@php
    $month = $this->figures['collected-month'] ?? $this->figures['sales-month'] ?? null;
@endphp
<section class="grid grid-cols-1 gap-6">
    @include('partials.dashboard.parts.header', ['subtitle' => __(':month, day :day of :days', [
        'month' => now()->translatedFormat('F Y'), 'day' => now()->day, 'days' => now()->daysInMonth,
    ])])

    @if ($this->attentionItems !== [])
        <ul class="flex flex-wrap gap-2 text-sm" aria-label="{{ __('Needs attention') }}">
            @foreach ($this->attentionItems as $item)
                <li wire:key="chip-{{ $item['key'] }}">
                    <{{ $item['href'] ? 'a' : 'span' }} @if ($item['href']) href="{{ $item['href'] }}" wire:navigate @endif
                        @class(['inline-flex items-center gap-1.5 rounded-full border px-3 py-1',
                            'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200' => $item['tone'] === 'red',
                            'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200' => $item['tone'] !== 'red',
                            'hover:underline' => $item['href']])>
                        <x-ui.icon :name="$item['icon']" class="size-4" />
                        <span class="font-semibold tabular-nums">{{ $item['value'] }}</span> {{ $item['title'] }}
                    </{{ $item['href'] ? 'a' : 'span' }}>
                </li>
            @endforeach
        </ul>
    @endif

    @include('partials.dashboard.parts.addon-cards')

    @if ($month !== null)
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
            <x-ui.card class="lg:col-span-2">
                <x-ui.text muted class="text-sm">{{ $month['label'] }}</x-ui.text>
                <p class="mt-1 text-4xl font-semibold tracking-tight tabular-nums text-zinc-900 dark:text-white">{{ $month['value'] }}</p>
                <dl class="mt-6 grid gap-3 text-sm">
                    @isset($this->figures['invoiced-month'])
                        <div class="flex justify-between gap-3">
                            <dt class="text-zinc-600 dark:text-zinc-400">{{ $this->figures['invoiced-month']['label'] }}</dt>
                            <dd class="tabular-nums text-zinc-900 dark:text-white">{{ $this->figures['invoiced-month']['value'] }}</dd>
                        </div>
                    @endisset
                    @if ($this->collectedShare !== null)
                        <div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Collected of invoiced') }}</dt>
                                <dd class="tabular-nums text-zinc-900 dark:text-white">{{ $this->collectedShare }}%</dd>
                            </div>
                            <div class="mt-1.5 h-1.5 rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div class="h-1.5 rounded-full bg-green-700 dark:bg-green-500" style="width: {{ min(100, $this->collectedShare) }}%"></div>
                            </div>
                        </div>
                    @endif
                    @isset($this->figures['dues'])
                        <div class="flex justify-between gap-3">
                            <dt class="text-zinc-600 dark:text-zinc-400">{{ $this->figures['dues']['label'] }}</dt>
                            <dd @class(['tabular-nums font-medium', 'text-red-700 dark:text-red-300' => $this->figures['dues']['tone'] === 'red', 'text-zinc-900 dark:text-white' => $this->figures['dues']['tone'] !== 'red'])>
                                @if ($this->figures['dues']['href'])
                                    <a href="{{ $this->figures['dues']['href'] }}" wire:navigate class="hover:underline">{{ $this->figures['dues']['value'] }}</a>
                                @else
                                    {{ $this->figures['dues']['value'] }}
                                @endif
                            </dd>
                        </div>
                    @endisset
                </dl>
            </x-ui.card>
            <div class="lg:col-span-3">@include('partials.dashboard.parts.month-bars', ['cardClass' => 'h-full'])</div>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @if ($this->moneyMethods !== [])
                @include('partials.dashboard.parts.bar-list', [
                    'title' => __('Collected this month by method'),
                    'empty' => __('Nothing collected this month yet.'),
                    'rows' => array_map(fn (array $method): array => ['label' => $method['method'], 'display' => $method['amount'], 'value' => $method['value']], $this->moneyMethods),
                ])
            @endif
            <x-ui.card @class(['lg:col-span-2' => $this->moneyMethods === []])>
                <x-ui.heading>{{ __('Each day this month') }}</x-ui.heading>
                <div class="mt-4">@include('partials.dashboard.parts.day-bars')</div>
            </x-ui.card>
        </div>
    @else
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
            <div class="lg:col-span-2">@include('partials.dashboard.parts.attention-list', ['items' => $this->attentionItems, 'cardClass' => 'h-full'])</div>
            <x-ui.card class="lg:col-span-3">
                <x-ui.heading>{{ __('Expiring in the next 14 days') }}</x-ui.heading>
                <div class="mt-4">@include('partials.dashboard.parts.forecast-bars', ['days' => 14])</div>
            </x-ui.card>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card>
            <x-ui.heading>{{ __('Customers') }}</x-ui.heading>
            <div class="mt-2">@include('partials.dashboard.parts.trend-rows', ['keys' => ['online', 'active', 'expiring-today', 'renewed-today', 'new-month']])</div>
        </x-ui.card>
        @include('partials.dashboard.parts.nas-list')
        @include('partials.dashboard.parts.top-plans')
        @include('partials.dashboard.parts.data-used')
    </div>
</section>
