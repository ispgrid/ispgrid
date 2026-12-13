{{-- Cards add-ons put on the dashboard (DashboardCards), apart from the warnings, which are in the attention list. --}}
@if ($this->addonFigures !== [])
    <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-[repeat(auto-fit,minmax(11rem,1fr))]">
        @foreach ($this->addonFigures as $figure)
            <x-ui.stat wire:key="addon-figure-{{ $figure['key'] }}" :label="$figure['label']" :value="$figure['value']" :href="$figure['href']" :tone="$figure['tone']"
                :icon="$figure['icon']" :hint="$figure['hint']" :trend="$figure['trend']" :caption="$figure['caption']" :compact="$figure['compact']" />
        @endforeach
    </div>
@endif
