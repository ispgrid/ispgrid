<section class="grid max-w-3xl grid-cols-1 gap-6" @if ($this->state['needsLink']) wire:poll.15s="refresh" @endif>
    <div>
        <x-ui.link href="{{ route('notifications.providers') }}" wire:navigate class="text-sm">{{ __('Notification providers') }}</x-ui.link>
        <x-ui.heading level="1" size="xl" class="mt-2">{{ __('WhatsApp connection') }}</x-ui.heading>
        <x-ui.text muted class="mt-1">{{ __('The WhatsApp number WAHA sends from. Messages wait while it is not connected.') }}</x-ui.text>
    </div>

    @if (! $this->state['configured'])
        <x-ui.alert variant="warning">{{ __('Save the WAHA address and API key under Providers first.') }}</x-ui.alert>
    @else
        <x-ui.card class="grid grid-cols-1 gap-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <x-ui.heading>{{ $this->state['label'] }}</x-ui.heading>
                    @if ($this->state['name'] !== null)
                        <x-ui.text muted>{{ $this->state['name'] }}</x-ui.text>
                    @endif
                    @if ($this->state['failed'])
                        <x-ui.text muted>{{ __('The QR code ran out before it was scanned, or WhatsApp dropped the link. Start the session for a new QR code.') }}</x-ui.text>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button variant="secondary" wire:click="refresh">{{ __('Check again') }}</x-ui.button>
                    @if ($this->state['canStart'])
                        <x-ui.button wire:click="start">{{ __('Start the session') }}</x-ui.button>
                    @endif
                    @if ($this->state['connected'])
                        <x-ui.button variant="danger" x-on:click="$dispatch('modal-open', { name: 'waha-logout' })">{{ __('Log out') }}</x-ui.button>
                    @endif
                </div>
            </div>

            @if ($this->state['phone'] !== null)
                <x-ui.text>{{ $this->state['phone'] }}</x-ui.text>
            @endif
        </x-ui.card>

        @if ($this->state['needsLink'])
            <x-ui.card class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="grid grid-cols-1 content-start gap-3">
                    <x-ui.heading>{{ __('Link with the QR code') }}</x-ui.heading>
                    <x-ui.text>{{ __('Open WhatsApp, Linked devices, Link a device, scan this') }}</x-ui.text>
                    @if ($qr !== null)
                        <img src="{{ $qr }}" alt="{{ __('QR code to link WhatsApp') }}" class="size-64 rounded-md bg-white p-2" />
                    @else
                        <x-ui.text muted>{{ __('The QR code is not ready yet. It refreshes every 15 seconds.') }}</x-ui.text>
                    @endif
                </div>
                <form wire:submit="requestCode" class="grid grid-cols-1 content-start gap-3">
                    <x-ui.heading>{{ __('Link with a phone number') }}</x-ui.heading>
                    <x-ui.input wire:model="pairingPhone" type="tel" inputmode="numeric" :label="__('WhatsApp number to link')" />
                    <div>
                        <x-ui.button type="submit" variant="secondary">{{ __('Get a pairing code') }}</x-ui.button>
                    </div>
                    @if ($pairingCode !== null)
                        <x-ui.text>{{ __('In WhatsApp: Linked devices, Link a device, Link with phone number instead. Enter:') }}</x-ui.text>
                        <p class="font-mono text-2xl tracking-widest">{{ $pairingCode }}</p>
                    @endif
                </form>
            </x-ui.card>
        @endif

        <x-ui.modal name="waha-logout">
            <div class="grid grid-cols-1 gap-4">
                <x-ui.heading>{{ __('Log out of WhatsApp?') }}</x-ui.heading>
                <x-ui.text>{{ __('WhatsApp unlinks this number from WAHA. It has to be linked again with the QR code before any message goes out. Do this only to change numbers.') }}</x-ui.text>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button variant="danger" wire:click="logout">{{ __('Log out') }}</x-ui.button>
                    <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'waha-logout' })">{{ __('Cancel') }}</x-ui.button>
                </div>
            </div>
        </x-ui.modal>
    @endif
</section>
