{{-- Data the network carried on each of the last 5 days, for staff who see customers. --}}
@if ($this->usage !== null)
    <x-ui.card>
        <x-ui.heading>{{ __('Data used') }}</x-ui.heading>
        @if ($this->usage['days'] === [])
            <x-ui.text muted class="mt-3">{{ __('No usage yet.') }}</x-ui.text>
        @else
            <ul class="mt-3 divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @foreach ($this->usage['days'] as $day)
                    <li class="flex items-center justify-between gap-3 py-2" wire:key="data-day-{{ $loop->index }}">
                        <span class="text-zinc-700 dark:text-zinc-300">{{ $day['day'] }}</span>
                        <span class="tabular-nums text-zinc-900 dark:text-white">{{ $day['total'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
@endif
