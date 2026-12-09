{{-- Record payment, Remove payment and Cancel invoice (ManagesInvoices). $canRecord, $canRemove, $canCancel: what this staff member may do. --}}
@if ($canRecord)
    <x-ui.modal name="billing-record-payment" width="lg">
        <x-slot:header>
            <x-ui.heading size="lg">{{ __('Record payment') }}</x-ui.heading>
        </x-slot:header>

        <form id="billing-record-payment-form" wire:submit="recordPayment" class="grid grid-cols-1 gap-5" novalidate>
            @include('partials.payment-fields', ['total' => $this->payingBalance, 'withSwitch' => false, 'idPrefix' => 'record'])
        </form>

        <x-slot:footer>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'billing-record-payment' })">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button type="submit" form="billing-record-payment-form">{{ __('Record payment') }}</x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>

@endif

@if ($canRemove)
    <x-ui.modal name="billing-remove-payment">
        <form wire:submit="removePayment" class="grid grid-cols-1 gap-5" novalidate>
            <x-ui.heading size="lg">{{ __('Remove payment') }}</x-ui.heading>
            <x-ui.text>{{ __('The invoice owes this amount again. The payment stays in the list, struck through.') }}</x-ui.text>
            <x-ui.input wire:model="remove_reason" :label="__('Reason')" maxlength="255" />
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'billing-remove-payment' })">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="danger">{{ __('Remove payment') }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
@endif

@if ($canCancel)
    <x-ui.modal name="billing-cancel-invoice">
        <form wire:submit="cancelInvoice" class="grid grid-cols-1 gap-5" novalidate>
            <x-ui.heading size="lg">{{ __('Cancel invoice') }}</x-ui.heading>
            <x-ui.text>{{ __('The invoice keeps its number and owes nothing.') }}</x-ui.text>
            @if ($this->cancellingRecharge !== null)
                <x-ui.alert :variant="$this->cancellingRecharge['mode'] === 'older' ? 'info' : 'warning'">{{ $this->cancellingRecharge['text'] }}</x-ui.alert>
            @endif
            <x-ui.input wire:model="cancel_reason" :label="__('Reason')" maxlength="255" />
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'billing-cancel-invoice' })">{{ __('Keep it') }}</x-ui.button>
                <x-ui.button type="submit" variant="danger">{{ __('Cancel invoice') }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
@endif
