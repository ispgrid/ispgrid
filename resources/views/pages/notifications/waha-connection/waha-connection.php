<?php

use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\NotificationProvider;
use App\Models\WahaStatus;
use App\Notifications\NotificationRegistry;
use App\Notifications\PhoneNumber;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\SessionState;
use App\Notifications\Waha\WahaClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('WhatsApp connection')] class extends Component
{
    use AuthorizesEveryRequest, ShowsToasts;

    /** The QR to scan, as a data: URL, while the session waits for one. */
    #[Locked]
    public ?string $qr = null;

    /** The number to link with a pairing code in place of the QR. */
    public string $pairingPhone = '';

    #[Locked]
    public ?string $pairingCode = null;

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->refresh();
    }

    /**
     * Who may use this page: checked when it opens and on every later request (AuthorizesEveryRequest).
     */
    protected function authorizeAccess(): void
    {
        $this->authorize('manage-notification-providers');
    }

    /**
     * Reads the session from WAHA (and the QR when it waits for one). Polled while a QR shows.
     */
    public function refresh(): void
    {
        $client = $this->client();
        $now = CarbonImmutable::now();
        $this->qr = null;

        if ($client === null) {
            return;
        }

        $session = SessionState::read($client, $now);

        if (($session['status'] ?? null) === 'SCAN_QR_CODE') {
            try {
                $qr = $client->qr();
                $data = $qr->json('data');
                $this->qr = $qr->successful() && is_string($data) ? 'data:'.($qr->json('mimetype') ?: 'image/png').';base64,'.$data : null;
            } catch (ConnectionException) {
                $this->qr = null;
            }
        }

        unset($this->state);
    }

    /**
     * @return array{configured: bool, label: string, status: ?string, phone: ?string, name: ?string, connected: bool, canStart: bool, failed: bool, needsLink: bool}
     */
    #[Computed]
    public function state(): array
    {
        $state = WahaStatus::current();

        return [
            'configured' => $this->client() !== null,
            'label' => $state->label(),
            'status' => $state->status,
            'phone' => $state->isConnected() ? $state->phone : null,
            'name' => $state->isConnected() ? $state->push_name : null,
            'connected' => $state->isConnected(),
            'canStart' => $state->reachable && in_array($state->status, ['STOPPED', 'FAILED'], true),
            'failed' => $state->reachable && $state->status === 'FAILED',
            'needsLink' => $state->reachable && $state->status === 'SCAN_QR_CODE',
        ];
    }

    public function requestCode(): void
    {
        $this->authorize('manage-notification-providers');
        $this->validate(['pairingPhone' => ['required', 'string', 'max:20']], attributes: ['pairingPhone' => __('number')]);
        $phone = PhoneNumber::fromSettings($this->pairingPhone);

        if ($phone === null) {
            $this->addError('pairingPhone', __('Enter a mobile number.'));

            return;
        }

        try {
            $response = $this->client()?->requestCode($phone);
            $code = $response?->json('code');
        } catch (ConnectionException) {
            $code = null;
        }

        $this->pairingCode = is_string($code) && $code !== '' ? $code : null;

        if ($this->pairingCode === null) {
            $this->toast(__('WAHA did not give a pairing code. Scan the QR instead.'), 'danger');
        }
    }

    /**
     * Starts a stopped session, or restarts a failed one (WAHA still counts a failed session as running, so a
     * start does nothing). Only on the operator's click: the panel never starts one by itself.
     */
    public function start(): void
    {
        $this->authorize('manage-notification-providers');

        if (! $this->state['canStart']) {
            return;
        }

        // A fresh WAHA has no session yet: it is made (with the panel's webhook) and started.
        $failed = $this->state['failed'];

        $this->call(function (WahaWhatsApp $provider) use ($failed): ?string {
            $response = $failed ? $provider->client()->restart() : $provider->client()->start();

            if ($response->notFound()) {
                return SessionState::register($provider) ? null : __('WAHA did not create the session.');
            }

            return self::refused($response);
        }, __('Starting the session.'));
    }

    /**
     * Logs WhatsApp out of WAHA: the number is unlinked and has to be linked again (to change numbers).
     */
    public function logout(): void
    {
        $this->authorize('manage-notification-providers');
        $this->call(fn (WahaWhatsApp $provider): ?string => self::refused($provider->client()->logout()), __('Logged out. Link a number to send again.'));
        $this->dispatch('modal-close', name: 'waha-logout');
    }

    /**
     * @param  Closure(WahaWhatsApp): ?string  $action  what WAHA refused, or null when it did it
     */
    private function call(Closure $action, string $done): void
    {
        $provider = $this->provider();

        try {
            if ($provider !== null) {
                $refused = $action($provider);
                $refused === null ? $this->toast($done) : $this->toast($refused, 'danger');
            }
        } catch (ConnectionException) {
            $this->toast(__('Cannot reach the WAHA server.'), 'danger');
        }

        $this->refresh();
    }

    private static function refused(Response $response): ?string
    {
        return $response->successful() ? null : __('WAHA did not do it: HTTP :status.', ['status' => $response->status()]);
    }

    private function client(): ?WahaClient
    {
        return $this->provider()?->client();
    }

    private function provider(): ?WahaWhatsApp
    {
        $settings = NotificationProvider::settingsFor(WahaWhatsApp::key());

        if (($settings['base_url'] ?? '') === '' || ($settings['api_key'] ?? '') === '') {
            return null;
        }

        $provider = app(NotificationRegistry::class)->makeProvider(WahaWhatsApp::key(), $settings);

        return $provider instanceof WahaWhatsApp ? $provider : null;
    }
};
