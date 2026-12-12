{{-- Everything that needs attention as task cards, with a filter by area (Alpine, no request). --}}
@php
    $items = $this->attentionItems;
    $areas = collect($items)->countBy('area');
    $areaNames = ['renewals' => __('Renewals'), 'customers' => __('Customers'), 'money' => __('Money'), 'network' => __('Network'), 'server' => __('Server'), 'addon' => __('Add-ons')];
@endphp
<div x-data="{ area: 'all' }" class="grid gap-4">
    @if ($areas->count() > 1)
        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Show') }}">
            @foreach (['all' => count($items)] + $areas->all() as $area => $count)
                <button type="button" x-on:click="area = '{{ $area }}'" x-bind:aria-pressed="area === '{{ $area }}'"
                    x-bind:class="area === '{{ $area }}' ? 'bg-ink text-white dark:bg-white dark:text-ink' : 'bg-white text-zinc-700 hover:bg-zinc-50 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800'"
                    class="rounded-full border border-zinc-200 px-3 py-1.5 text-sm focus-visible:outline-2 focus-visible:outline-zinc-500 dark:border-zinc-700">
                    {{ $area === 'all' ? __('All') : ($areaNames[$area] ?? $area) }} <span class="tabular-nums opacity-70">{{ $count }}</span>
                </button>
            @endforeach
        </div>
    @endif

    @if ($items === [])
        <x-ui.card class="flex items-center gap-3">
            <x-ui.icon name="check-circle" class="size-6 text-deep-green dark:text-signal" />
            <x-ui.text>{{ __('Nothing needs attention right now.') }}</x-ui.text>
        </x-ui.card>
    @else
        <ul class="grid gap-3">
            @foreach ($items as $item)
                <li wire:key="task-{{ $item['key'] }}" x-show="area === 'all' || area === '{{ $item['area'] }}'"
                    @class(['flex items-start gap-4 rounded-xl border border-zinc-200 border-s-4 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900',
                        'border-s-red-500' => $item['tone'] === 'red', 'border-s-amber-500' => $item['tone'] !== 'red'])>
                    <span @class(['grid size-10 shrink-0 place-items-center rounded-lg',
                        'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300' => $item['tone'] === 'red',
                        'bg-amber-100 text-amber-700 dark:bg-amber-950/50 dark:text-amber-300' => $item['tone'] !== 'red'])>
                        <x-ui.icon :name="$item['icon']" class="size-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-ui.badge color="zinc">{{ $areaNames[$item['area']] ?? $item['area'] }}</x-ui.badge>
                            @if ($item['tone'] === 'red')
                                <x-ui.badge color="red">{{ __('Urgent') }}</x-ui.badge>
                            @endif
                        </div>
                        <p class="mt-1.5 text-sm">
                            <span @class(['font-semibold tabular-nums', 'text-red-700 dark:text-red-300' => $item['tone'] === 'red', 'text-amber-700 dark:text-amber-300' => $item['tone'] !== 'red'])>{{ $item['value'] }}</span>
                            <span class="font-medium text-zinc-900 dark:text-white">{{ $item['title'] }}</span>
                        </p>
                        @if ($item['detail'])
                            <p class="mt-0.5 text-sm text-zinc-600 dark:text-zinc-400">{{ $item['detail'] }}</p>
                        @endif
                    </div>
                    @if ($item['href'])
                        <x-ui.button size="sm" variant="secondary" href="{{ $item['href'] }}" wire:navigate>{{ __('Open') }}</x-ui.button>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
