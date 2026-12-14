{{-- A, Command center: the state of the system, four headline figures, what needs attention beside the money, then
     renewals, NAS and plans, data usage. --}}
@php
    $pick = fn (array $keys): ?string => collect($keys)->first(fn (string $key): bool => isset($this->figures[$key]));
    $headline = array_values(array_filter([
        $pick(['online']), $pick(['active']), $pick(['collected-month', 'sales-month', 'expiring-today']), $pick(['dues', 'sales-today', 'expiring']),
    ]));
@endphp
<section class="grid grid-cols-1 gap-6">
    @include('partials.dashboard.parts.header', ['subtitle' => now()->translatedFormat('l, j F Y')])
    @include('partials.dashboard.parts.status-strip')
    @include('partials.dashboard.parts.figures', ['keys' => $headline])
    @include('partials.dashboard.parts.addon-cards')

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <div class="lg:col-span-2">
            @include('partials.dashboard.parts.attention-list', ['items' => $this->attentionItems, 'cardClass' => 'h-full'])
        </div>
        <div class="lg:col-span-3">
            @if ($this->moneyMonths !== [])
                @include('partials.dashboard.parts.month-bars', ['cardClass' => 'h-full'])
            @else
                <x-ui.card class="h-full">
                    <x-ui.heading>{{ __('Expiring in the next 14 days') }}</x-ui.heading>
                    <div class="mt-4">@include('partials.dashboard.parts.forecast-bars', ['days' => 14])</div>
                </x-ui.card>
            @endif
        </div>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card>
            <x-ui.heading>{{ __('Renewals') }}</x-ui.heading>
            <dl class="mt-4 grid grid-cols-3 gap-3">
                @foreach (['expiring-today', 'renewed-today', 'new-month'] as $key)
                    @isset($this->figures[$key])
                        @php($figure = $this->figures[$key])
                        <div>
                            <dt class="text-xs text-zinc-600 dark:text-zinc-400">{{ $figure['label'] }}</dt>
                            <dd @class(['mt-1 text-xl font-semibold tabular-nums',
                                'text-amber-700 dark:text-amber-300' => $figure['tone'] === 'amber',
                                'text-zinc-900 dark:text-white' => $figure['tone'] !== 'amber'])>
                                @if ($figure['href'])
                                    <a href="{{ $figure['href'] }}" wire:navigate class="hover:underline">{{ $figure['value'] }}</a>
                                @else
                                    {{ $figure['value'] }}
                                @endif
                            </dd>
                        </div>
                    @endisset
                @endforeach
            </dl>
            <h3 class="mt-6 text-sm font-medium text-zinc-900 dark:text-white">{{ __('Next 7 days') }}</h3>
            <div class="mt-3">@include('partials.dashboard.parts.forecast-bars', ['days' => 7])</div>
        </x-ui.card>
        @include('partials.dashboard.parts.nas-list')
        @include('partials.dashboard.parts.top-plans')
    </div>

    @include('partials.dashboard.parts.usage')
    @include('partials.dashboard.parts.refused-logins')
</section>
