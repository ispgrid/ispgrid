<section class="grid max-w-3xl grid-cols-1 gap-6">
    <div>
        <x-ui.heading level="1" size="xl">{{ __('Install WAHA on your own server') }}</x-ui.heading>
        <x-ui.text muted class="mt-1">{{ __('WAHA links one ordinary WhatsApp number to the panel, like WhatsApp Web. It is not the official WhatsApp API. Read this before you install it.') }}</x-ui.text>
    </div>

    <x-ui.card class="grid grid-cols-1 gap-3">
        <x-ui.heading>{{ __('Risks') }}</x-ui.heading>
        <ul class="grid list-disc gap-2 ps-5 text-sm text-zinc-700 dark:text-zinc-300">
            <li>{{ __('WhatsApp may ban the number for good. 5 to 10 spam reports can be enough.') }}</li>
            <li>{{ __('It is not meant for more than 300 active customers. Above that, use the official WhatsApp API (wacrm).') }}</li>
            <li>{{ __('Use a separate business number, give it a profile photo and a name, and start with customers who already chat with you.') }}</li>
            <li>{{ __('The panel sends one message at a time, 30 to 120 seconds apart, and at most 4 an hour to one customer. That lowers the risk; it does not remove it.') }}</li>
        </ul>
    </x-ui.card>

    <x-ui.card class="grid grid-cols-1 gap-3">
        <x-ui.heading>{{ __('What it needs') }}</x-ui.heading>
        <ul class="grid list-disc gap-2 ps-5 text-sm text-zinc-700 dark:text-zinc-300">
            <li>{{ __('A Linux server with Docker (the script installs it), about 500 MB of memory and 3 GB of disk for WAHA.') }}</li>
            <li>{{ __('On this ISPGrid server, that memory and disk come out of what the panel and RADIUS use. The script stops if the server has less than 1 GB of memory or 4 GB of free disk.') }}</li>
            <li>{{ __('WAHA keeps its data on a fixed 3 GB volume and downloads no media or chat history.') }}</li>
            <li>{{ __('On another server, WAHA only lets this panel in. The API key travels unencrypted unless you put HTTPS in front of it.') }}</li>
        </ul>
    </x-ui.card>

    <x-ui.card class="grid grid-cols-1 gap-4">
        <x-ui.checkbox wire:model.live="agreed" id="waha-agree" :label="__('I understand and agree')" />

        @if ($this->commands !== null)
            <div class="grid grid-cols-1 gap-2">
                <x-ui.heading>{{ __('On this ISPGrid server') }}</x-ui.heading>
                <x-ui.text>{{ __('Run this over SSH. It fills in the WAHA address and key under Providers; WAHA stays off until you tick the risk box there.') }}</x-ui.text>
                <pre dir="ltr" class="overflow-x-auto rounded-md bg-zinc-100 p-3 text-sm dark:bg-zinc-800">{{ $this->commands['local'] }}</pre>
            </div>

            <div class="grid grid-cols-1 gap-2">
                <x-ui.heading>{{ __('On another server') }}</x-ui.heading>
                <x-ui.input wire:model.live.debounce.500ms="panelIp" dir="ltr" :label="__('This panel\'s IP address, as the WAHA server sees it')" />
                <x-ui.text>{{ __('Run this on the other server as root. It prints the WAHA address and API key to paste under Providers.') }}</x-ui.text>
                <pre dir="ltr" class="overflow-x-auto rounded-md bg-zinc-100 p-3 text-sm whitespace-pre-wrap break-all dark:bg-zinc-800">{{ $this->commands['remote'] }}</pre>
            </div>
        @endif
    </x-ui.card>
</section>
