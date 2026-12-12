{{-- The page heading every layout opens with, then the warnings about NAS whose RouterOS is too old. --}}
<div class="flex flex-wrap items-end justify-between gap-3">
    <div>
        <x-ui.heading level="1" size="xl">{{ __('Dashboard') }}</x-ui.heading>
        <x-ui.text muted class="mt-1">{{ $subtitle }}</x-ui.text>
    </div>
    {{ $aside ?? '' }}
</div>

@foreach ($this->outdatedRouters as $outdated)
    <x-ui.alert variant="warning" wire:key="outdated-{{ $outdated['id'] }}">
        <span class="font-medium">{{ $outdated['router'] }}</span>
        <span>{{ $outdated['warning'] }}</span>
        @can('view-network')
            <x-ui.link href="{{ route('routers.index') }}" wire:navigate>{{ __('Open NAS') }}</x-ui.link>
        @endcan
    </x-ui.alert>
@endforeach
