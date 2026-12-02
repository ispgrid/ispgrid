<section class="grid grid-cols-1 gap-6">
    <div>
        <x-ui.heading level="1" size="xl">{{ __('Operator alerts') }}</x-ui.heading>
        <x-ui.text muted class="mt-1">{{ __('Messages to you and your team, not to customers, sent to a Telegram chat through your own bot.') }}</x-ui.text>
    </div>

    @if ($this->lastFailure)
        <x-ui.alert variant="danger">
            {{ __('The last alert could not be sent (:time): :reason', ['time' => $this->lastFailure['at'], 'reason' => $this->lastFailure['reason']]) }}
        </x-ui.alert>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <x-ui.card>
            <form wire:submit="save" class="grid grid-cols-1 gap-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <x-ui.heading>{{ __('Telegram') }}</x-ui.heading>
                </div>

                <x-ui.switch wire:model="enabled" id="alerts-enabled" :label="__('Send operator alerts')" />

                <x-ui.input
                    wire:model="bot_token"
                    type="password"
                    :label="__('Bot token')"
                    :description="$this->tokenHelp"
                    autocomplete="off"
                />
                <x-ui.input
                    wire:model="chat_id"
                    :label="__('Chat ID')"
                    :description="__('Add the bot to your team group and send it a message, then open api.telegram.org/bot<token>/getUpdates and copy chat.id (group IDs start with -).')"
                    autocomplete="off"
                />

                <div class="grid grid-cols-1 gap-3">
                    <x-ui.text class="font-medium">{{ __('Send an alert when') }}</x-ui.text>
                    @foreach ($this->alertChoices as $alert => $label)
                        <x-ui.checkbox wire:model="alerts.{{ $alert }}" wire:key="alert-{{ $alert }}" :label="$label" />
                    @endforeach
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-ui.button type="submit">{{ __('Save') }}</x-ui.button>
                    <x-ui.button variant="secondary" wire:click="sendTest">{{ __('Send a test message') }}</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <x-ui.card>
            <x-ui.heading>{{ __('When a NAS counts as down') }}</x-ui.heading>
            <x-ui.text muted class="mt-2">{{ __('Each NAS sends accounting every 5 minutes. A NAS that had customers online and sent nothing for :minutes minutes is down; you get one alert, and another when it is heard again. A NAS whose customers all logged off is quiet, not down.', ['minutes' => $this->downMinutes]) }}</x-ui.text>
        </x-ui.card>
    </div>
</section>
