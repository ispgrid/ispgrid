{{-- The WAHA card's extras on the providers page: the risk tick, the session, the disk of a WAHA on this server and the install link. --}}
<div class="grid grid-cols-1 gap-3 rounded-md border border-zinc-200 p-3 dark:border-zinc-700">
    <x-ui.checkbox wire:model="wahaRiskAccepted" id="waha-risk" :label="__('I understand WhatsApp may ban this number, and that WAHA is not meant for more than 300 active customers. I use it at my own risk.')" />

    <x-ui.text muted>
        {{ __('Session:') }} <span @class(['font-medium', 'text-deep-green dark:text-signal' => $waha['connected'], 'text-red-600 dark:text-red-400' => ! $waha['connected']])>{{ $waha['status'] }}</span>
        <x-ui.link href="{{ $waha['connectionUrl'] }}" wire:navigate class="ms-2">{{ __('Connection') }}</x-ui.link>
    </x-ui.text>

    @if ($waha['disk'] !== null)
        <x-ui.text @class(['text-amber-700 dark:text-amber-400' => $waha['disk']['warn']]) :muted="! $waha['disk']['warn']">{{ $waha['disk']['text'] }}</x-ui.text>
    @endif

    <x-ui.text muted>
        <a href="{{ $waha['installUrl'] }}" target="_blank" rel="noopener" class="font-medium text-deep-green underline-offset-4 hover:underline focus-visible:underline dark:text-signal">{{ __('Install WAHA on your own server') }}</a>
    </x-ui.text>
</div>
