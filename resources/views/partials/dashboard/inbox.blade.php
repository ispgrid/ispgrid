{{-- B, Action inbox: what needs doing as a list of tasks, with the figures of the moment beside it. --}}
@php
    $count = count($this->attentionItems);
    $sentence = match (true) {
        $count === 0 => __('Nothing needs you today.'),
        $count === 1 => __('One thing needs you today.'),
        default => __(':count things need you today.', ['count' => $count]),
    };
@endphp
<section class="grid grid-cols-1 gap-6">
    @include('partials.dashboard.parts.header', ['subtitle' => __('Hello, :name.', ['name' => auth()->user()->name]).' '.$sentence])
    @include('partials.dashboard.parts.addon-cards')

    <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @include('partials.dashboard.parts.task-cards')
        </div>
        <div class="grid gap-6">
            <x-ui.card>
                <x-ui.heading>{{ __('Right now') }}</x-ui.heading>
                <div class="mt-2">@include('partials.dashboard.parts.trend-rows', ['keys' => ['online', 'active', 'renewed-today', 'new-today', 'expiring-today']])</div>
            </x-ui.card>
            @include('partials.dashboard.parts.money-today')
            @include('partials.dashboard.parts.nas-list')
        </div>
    </div>

    @include('partials.dashboard.parts.refused-logins')
</section>
