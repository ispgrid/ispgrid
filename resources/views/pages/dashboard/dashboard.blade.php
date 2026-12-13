<div data-layout="{{ $this->layout->value }}">
    @include('partials.dashboard.'.$this->layout->value)

    @if ($this->addonPanels !== [])
        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach ($this->addonPanels as $panel)
                <div @class(['lg:col-span-2' => $panel['wide']])>
                    <livewire:dynamic-component :is="$panel['component']" :key="'addon-panel-'.$panel['component']" />
                </div>
            @endforeach
        </div>
    @endif
</div>
