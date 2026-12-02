<?php

use App\Jobs\SendOperatorAlert;
use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\AppSetting;
use App\Models\NotificationProvider;
use App\Notifications\OperatorAlerts;
use App\Notifications\Redactor;
use App\Support\NasWatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Operator alerts')] class extends Component
{
    use AuthorizesEveryRequest, ShowsToasts;

    public bool $enabled = false;

    public string $bot_token = '';

    public string $chat_id = '';

    /** @var array<string, bool> */
    public array $alerts = [];

    #[Locked]
    public bool $tokenSaved = false;

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->load();
    }

    /**
     * Who may use this page: checked when it opens and on every later request (AuthorizesEveryRequest).
     */
    protected function authorizeAccess(): void
    {
        $this->authorize('manage-notification-providers');
    }

    /**
     * Every alert with its label.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function alertChoices(): array
    {
        return OperatorAlerts::alerts();
    }

    #[Computed]
    public function tokenHelp(): string
    {
        return $this->tokenSaved ? __('Saved. Leave empty to keep it.') : __('From @BotFather in Telegram: /newbot, then copy the token.');
    }

    #[Computed]
    public function downMinutes(): int
    {
        return NasWatch::DOWN_MINUTES;
    }

    /**
     * The last alert Telegram did not take, until one is sent again.
     *
     * @return ?array{at: string, reason: string}
     */
    #[Computed]
    public function lastFailure(): ?array
    {
        $failure = Cache::get(SendOperatorAlert::LAST_FAILURE);

        if (! is_array($failure)) {
            return null;
        }

        return [
            'at' => CarbonImmutable::parse((string) $failure['at'])->format(AppSetting::valueOf('date_format', 'd/m/Y').' H:i'),
            'reason' => (string) $failure['reason'],
        ];
    }

    /**
     * Saves the bot and the switches. An empty token box keeps the saved token.
     */
    public function save(): void
    {
        $this->authorize('manage-notification-providers');

        $this->validate([
            'enabled' => ['boolean'],
            'bot_token' => [$this->tokenSaved || ! $this->enabled ? 'nullable' : 'required', 'string', 'max:100', 'regex:/^\d+:[A-Za-z0-9_-]+$/'],
            'chat_id' => [$this->enabled ? 'required' : 'nullable', 'string', 'max:64', 'regex:/^(-?\d+|@[A-Za-z0-9_]{5,})$/'],
            'alerts.*' => ['boolean'],
        ], [
            'bot_token.regex' => __('Paste the token BotFather gave you, e.g. 123456789:AAE...'),
            'chat_id.regex' => __('A number such as -1001234567890, or a channel name such as @my_noc.'),
        ], ['bot_token' => __('Bot token'), 'chat_id' => __('Chat ID')]);

        $config = NotificationProvider::query()->firstOrNew(['provider' => OperatorAlerts::PROVIDER]);
        $stored = $config->settings ?? [];
        $token = trim($this->bot_token);
        $settings = [
            'bot_token' => $token === '' ? (string) ($stored['bot_token'] ?? '') : $token,
            'chat_id' => trim($this->chat_id),
        ];

        foreach (array_keys(OperatorAlerts::alerts()) as $alert) {
            $settings[$alert] = ($this->alerts[$alert] ?? false) ? '1' : '0';
        }

        // Compared with what the form showed: an alert never saved showed as on.
        $changed = collect(['bot_token' => __('Bot token'), 'chat_id' => __('Chat ID'), ...OperatorAlerts::alerts()])
            ->filter(fn (string $label, string $key): bool => ($stored[$key] ?? (isset(OperatorAlerts::alerts()[$key]) ? '1' : '')) !== $settings[$key])
            ->values()->all();
        $enabledChanged = $config->enabled !== $this->enabled;
        $config->fill(['enabled' => $this->enabled, 'settings' => $settings])->save();

        if ($changed !== [] || $enabledChanged) {
            activity()->performedOn($config)->event('operator-alerts')
                ->withChanges(['attributes' => ['enabled' => $this->enabled ? __('On') : __('Off'), 'changed' => implode(', ', $changed)]])
                ->log('operator-alerts');
        }

        $this->load();
        $this->toast(__('Operator alerts saved.'));
    }

    /**
     * Sends a test message at once with the saved bot, so the operator sees it arrive.
     */
    public function sendTest(): void
    {
        $this->authorize('manage-notification-providers');
        $telegram = OperatorAlerts::telegram();

        if ($telegram === null) {
            $this->toast(__('Save the bot token and chat ID first.'), 'danger');

            return;
        }

        $result = $telegram->send(__('Test message from :app. Operator alerts will arrive in this chat.', ['app' => config('app.name')]));

        if ($result->sent) {
            Cache::forget(SendOperatorAlert::LAST_FAILURE);
            unset($this->lastFailure);
            $this->toast(__('Test message sent. Check the Telegram chat.'));

            return;
        }

        $this->toast(Redactor::scrub($result->reason, [(string) (NotificationProvider::settingsFor(OperatorAlerts::PROVIDER)['bot_token'] ?? '')]), 'danger');
    }

    /**
     * Puts the saved settings in the form, the token as an empty box. New installs have every alert on.
     */
    private function load(): void
    {
        $config = NotificationProvider::query()->where('provider', OperatorAlerts::PROVIDER)->first();
        $stored = $config?->settings ?? [];
        $this->enabled = (bool) $config?->enabled;
        $this->bot_token = '';
        $this->chat_id = (string) ($stored['chat_id'] ?? '');
        $this->tokenSaved = ($stored['bot_token'] ?? '') !== '';

        foreach (array_keys(OperatorAlerts::alerts()) as $alert) {
            $this->alerts[$alert] = ($stored[$alert] ?? '1') === '1';
        }
    }
};
