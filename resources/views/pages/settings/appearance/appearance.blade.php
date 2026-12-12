<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Appearance')" :subheading="__('Update the appearance settings for your account')">
        <div class="inline-flex gap-1 rounded-lg border border-zinc-200 p-1 dark:border-zinc-700" role="radiogroup" aria-label="{{ __('Appearance') }}">
            @foreach ($this->modes as $value => $mode)
                <button
                    type="button"
                    role="radio"
                    x-on:click="$store.appearance.set(@js($value))"
                    x-bind:aria-checked="$store.appearance.value === @js($value)"
                    x-bind:class="$store.appearance.value === @js($value)
                        ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900'
                        : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800'"
                    class="flex items-center gap-2 rounded-md px-3 py-1.5 text-sm font-medium"
                >
                    <x-ui.icon :name="$mode['icon']" class="size-4" />
                    {{ $mode['label'] }}
                </button>
            @endforeach
        </div>

        <div class="mt-10 grid grid-cols-1 gap-3">
            <div>
                <x-ui.heading>{{ __('Dashboard') }}</x-ui.heading>
                <x-ui.text muted class="mt-1">{{ __('What the dashboard shows first when you open the panel.') }}</x-ui.text>
            </div>
            @error('dashboardLayout')
                <x-ui.alert variant="danger">{{ $message }}</x-ui.alert>
            @enderror
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2" role="radiogroup" aria-label="{{ __('Dashboard') }}">
                @foreach ($this->layouts as $value => $layout)
                    <button
                        type="button"
                        role="radio"
                        wire:key="layout-{{ $value === '' ? 'default' : $value }}"
                        wire:click="chooseLayout(@js($value))"
                        aria-checked="{{ $dashboardLayout === $value ? 'true' : 'false' }}"
                        @class([
                            'flex flex-col items-start gap-1 rounded-lg border p-3 text-start focus-visible:outline-2 focus-visible:outline-zinc-500',
                            'border-deep-green bg-mint/60 ring-1 ring-deep-green dark:border-signal dark:bg-green-950/40 dark:ring-signal' => $dashboardLayout === $value,
                            'border-zinc-200 hover:border-zinc-400 dark:border-zinc-700 dark:hover:border-zinc-500' => $dashboardLayout !== $value,
                        ])
                    >
                        <span class="flex items-center gap-2 text-sm font-medium text-zinc-900 dark:text-white">
                            @if ($dashboardLayout === $value)
                                <x-ui.icon name="check-circle" class="size-4 text-deep-green dark:text-signal" />
                            @endif
                            {{ $layout['label'] }}
                        </span>
                        <span class="text-xs text-zinc-600 dark:text-zinc-400">{{ $layout['description'] }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    </x-pages::settings.layout>
</section>
