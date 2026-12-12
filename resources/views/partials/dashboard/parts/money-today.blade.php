{{-- Money in today and each day this month, for View sales. --}}
@php
    $today = $this->figures['collected-today'] ?? $this->figures['sales-today'] ?? null;
@endphp
@if ($today !== null)
    <x-ui.card>
        <x-ui.heading>{{ __('Money today') }}</x-ui.heading>
        <p class="mt-3 text-2xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $today['value'] }}</p>
        <x-ui.text muted class="text-sm">{{ $today['label'] }}</x-ui.text>
        <div class="mt-4">@include('partials.dashboard.parts.day-bars')</div>
    </x-ui.card>
@endif
