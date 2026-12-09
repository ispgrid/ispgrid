<section class="grid grid-cols-1 gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <x-ui.link href="{{ route('customers.index') }}" wire:navigate class="text-sm">{{ __('Customers') }}</x-ui.link>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <x-ui.heading level="1" size="xl">{{ $this->heading['name'] }}</x-ui.heading>
                <x-ui.badge :color="$this->account->status_id->color()">{{ $this->account->status_id->label() }}</x-ui.badge>
                @if ($this->account->trashed())
                    <x-ui.badge>{{ __('Deleted') }}</x-ui.badge>
                @endif
            </div>
            @if ($this->heading['login'] !== null)
                <x-ui.text muted class="mt-1">{{ $this->heading['login'] }}</x-ui.text>
            @endif
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($this->account->trashed())
                @can('restore', $this->account)
                    <x-ui.button variant="secondary" icon="arrow-uturn-left" wire:click="restore">{{ __('Restore') }}</x-ui.button>
                @endcan
            @else
                @can('changeStatus', $this->account)
                    <x-ui.button variant="secondary" x-on:click="$dispatch('modal-open', { name: 'change-status' })">{{ __('Change status') }}</x-ui.button>
                @endcan
                @can('update', $this->account)
                    <x-ui.button variant="secondary" x-on:click="$dispatch('modal-open', { name: 'rename' })">{{ __('Change username') }}</x-ui.button>
                @endcan
                @if ($this->sessions !== [])
                    @can('disconnect-sessions')
                        <x-ui.button variant="secondary" icon="x-circle" wire:click="disconnect" wire:confirm="{{ __('Disconnect every session of :name?', ['name' => $this->account->username]) }}">{{ __('Disconnect') }}</x-ui.button>
                    @endcan
                @endif
                @can('delete', $this->account)
                    <x-ui.button
                        variant="ghost"
                        icon="trash"
                        class="text-red-600 dark:text-red-400"
                        wire:click="delete"
                        wire:confirm="{{ __('Delete :name? Their IP goes back to the inventory, their pool and devices are removed, and they can no longer log in. To close an account, set its status to Terminated instead.', ['name' => $this->account->username]) }}"
                    >{{ __('Delete') }}</x-ui.button>
                @endcan
            @endif
        </div>
    </div>

    @if ($this->account->trashed())
        <x-ui.alert variant="warning">{{ __('This customer is deleted and cannot log in. Restore brings them back as Inactive, with the default pool or IP of their type.') }}</x-ui.alert>
    @endif

    @if ($this->boundElsewhere)
        <x-ui.alert variant="warning">
            {{ __('The last login was refused: device :mac is bound to :username.', ['mac' => $this->boundElsewhere['mac'], 'username' => $this->boundElsewhere['username']]) }}
            <x-ui.link href="{{ route('customers.show', $this->boundElsewhere['id']) }}" wire:navigate>{{ __('Reset the devices of :username', ['username' => $this->boundElsewhere['username']]) }}</x-ui.link>
        </x-ui.alert>
    @endif

    @if ($this->disconnectFailure)
        <x-ui.alert variant="danger">
            {{ __('The last disconnect failed (:when): :reason. The customer may still be online with the old settings.', $this->disconnectFailure) }}
        </x-ui.alert>
    @endif

    <x-ui.nav-tabs :tabs="$this->tabs" :active="$this->activeTab">
        <x-slot:actions>
            @unless ($this->account->trashed())
                @can('update', $this->account)
                    <x-ui.button variant="secondary" size="sm" :href="route('customers.edit', $this->account->id)" wire:navigate>{{ __('Edit') }}</x-ui.button>
                @endcan
            @endunless
        </x-slot:actions>
    </x-ui.nav-tabs>

    @if ($this->activeTab === 'details')
        <livewire:pages::customers.plan-card :account-id="$this->account->id" :key="'plan-card-'.$this->account->id" />

        @if ($this->showsSelfcareCard)
            <livewire:pages::customers.selfcare-card :account-id="$this->account->id" :key="'selfcare-card-'.$this->account->id" />
        @endif

        @if ($this->showsPppoeCard)
            <livewire:pages::customers.pppoe-card :account-id="$this->account->id" :key="'pppoe-card-'.$this->account->id" />
        @endif

        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            <x-ui.card>
                <x-ui.heading>{{ __('Service') }}</x-ui.heading>
                <dl class="mt-4 grid grid-cols-1 gap-3 text-sm">
                    @foreach ($this->service as $label => $value)
                        <div class="grid grid-cols-[7rem_minmax(0,1fr)] sm:grid-cols-[9rem_minmax(0,1fr)] gap-3">
                            <dt class="text-zinc-600 dark:text-zinc-400">{{ $label }}</dt>
                            <dd class="break-words">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-ui.card>

            <x-ui.card>
                <x-ui.heading>{{ __('Profile') }}</x-ui.heading>
                <dl class="mt-4 grid grid-cols-1 gap-3 text-sm">
                    @foreach ($this->profile as $label => $value)
                        <div class="grid grid-cols-[7rem_minmax(0,1fr)] sm:grid-cols-[9rem_minmax(0,1fr)] gap-3">
                            <dt class="text-zinc-600 dark:text-zinc-400">{{ $label }}</dt>
                            <dd class="break-words whitespace-pre-line">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-ui.card>
        </div>

        @if ($this->technician)
            <x-ui.card>
                <x-ui.heading>{{ __('For the technician') }}</x-ui.heading>
                <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-4">
                    <div><dt class="text-zinc-600 dark:text-zinc-400">{{ __('IP address') }}</dt><dd class="font-mono">{{ $this->technician['ip'] }}</dd></div>
                    <div><dt class="text-zinc-600 dark:text-zinc-400">{{ __('Mask') }}</dt><dd class="font-mono">{{ $this->technician['mask'] }}</dd></div>
                    <div><dt class="text-zinc-600 dark:text-zinc-400">{{ __('Gateway') }}</dt><dd class="font-mono">{{ $this->technician['gateway'] }}</dd></div>
                    <div><dt class="text-zinc-600 dark:text-zinc-400">{{ __('DNS') }}</dt><dd class="font-mono">{{ $this->technician['dns'] }}</dd></div>
                </dl>
            </x-ui.card>
        @endif

        @foreach ($this->addonCards as $card)
            <livewire:dynamic-component :is="$card" :account-id="$this->account->id" :key="'addon-card-'.$card" />
        @endforeach
    @endif

    @if ($this->activeTab === 'connection')
        <x-ui.card>
            <x-ui.heading>{{ __('Online') }}</x-ui.heading>
            @if ($this->sessions === [])
                <x-ui.text muted class="mt-4">{{ __('Not online.') }}</x-ui.text>
            @else
                <x-ui.table class="mt-4">
                    <x-slot:head>
                        <x-ui.th>{{ __('NAS') }}</x-ui.th>
                        <x-ui.th>{{ __('IP address') }}</x-ui.th>
                        <x-ui.th>{{ __('Device (MAC)') }}</x-ui.th>
                        <x-ui.th>{{ __('Started') }}</x-ui.th>
                        <x-ui.th>{{ __('Duration') }}</x-ui.th>
                        <x-ui.th>{{ __('Download') }}</x-ui.th>
                        <x-ui.th>{{ __('Upload') }}</x-ui.th>
                        <x-ui.th><span class="sr-only">{{ __('Actions') }}</span></x-ui.th>
                    </x-slot:head>
                    @foreach ($this->sessions as $session)
                        <tr wire:key="session-{{ $session['id'] }}">
                            <x-ui.td>{{ $session['router'] }}</x-ui.td>
                            <x-ui.td class="font-mono">{{ $session['ip'] }}</x-ui.td>
                            <x-ui.td class="font-mono">{{ $session['mac'] }}</x-ui.td>
                            <x-ui.td class="tabular-nums whitespace-nowrap">{{ $session['started'] }}</x-ui.td>
                            <x-ui.td class="tabular-nums whitespace-nowrap">{{ $session['duration'] }}</x-ui.td>
                            <x-ui.td class="tabular-nums whitespace-nowrap">{{ $session['download'] }}</x-ui.td>
                            <x-ui.td class="tabular-nums whitespace-nowrap">{{ $session['upload'] }}</x-ui.td>
                            <x-ui.td class="text-end">
                                @can('disconnect-sessions')
                                    <x-ui.button variant="ghost" icon="x-circle" wire:click="disconnect({{ $session['id'] }})">{{ __('Disconnect') }}</x-ui.button>
                                @endcan
                            </x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>

        <x-ui.card>
            <x-ui.heading>{{ __('Usage') }}</x-ui.heading>
            <x-ui.text muted class="mt-1">{{ __('Booked to the day the router reported it, as FreeRADIUS counts it for the limits.') }}</x-ui.text>
            <x-ui.table class="mt-4">
                <x-slot:head>
                    <x-ui.th>{{ __('Period') }}</x-ui.th>
                    <x-ui.th>{{ __('Data') }}</x-ui.th>
                    <x-ui.th>{{ __('Time') }}</x-ui.th>
                </x-slot:head>
                @foreach ($this->usage as $period)
                    <tr wire:key="usage-{{ $loop->index }}">
                        <x-ui.td>{{ $period['period'] }}</x-ui.td>
                        <x-ui.td class="tabular-nums">{{ $period['data'] }}</x-ui.td>
                        <x-ui.td class="tabular-nums">{{ $period['time'] }}</x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>

            @if ($this->usageDays !== [])
                <x-ui.heading class="mt-6">{{ __('Per day, last 31 days') }}</x-ui.heading>
                <x-ui.table class="mt-2">
                    <x-slot:head>
                        <x-ui.th>{{ __('Date') }}</x-ui.th>
                        <x-ui.th class="text-end">{{ __('Download') }}</x-ui.th>
                        <x-ui.th class="text-end">{{ __('Upload') }}</x-ui.th>
                        <x-ui.th class="text-end">{{ __('Total') }}</x-ui.th>
                        <x-ui.th class="text-end">{{ __('Time') }}</x-ui.th>
                    </x-slot:head>
                    @foreach ($this->usageDays as $day)
                        <tr wire:key="usage-day-{{ $loop->index }}">
                            <x-ui.td class="whitespace-nowrap">{{ $day['day'] }}</x-ui.td>
                            <x-ui.td class="text-end tabular-nums">{{ $day['download'] }}</x-ui.td>
                            <x-ui.td class="text-end tabular-nums">{{ $day['upload'] }}</x-ui.td>
                            <x-ui.td class="text-end tabular-nums">{{ $day['total'] }}</x-ui.td>
                            <x-ui.td class="text-end tabular-nums">{{ $day['time'] }}</x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>

        @unless ($this->account->trashed())
            <x-ui.card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <x-ui.heading>{{ __('Bound devices') }}</x-ui.heading>
                        <x-ui.text muted class="mt-1">{{ __('FreeRADIUS binds the devices a customer logs in from. Reset them when the customer changes router or device.') }}</x-ui.text>
                    </div>
                    @can('resetDevices', $this->account)
                        <x-ui.button variant="secondary" icon="arrow-path" wire:click="resetDevices" wire:confirm="{{ __('Forget every device bound to this customer?') }}">{{ __('Reset devices') }}</x-ui.button>
                    @endcan
                </div>

                @if ($this->devices === [])
                    <x-ui.text muted class="mt-4">{{ __('No device is bound yet. The next one to log in is bound.') }}</x-ui.text>
                @else
                    <x-ui.table class="mt-4">
                        <x-slot:head>
                            <x-ui.th>{{ __('Device (MAC)') }}</x-ui.th>
                            <x-ui.th>{{ __('Bound') }}</x-ui.th>
                            <x-ui.th>{{ __('Last seen') }}</x-ui.th>
                        </x-slot:head>
                        @foreach ($this->devices as $device)
                            <tr wire:key="device-{{ $device['mac'] }}">
                                <x-ui.td class="font-mono">{{ $device['mac'] }}</x-ui.td>
                                <x-ui.td class="tabular-nums">{{ $device['learned'] }}</x-ui.td>
                                <x-ui.td class="tabular-nums">{{ $device['seen'] ?? __('Not yet') }}</x-ui.td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>

            @if ($this->failedLogins)
                <x-ui.card>
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <x-ui.heading>{{ __('Failed logins') }}</x-ui.heading>
                            <x-ui.text muted class="mt-1">{{ trans_choice(':count failed login counted, the last at :time. Too many lock the customer out for a while.|:count failed logins counted, the last at :time. Too many lock the customer out for a while.', $this->failedLogins['count'], ['time' => $this->failedLogins['last']]) }}</x-ui.text>
                        </div>
                        @can('resetDevices', $this->account)
                            <x-ui.button variant="secondary" icon="lock-closed" wire:click="unlock">{{ __('Unlock') }}</x-ui.button>
                        @endcan
                    </div>
                </x-ui.card>
            @endif
        @endunless

        <x-ui.card>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <x-ui.heading>{{ __('Login attempts') }}</x-ui.heading>
                @can('view-login-log')
                    <x-ui.link href="{{ route('login-log.index', ['username' => $this->account->username]) }}" wire:navigate class="text-sm">{{ __('Open the login log') }}</x-ui.link>
                @endcan
            </div>
            @if ($this->logins === [])
                <x-ui.text muted class="mt-4">{{ __('No login attempt yet.') }}</x-ui.text>
            @else
                <x-ui.table class="mt-4">
                    <x-slot:head>
                        <x-ui.th>{{ __('When') }}</x-ui.th>
                        <x-ui.th>{{ __('Result') }}</x-ui.th>
                        <x-ui.th>{{ __('Reason') }}</x-ui.th>
                        <x-ui.th>{{ __('NAS') }}</x-ui.th>
                        <x-ui.th>{{ __('Device (MAC)') }}</x-ui.th>
                        <x-ui.th>{{ __('IP') }}</x-ui.th>
                    </x-slot:head>
                    @foreach ($this->logins as $login)
                        <tr wire:key="login-{{ $login['id'] }}">
                            <x-ui.td class="tabular-nums whitespace-nowrap">{{ $login['when'] }}</x-ui.td>
                            <x-ui.td><x-ui.badge :color="$login['color']">{{ $login['result'] }}</x-ui.badge></x-ui.td>
                            <x-ui.td class="break-words">{{ $login['reason'] }}</x-ui.td>
                            <x-ui.td>{{ $login['router'] }}</x-ui.td>
                            <x-ui.td class="font-mono">{{ $login['mac'] }}</x-ui.td>
                            <x-ui.td class="font-mono">{{ $login['ip'] }}</x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    @endif

    @if ($this->activeTab === 'recharges')
        <x-ui.card>
            <x-ui.heading>{{ __('Recharges') }}</x-ui.heading>
            @if ($this->recharges === [])
                <x-ui.text muted class="mt-4">{{ __('No recharge yet.') }}</x-ui.text>
            @else
                <x-ui.table class="mt-4">
                    <x-slot:head>
                        <x-ui.th>{{ __('When') }}</x-ui.th>
                        <x-ui.th>{{ __('Plan') }}</x-ui.th>
                        <x-ui.th>{{ __('Expiry') }}</x-ui.th>
                        <x-ui.th class="text-end">{{ __('Amount') }}</x-ui.th>
                        <x-ui.th>{{ __('Invoice') }}</x-ui.th>
                        <x-ui.th>{{ __('Note') }}</x-ui.th>
                        <x-ui.th>{{ __('Staff') }}</x-ui.th>
                        <x-ui.th><span class="sr-only">{{ __('Actions') }}</span></x-ui.th>
                    </x-slot:head>
                    @foreach ($this->recharges as $recharge)
                        <tr wire:key="recharge-{{ $recharge['id'] }}" @class(['text-zinc-500 dark:text-zinc-400' => $recharge['cancelled']])>
                            <x-ui.td @class(['tabular-nums whitespace-nowrap', 'line-through' => $recharge['cancelled']])>{{ $recharge['when'] }}</x-ui.td>
                            <x-ui.td>
                                <span @class(['line-through' => $recharge['cancelled']])>{{ $recharge['plan'] }}</span>
                                @if ($recharge['kind'])
                                    <x-ui.badge class="ms-1">{{ $recharge['kind'] }}</x-ui.badge>
                                @endif
                                @if ($recharge['cancelled'])
                                    <x-ui.badge color="red" class="ms-1">{{ __('Cancelled') }}</x-ui.badge>
                                @endif
                            </x-ui.td>
                            <x-ui.td @class(['tabular-nums whitespace-nowrap', 'line-through' => $recharge['cancelled']])>{{ $recharge['expiry'] }}</x-ui.td>
                            <x-ui.td @class(['text-end tabular-nums', 'line-through' => $recharge['cancelled']])>{{ $recharge['amount'] }}</x-ui.td>
                            <x-ui.td class="whitespace-nowrap">
                                @if ($recharge['invoice'])
                                    @can('view-invoices')
                                        <x-ui.link href="{{ route('invoices.show', $recharge['invoice']['id']) }}" wire:navigate>{{ $recharge['invoice']['number'] }}</x-ui.link>
                                    @else
                                        {{ $recharge['invoice']['number'] }}
                                    @endcan
                                @endif
                            </x-ui.td>
                            <x-ui.td>{{ $recharge['note'] }}</x-ui.td>
                            <x-ui.td>{{ $recharge['staff'] }}</x-ui.td>
                            <x-ui.td class="text-end whitespace-nowrap">
                                @if ($recharge['can_correct'])
                                    <x-ui.button variant="ghost" size="sm" wire:click="openCorrectRecharge({{ $recharge['id'] }})">{{ __('Correct recharge') }}</x-ui.button>
                                @endif
                                @if ($recharge['can_cancel'])
                                    <x-ui.button variant="ghost" size="sm" class="text-red-600 dark:text-red-400" wire:click="openCancelRecharge({{ $recharge['id'] }})">{{ __('Cancel recharge') }}</x-ui.button>
                                @endif
                            </x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>

        @can('cancel-recharges')
            <x-ui.modal name="cancel-recharge">
                <form wire:submit="cancelRecharge" class="grid grid-cols-1 gap-5" novalidate>
                    <x-ui.heading size="lg">{{ __('Cancel recharge') }}</x-ui.heading>
                    <x-ui.text muted>{{ __('The expiry, plan and status go back to what they were before this recharge, and its invoice is cancelled. Data used stays counted.') }}</x-ui.text>
                    <x-ui.input wire:model="cancel_recharge_reason" :label="__('Reason')" maxlength="255" required />
                    <div class="flex justify-end gap-2">
                        <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'cancel-recharge' })">{{ __('Keep it') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger">{{ __('Cancel recharge') }}</x-ui.button>
                    </div>
                </form>
            </x-ui.modal>
        @endcan

        @can('correct-recharges')
            <x-ui.modal name="correct-recharge" width="md">
                <form wire:submit="correctRecharge" class="grid grid-cols-1 gap-5" novalidate>
                    <x-ui.heading size="lg">{{ __('Correct recharge') }}</x-ui.heading>
                    <x-ui.text muted>{{ __('Gives the right plan from the same start as this recharge, so the days already used are not free. Its invoice is cancelled and reissued, and payments move to the new one. Data used stays counted. No message is sent.') }}</x-ui.text>
                    <x-ui.select wire:model.live="correct_plan_id" id="field-correct-plan" :label="__('Plan')" :options="$this->rechargePlans" :placeholder="__('Choose a plan')" />
                    <div class="grid grid-cols-[minmax(0,1fr)_8rem] items-start gap-2">
                        <x-ui.input wire:model.live.blur="discount_value" id="field-correct-discount_value" inputmode="decimal" :label="__('Discount')" />
                        <x-ui.select wire:model.live="discount_type" id="field-correct-discount_type" :label="__('Type')" :options="['percent' => __('Percent'), 'amount' => __('Amount')]" />
                    </div>
                    @if ($this->correctOutcome !== null)
                        <dl class="grid grid-cols-1 gap-1 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700">
                            <div class="flex justify-between gap-4"><dt>{{ __('Starts') }}</dt><dd class="tabular-nums">{{ $this->correctOutcome['start'] }}</dd></div>
                            <div class="flex justify-between gap-4"><dt>{{ __('New expiry') }}</dt><dd class="tabular-nums">{{ $this->correctOutcome['expiry'] }}</dd></div>
                            <div class="flex justify-between gap-4"><dt>{{ __('New amount') }}</dt><dd class="tabular-nums">{{ $this->correctOutcome['amount'] }}</dd></div>
                            @if ($this->correctOutcome['invoiced'])
                                <div class="flex justify-between gap-4"><dt>{{ __('Already paid') }}</dt><dd class="tabular-nums">{{ $this->correctOutcome['paid'] }}</dd></div>
                            @endif
                            @if ($this->correctOutcome['owed'] !== null)
                                <div class="flex justify-between gap-4 font-semibold"><dt>{{ __('Still owed') }}</dt><dd class="tabular-nums">{{ $this->correctOutcome['owed'] }}</dd></div>
                            @endif
                            @if ($this->correctOutcome['refund'] !== null)
                                <div class="flex justify-between gap-4 font-semibold text-red-600 dark:text-red-400"><dt>{{ __('Refund') }}</dt><dd class="tabular-nums">{{ $this->correctOutcome['refund'] }}</dd></div>
                            @endif
                        </dl>
                        @if ($this->correctOutcome['past'])
                            <x-ui.alert variant="warning">{{ __('The new expiry has already passed: the customer is expired after this.') }}</x-ui.alert>
                        @endif
                        @if ($this->correctOutcome['refund'] !== null)
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <x-ui.select wire:model="correct_refund_method" id="field-correct-refund_method" :label="__('Refund method')" :options="$this->paymentMethods" />
                                <x-ui.input wire:model="correct_refund_reference" id="field-correct-refund_reference" :label="__('Reference')" maxlength="100" />
                            </div>
                            <x-ui.checkbox wire:model="correct_refund_returned" id="field-correct-refund_returned" :label="__('I have returned :amount to the customer', ['amount' => $this->correctOutcome['refund']])" />
                        @endif
                    @endif
                    <x-ui.input wire:model="correct_reason" id="field-correct-reason" :label="__('Reason')" maxlength="255" required />
                    <div class="flex justify-end gap-2">
                        <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'correct-recharge' })">{{ __('Cancel') }}</x-ui.button>
                        <x-ui.button type="submit">{{ __('Correct recharge') }}</x-ui.button>
                    </div>
                </form>
            </x-ui.modal>
        @endcan
    @endif

    @if ($this->activeTab === 'sessions')
        <livewire:pages::customers.sessions-tab :account-id="$this->account->id" :key="'sessions-tab-'.$this->account->id" />
    @endif

    @if ($this->activeTab === 'billing')
        <div class="grid grid-cols-1 gap-6">
            @if ($this->showsServices)
                <livewire:pages::customers.services-card :account-id="$this->account->id" :key="'services-card-'.$this->account->id" />
            @endif
            @if ($this->showsInvoices)
                <livewire:pages::customers.billing-tab :account-id="$this->account->id" :key="'billing-tab-'.$this->account->id" />
            @endif
        </div>
    @endif

    @if ($this->activeTab === 'messages')
        @can('view-notification-log')
            <x-ui.card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <x-ui.heading>{{ __('Messages') }}</x-ui.heading>
                    <x-ui.link href="{{ route('notification-log.index', ['customer' => $this->account->username]) }}" wire:navigate class="text-sm">{{ __('All messages') }}</x-ui.link>
                </div>
                @if ($this->messages === [])
                    <x-ui.text muted class="mt-4">{{ __('No messages yet.') }}</x-ui.text>
                @else
                    <ul class="mt-4 grid grid-cols-1 gap-3 text-sm">
                        @foreach ($this->messages as $message)
                            <li class="flex flex-wrap items-start gap-2" wire:key="message-{{ $loop->index }}">
                                <span class="tabular-nums text-zinc-600 dark:text-zinc-400">{{ $message['when'] }}</span>
                                <x-ui.badge :color="$message['color']">{{ $message['status'] }}</x-ui.badge>
                                <span class="font-medium">{{ $message['rule'] }}</span>
                                <span class="basis-full break-words">{{ $message['text'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        @endcan
    @endif

    @if ($this->activeTab === 'activity')
        <x-ui.card>
            <x-ui.heading>{{ __('Activity') }}</x-ui.heading>

            <div class="mt-4 flex flex-wrap items-end gap-3">
                <div class="w-44">
                    <x-ui.select wire:model.live="activityPeriod" :label="__('Period')" :options="$this->activityPeriods" />
                </div>
                @if ($activityPeriod === 'range')
                    <div class="w-40">
                        <x-ui.input wire:model.live="activityFrom" type="date" :label="__('From')" />
                    </div>
                    <div class="w-40">
                        <x-ui.input wire:model.live="activityTo" type="date" :label="__('To')" />
                    </div>
                @endif
                <div class="w-52">
                    <x-ui.select wire:model.live="activityAction" :label="__('Action')" :options="$this->activityActions" :placeholder="__('All actions')" />
                </div>
            </div>

            @if ($this->timeline === [])
                <x-ui.text muted class="mt-4">{{ __('No activity yet.') }}</x-ui.text>
            @endif

            @foreach ($this->timeline as $day => $entries)
                <div wire:key="activity-day-{{ $day }}" class="mt-6">
                    <p class="text-sm font-semibold text-zinc-600 dark:text-zinc-400">{{ $day }}</p>
                    <ol class="relative mt-2 grid grid-cols-1 gap-2 ps-9 before:absolute before:top-0 before:bottom-0 before:start-3 before:w-0.5 before:bg-zinc-200 dark:before:bg-zinc-700">
                        @foreach ($entries as $entry)
                            <li wire:key="activity-{{ $entry['id'] }}" class="relative flex justify-between gap-3 rounded-lg border border-zinc-200 px-3.5 py-2.5 text-sm dark:border-zinc-700">
                                <span @class([
                                    'absolute top-2.5 -start-8 flex size-5.5 items-center justify-center rounded-full text-white',
                                    'bg-green-700' => $entry['tone'] === 'green',
                                    'bg-blue-600' => $entry['tone'] === 'blue',
                                    'bg-red-600' => $entry['tone'] === 'red',
                                    'bg-amber-600' => $entry['tone'] === 'amber',
                                    'bg-zinc-500' => $entry['tone'] === 'grey',
                                ])>
                                    <x-ui.icon :name="$entry['icon']" class="size-3.5" />
                                </span>
                                <div class="min-w-0">
                                    <p class="break-words">
                                        {{ $entry['sentence'] }}
                                        <span class="text-zinc-600 dark:text-zinc-400">{{ __('By :name.', ['name' => $entry['by']]) }}</span>
                                    </p>
                                    @if ($entry['note'])
                                        <p class="mt-1 text-zinc-600 dark:text-zinc-400">{{ $entry['note'] }}</p>
                                    @endif
                                    @if ($entry['changes'] !== [])
                                        <dl class="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-xs">
                                            @foreach ($entry['changes'] as $change)
                                                <div class="flex flex-wrap gap-1">
                                                    <dt class="text-zinc-600 dark:text-zinc-400">{{ $change['field'] }}:</dt>
                                                    <dd>
                                                        @if ($change['old'] !== null)
                                                            <span class="line-through decoration-zinc-400">{{ $change['old'] }}</span>
                                                            <span aria-hidden="true">&rarr;</span>
                                                        @endif
                                                        <span>{{ $change['new'] ?? __('(empty)') }}</span>
                                                    </dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    @endif
                                </div>
                                <span class="whitespace-nowrap text-zinc-600 tabular-nums dark:text-zinc-400">{{ $entry['time'] }}</span>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endforeach

            @if ($this->hasMoreActivity)
                <div class="mt-4">
                    <x-ui.button variant="secondary" size="sm" wire:click="showMoreActivity">{{ __('Show more') }}</x-ui.button>
                </div>
            @endif
        </x-ui.card>
    @endif

    @if ($this->addonTab)
        <livewire:dynamic-component :is="$this->addonTab" :account-id="$this->account->id" :key="'addon-tab-'.$this->activeTab" />
    @endif

    @can('update', $this->account)
        <x-ui.modal name="rename" width="sm">
            <form wire:submit="rename" class="grid grid-cols-1 gap-5">
                <x-ui.heading size="lg">{{ __('Change username') }}</x-ui.heading>
                <x-ui.text>{{ __('Now: :username', ['username' => $this->account->username]) }}</x-ui.text>
                <x-ui.input wire:model="new_username" english :label="__('New username')" maxlength="64" required autocomplete="off" />
                <x-ui.alert variant="warning">{{ __('An online customer is disconnected, and their router must log in with the new username: change it in their router too. Sessions and the login log keep the old username.') }}</x-ui.alert>
                <div class="flex justify-end gap-2">
                    <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'rename' })">{{ __('Cancel') }}</x-ui.button>
                    <x-ui.button type="submit">{{ __('Change username') }}</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endcan

    @can('changeStatus', $this->account)
        <x-ui.modal name="change-status" width="sm">
            <form wire:submit="changeStatus" class="grid grid-cols-1 gap-5">
                <x-ui.heading size="lg">{{ __('Change status') }}</x-ui.heading>
                <x-ui.select wire:model="status" :label="__('Status')" :options="$this->statuses" :description="__('Inactive and Suspended customers get the disabled pool (Hotspot logins are refused). Terminated customers are refused everywhere. Active customers without a plan still get the disabled pool: recharge them to give them one.')" />
                <x-ui.textarea wire:model="remark" :label="__('Remark')" :description="__('Why the status changes. It is kept in the activity log.')" rows="2" maxlength="500" required />
                <div class="flex justify-end gap-2">
                    <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'change-status' })">{{ __('Cancel') }}</x-ui.button>
                    <x-ui.button type="submit">{{ __('Change status') }}</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endcan

    @can('recharge', $this->account)
        <x-ui.modal name="recharge" :width="$this->rechargeCharge['mode'] === 'invoice' ? 'wide' : 'md'">
            <x-slot:header>
                <x-ui.heading size="lg">{{ __('Recharge') }}</x-ui.heading>
            </x-slot:header>

            <form id="recharge-form" wire:submit="recharge" class="grid grid-cols-1 gap-5" novalidate>
                @if ($this->rechargeKeepsStatus)
                    <x-ui.alert variant="warning">{{ __('A recharge keeps the status :status. Change the status separately.', ['status' => $this->rechargeKeepsStatus]) }}</x-ui.alert>
                @endif

                <div @class(['grid grid-cols-1 gap-x-7 gap-y-5', 'md:grid-cols-2' => $this->rechargeCharge['mode'] === 'invoice'])>
                    <div class="grid grid-cols-1 content-start gap-5">
                        <x-ui.select wire:model.live="recharge_plan_id" :label="__('Plan')" :options="$this->rechargePlans" :placeholder="__('Choose a plan')" />
                        @if ($this->rechargePending !== null)
                            <x-ui.text>{{ __('Starts at first login: :validity', ['validity' => $this->rechargePending]) }}</x-ui.text>
                        @else
                            <x-ui.input wire:model="recharge_expiry" type="datetime-local" :label="__('Expiry')" :description="__('From the plan validity and the expiry mode in App settings. You can change it.')" />
                        @endif
                        @include('partials.billing-breakdown', ['part' => 'left', 'charge' => $this->rechargeCharge, 'amountField' => 'recharge_amount', 'idPrefix' => 'recharge', 'amountDescription' => __('The plan price less the customer discount. Change it for a part payment.')])
                        <x-ui.input wire:model="recharge_note" :label="__('Note')" maxlength="255" />
                    </div>
                    @if ($this->rechargeCharge['mode'] === 'invoice')
                        <div class="grid grid-cols-1 content-start gap-5">
                            @include('partials.billing-breakdown', ['part' => 'right', 'charge' => $this->rechargeCharge, 'amountField' => 'recharge_amount', 'idPrefix' => 'recharge', 'amountDescription' => null])
                        </div>
                    @endif
                </div>
            </form>

            <x-slot:footer>
                <div class="flex justify-end gap-2">
                    <x-ui.button variant="secondary" x-on:click="$dispatch('modal-close', { name: 'recharge' })">{{ __('Cancel') }}</x-ui.button>
                    <x-ui.button type="submit" form="recharge-form">{{ __('Recharge') }}</x-ui.button>
                </div>
            </x-slot:footer>
        </x-ui.modal>
    @endcan
</section>
