{{-- Dashboard figures by key, in the order given; a key this staff member does not get is left out. --}}
@php
    $shown = array_values(array_filter(array_map(fn (string $key): ?array => $this->figures[$key] ?? null, $keys)));
@endphp
@if ($shown !== [])
    <div class="{{ $grid ?? 'grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4' }}">
        @foreach ($shown as $figure)
            <x-ui.stat wire:key="figure-{{ $figure['key'] }}" :label="$figure['label']" :value="$figure['value']" :href="$figure['href']" :tone="$figure['tone']"
                :icon="$figure['icon']" :hint="$figure['hint']" :trend="$figure['trend']" :caption="$figure['caption']" :compact="$figure['compact']" />
        @endforeach
    </div>
@endif
