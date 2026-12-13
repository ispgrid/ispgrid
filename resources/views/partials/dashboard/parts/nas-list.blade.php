{{-- Every NAS, the down ones first: who is online on each, or how long it has been silent. --}}
@php
    $down = collect($this->routers)->where('up', false)->count();
@endphp
<x-ui.card>
    <div class="flex items-center justify-between gap-3">
        <x-ui.heading>{{ __('NAS') }}</x-ui.heading>
        @if ($down > 0)
            <span class="text-sm font-medium text-red-700 dark:text-red-400">{{ __(':count down', ['count' => $down]) }}</span>
        @elseif ($this->routers !== [])
            <span class="text-sm text-zinc-600 dark:text-zinc-400">{{ __('All up') }}</span>
        @endif
    </div>
    @if ($this->routers === [])
        <x-ui.text muted class="mt-3">{{ __('No NAS yet.') }}</x-ui.text>
    @else
        <ul class="mt-3 divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
            @foreach ($this->routers as $router)
                <li class="flex items-center justify-between gap-3 py-2" wire:key="nas-{{ $router['id'] }}">
                    <span class="flex min-w-0 items-center gap-2">
                        <span @class(['size-2 shrink-0 rounded-full', 'bg-signal' => $router['up'], 'bg-red-500 ring-4 ring-red-100 dark:ring-red-950' => ! $router['up']])></span>
                        <span class="truncate font-medium text-zinc-900 dark:text-white">{{ $router['name'] }}</span>
                    </span>
                    @if ($router['up'])
                        <span class="shrink-0 tabular-nums text-zinc-600 dark:text-zinc-400">{{ __(':count online', ['count' => number_format($router['online'])]) }}</span>
                    @else
                        <span class="shrink-0 font-medium text-red-700 dark:text-red-400">{{ __('Down :for', ['for' => $router['down_for']]) }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
        @if ($this->routers[0]['href'])
            <x-ui.link href="{{ $this->routers[0]['href'] }}" wire:navigate class="mt-3 inline-block text-sm">{{ __('Open NAS') }}</x-ui.link>
        @endif
    @endif
</x-ui.card>
