{{-- Everything that needs attention as one list, red first: a colored count, what it is, a line of detail, and a
     link to the list behind it when the role can open that list. --}}
@php
    $red = collect($items)->contains('tone', 'red');
@endphp
<x-ui.card :class="$cardClass ?? ''">
    <x-ui.heading @class(['flex items-center gap-2', 'text-red-700! dark:text-red-400!' => $red])>
        {{ __('Needs attention') }}
        @if ($items !== [])
            <x-ui.badge :color="$red ? 'red' : 'amber'">{{ count($items) }}</x-ui.badge>
        @endif
    </x-ui.heading>
    @if ($items === [])
        <p class="mt-3 flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-400">
            <x-ui.icon name="check-circle" class="size-5 text-deep-green dark:text-signal" />
            {{ __('Nothing needs attention right now.') }}
        </p>
    @else
        <ul class="-mx-2 mt-3 divide-y divide-zinc-100 dark:divide-zinc-800">
            @foreach ($items as $item)
                @php
                    $tag = $item['href'] ? 'a' : 'div';
                    $chip = $item['tone'] === 'red' ? 'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-950/50 dark:text-amber-300';
                    $number = $item['tone'] === 'red' ? 'text-red-700 dark:text-red-300' : 'text-amber-700 dark:text-amber-300';
                @endphp
                <li wire:key="attention-item-{{ $item['key'] }}">
                    <{{ $tag }} @if ($item['href']) href="{{ $item['href'] }}" wire:navigate @endif
                        @class(['flex items-center gap-3 rounded-lg px-2 py-2.5', 'hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-zinc-500 dark:hover:bg-zinc-800/60' => $item['href']])>
                        <span @class(['grid size-8 shrink-0 place-items-center rounded-lg', $chip])><x-ui.icon :name="$item['icon']" class="size-4" /></span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm">
                                <span @class(['font-semibold tabular-nums', $number])>{{ $item['value'] }}</span>
                                <span class="font-medium text-zinc-900 dark:text-white">{{ $item['title'] }}</span>
                            </span>
                            @if ($item['detail'])
                                <span class="block text-xs text-zinc-600 dark:text-zinc-400">{{ $item['detail'] }}</span>
                            @endif
                        </span>
                        @if ($item['href'])
                            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" class="size-4 shrink-0 text-zinc-400 rtl:rotate-180"><path fill-rule="evenodd" d="M8.22 5.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06-1.06L11.94 10 8.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" /></svg>
                        @endif
                    </{{ $tag }}>
                </li>
            @endforeach
        </ul>
    @endif
</x-ui.card>
