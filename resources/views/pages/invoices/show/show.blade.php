<section class="grid grid-cols-1 gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <x-ui.heading level="1" size="xl">{{ $this->printed['title'] }} {{ $this->printed['number'] }}</x-ui.heading>
                <x-ui.badge :color="$this->status['color']">{{ $this->status['label'] }}</x-ui.badge>
            </div>
            <x-ui.text muted class="mt-1">
                <x-ui.link href="{{ route('customers.show', ['account' => $this->accountId, 'tab' => 'billing']) }}" wire:navigate>{{ $this->printed['customer']['billing_lines'][0] ?? $this->printed['customer']['username'] }}</x-ui.link>
                ({{ $this->printed['customer']['username'] }}@if ($this->printed['customer']['account_number']), {{ $this->printed['customer']['account_number'] }}@endif)
            </x-ui.text>
            @if ($this->related['replaces'])
                <x-ui.text muted class="mt-1">{{ __('Replaces') }} <x-ui.link href="{{ route('invoices.show', $this->related['replaces']['id']) }}" wire:navigate>{{ $this->related['replaces']['number'] }}</x-ui.link></x-ui.text>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            <x-ui.button variant="secondary" href="{{ route('invoices.pdf', $this->invoiceId) }}" icon="arrow-down-tray">{{ __('Download PDF') }}</x-ui.button>
            <x-ui.button variant="secondary" href="{{ route('invoices.pdf', ['invoice' => $this->invoiceId, 'print' => 1]) }}" target="_blank" rel="noopener">{{ __('Print') }}</x-ui.button>
            @if ($this->can['open'] && $this->can['record'])
                <x-ui.button wire:click="openRecordPayment({{ $this->invoiceId }})">{{ __('Record payment') }}</x-ui.button>
            @endif
            @if (! $this->can['cancelled'] && $this->can['cancel'])
                <x-ui.button variant="ghost" wire:click="openCancelInvoice({{ $this->invoiceId }})">{{ __('Cancel invoice') }}</x-ui.button>
            @endif
            @if (! $this->can['cancelled'] && $this->can['reissue'])
                <x-ui.button variant="ghost" wire:click="openReissueInvoice({{ $this->invoiceId }})">{{ __('Cancel and reissue') }}</x-ui.button>
            @endif
        </div>
    </div>

    @if ($this->printed['cancelled'])
        <x-ui.alert variant="danger">
            {{ __('Cancelled: :reason', ['reason' => $this->printed['cancel_reason']]) }}
            @if ($this->related['replaced_by'])
                {{ __('Replaced by') }} <x-ui.link href="{{ route('invoices.show', $this->related['replaced_by']['id']) }}" wire:navigate>{{ $this->related['replaced_by']['number'] }}</x-ui.link>.
            @endif
        </x-ui.alert>
    @endif

    <x-ui.card class="grid grid-cols-1 gap-6">
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div class="text-sm">
                <p class="font-semibold">{{ $this->printed['company']['name'] }}</p>
                @foreach ($this->printed['company']['lines'] as $line)
                    <p>{{ $line }}</p>
                @endforeach
                @if ($this->printed['company']['tax'])
                    <p>{{ $this->printed['company']['tax'] }}</p>
                @endif
            </div>
            <dl class="grid grid-cols-[7rem_minmax(0,1fr)] sm:grid-cols-[9rem_minmax(0,1fr)] gap-x-3 gap-y-1 text-sm">
                <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Invoice date') }}</dt><dd>{{ $this->printed['date'] }}</dd>
                <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Due date') }}</dt><dd>{{ $this->printed['due_date'] }}</dd>
                @if ($this->printed['place_of_supply'])
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ __('Place of supply') }}</dt><dd>{{ $this->printed['place_of_supply'] }}</dd>
                @endif
                @if ($this->printed['bill_period'])
                    <dt class="text-zinc-600 dark:text-zinc-400">{{ $this->printed['period_label'] ?? __('Bill period') }}</dt><dd>{{ $this->printed['bill_period'] }}</dd>
                @endif
            </dl>
        </div>

        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 text-sm">
            <div>
                <p class="text-xs uppercase text-zinc-600 dark:text-zinc-400">{{ __('Bill to') }}</p>
                @foreach ($this->printed['customer']['billing_lines'] as $line)
                    <p @class(['font-semibold' => $loop->first])>{{ $line }}</p>
                @endforeach
                @if ($this->printed['customer']['mobile'])
                    <p>{{ __('Mobile') }}: {{ $this->printed['customer']['mobile'] }}</p>
                @endif
                @if ($this->printed['customer']['email'])
                    <p>{{ __('Email') }}: {{ $this->printed['customer']['email'] }}</p>
                @endif
                @if ($this->printed['customer']['tax_number'])
                    <p>{{ $this->printed['customer']['tax_label'] }}: {{ $this->printed['customer']['tax_number'] }}</p>
                @endif
            </div>
            @if ($this->printed['customer']['connectivity_lines'] !== [])
                <div>
                    <p class="text-xs uppercase text-zinc-600 dark:text-zinc-400">{{ __('Installation address') }}</p>
                    @foreach ($this->printed['customer']['connectivity_lines'] as $line)
                        <p>{{ $line }}</p>
                    @endforeach
                </div>
            @endif
        </div>

        <x-ui.table>
            <x-slot:head>
                <x-ui.th>{{ __('Description') }}</x-ui.th>
                @if ($this->printed['item_code_label'])
                    <x-ui.th>{{ $this->printed['item_code_label'] }}</x-ui.th>
                @endif
                <x-ui.th class="text-end">{{ __('Quantity') }}</x-ui.th>
                <x-ui.th class="text-end">{{ __('Unit price') }}</x-ui.th>
                <x-ui.th class="text-end">{{ __('Discount') }}</x-ui.th>
                <x-ui.th class="text-end">{{ __('Amount') }}</x-ui.th>
            </x-slot:head>
            @foreach ($this->printed['lines'] as $line)
                <tr wire:key="line-{{ $line['position'] }}">
                    <x-ui.td>
                        <span class="font-medium">{{ $line['description'] }}</span>
                        @if ($line['sub_description'])
                            <span class="block text-xs text-zinc-600 dark:text-zinc-400">{{ $line['sub_description'] }}</span>
                        @endif
                    </x-ui.td>
                    @if ($this->printed['item_code_label'])
                        <x-ui.td>{{ $line['item_code'] }}</x-ui.td>
                    @endif
                    <x-ui.td class="text-end tabular-nums">{{ $line['quantity'] }}</x-ui.td>
                    <x-ui.td class="text-end tabular-nums">{{ $line['rate'] }}</x-ui.td>
                    <x-ui.td class="text-end tabular-nums">{{ $line['discount'] }}</x-ui.td>
                    <x-ui.td class="text-end tabular-nums">{{ $line['amount'] }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>

        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
            <p class="text-sm">{{ $this->printed['total_in_words'] }}</p>
            <dl class="grid grid-cols-1 gap-1 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-zinc-600 dark:text-zinc-400">{{ __('Taxable') }}</dt><dd class="tabular-nums">{{ $this->printed['taxable_total'] }}</dd></div>
                @foreach ($this->printed['tax_lines'] as $tax)
                    <div class="flex justify-between gap-4"><dt class="text-zinc-600 dark:text-zinc-400">{{ $tax['label'] }}</dt><dd class="tabular-nums">{{ $tax['amount'] }}</dd></div>
                @endforeach
                @if ($this->printed['round_off'])
                    <div class="flex justify-between gap-4"><dt class="text-zinc-600 dark:text-zinc-400">{{ __('Round off') }}</dt><dd class="tabular-nums">{{ $this->printed['round_off'] }}</dd></div>
                @endif
                <div class="mt-1 flex justify-between gap-4 border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700"><dt>{{ __('Total') }}</dt><dd class="tabular-nums">{{ $this->printed['total'] }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-zinc-600 dark:text-zinc-400">{{ __('Paid') }}</dt><dd class="tabular-nums">{{ $this->printed['paid'] }}</dd></div>
                <div class="flex justify-between gap-4 font-semibold"><dt>{{ __('Balance') }}</dt><dd class="tabular-nums">{{ $this->printed['balance'] }}</dd></div>
            </dl>
        </div>
    </x-ui.card>

    @if ($this->payments !== [])
        <x-ui.card>
            <x-ui.heading>{{ __('Payments') }}</x-ui.heading>
            <x-ui.table class="mt-4">
                <x-slot:head>
                    <x-ui.th>{{ __('Date') }}</x-ui.th>
                    <x-ui.th>{{ __('Method') }}</x-ui.th>
                    <x-ui.th>{{ __('Reference') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('Amount') }}</x-ui.th>
                    <x-ui.th>{{ __('Staff') }}</x-ui.th>
                    <x-ui.th><span class="sr-only">{{ __('Actions') }}</span></x-ui.th>
                </x-slot:head>
                @foreach ($this->payments as $payment)
                    <tr wire:key="payment-{{ $payment['id'] }}" @class(['text-zinc-500 line-through dark:text-zinc-500' => $payment['removed']])>
                        <x-ui.td class="tabular-nums whitespace-nowrap">{{ $payment['date'] }}</x-ui.td>
                        <x-ui.td>{{ $payment['method'] }}</x-ui.td>
                        <x-ui.td class="break-words">{{ $payment['reference'] }}</x-ui.td>
                        <x-ui.td class="text-end tabular-nums">{{ $payment['amount'] }}</x-ui.td>
                        <x-ui.td>{{ $payment['staff'] }}</x-ui.td>
                        <x-ui.td class="whitespace-nowrap text-end">
                            <x-ui.button size="sm" variant="ghost" :href="route('payments.show', $payment['id'])" wire:navigate>{{ __('Receipt') }}</x-ui.button>
                            @if ($payment['removed'])
                                <span class="text-xs">{{ __('Removed: :reason', ['reason' => $payment['reason']]) }}</span>
                            @elseif ($this->can['remove'])
                                <x-ui.button size="sm" variant="ghost" wire:click="openRemovePayment({{ $payment['id'] }})">{{ __('Remove') }}</x-ui.button>
                            @endif
                        </x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.card>
    @endif

    @if ($this->refunds !== [])
        <x-ui.card>
            <x-ui.heading>{{ __('Refunds') }}</x-ui.heading>
            <x-ui.table class="mt-4">
                <x-slot:head>
                    <x-ui.th>{{ __('Date') }}</x-ui.th>
                    <x-ui.th>{{ __('Method') }}</x-ui.th>
                    <x-ui.th>{{ __('Reference') }}</x-ui.th>
                    <x-ui.th class="text-end">{{ __('Amount') }}</x-ui.th>
                    <x-ui.th>{{ __('Staff') }}</x-ui.th>
                </x-slot:head>
                @foreach ($this->refunds as $refund)
                    <tr wire:key="refund-{{ $refund['id'] }}">
                        <x-ui.td class="tabular-nums whitespace-nowrap">{{ $refund['date'] }}</x-ui.td>
                        <x-ui.td>{{ __('Refund, :method', ['method' => $refund['method']]) }}</x-ui.td>
                        <x-ui.td class="break-words">{{ $refund['reference'] }}</x-ui.td>
                        <x-ui.td class="text-end tabular-nums">-{{ $refund['amount'] }}</x-ui.td>
                        <x-ui.td>
                            {{ $refund['staff'] }}
                            @if ($refund['note'])
                                <span class="block text-xs">{{ $refund['note'] }}</span>
                            @endif
                        </x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.card>
    @endif

    @if ($this->can['reissue'])
        @include('partials.invoice-form')
    @endif

    @include('partials.invoice-dialogs', ['canRecord' => $this->can['record'], 'canRemove' => $this->can['remove'], 'canCancel' => $this->can['cancel']])
</section>
