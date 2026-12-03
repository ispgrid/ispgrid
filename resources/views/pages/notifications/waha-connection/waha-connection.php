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

        try {
            $session = $client->session();

            if (! $session->successful() || ! is_array($session->json())) {
                SessionState::unreachable($now);

                return;
            }

            SessionState::apply($session->json(), $now);

            if (($session->json('status')) === 'SCAN_QR_CODE') {
                $qr = $client->qr();
                $data = $qr->json('data');
                $this->qr = $qr->successful() && is_string($data) ? 'data:'.($qr->json('mimetype') ?: 'image/png').';base64,'.$data : null;
            }
        } catch (ConnectionException) {
            SessionState::unreachable($now);
        }

        unset($this->state);
    }

    /**
     * @return array{configured: bool, label: string, status: ?string, phone: ?string, name: ?string, connected: bool, canStart: bool, needsLink: bool}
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
     * Starts a stopped or failed session. Only on the operator's click: the panel never starts one by itself.
     */
    public function start(): void
    {
        $this->authorize('manage-notification-providers');

        if (! $this->state['canStart']) {
            return;
        }

        $this->call(fn (WahaClient $client) => $client->start(), __('Starting the session.'));
    }

    /**
     * Logs WhatsApp out of WAHA: the number is unlinked and has to be linked again (to change numbers).
     */
    public function logout(): void
    {
        $this->authorize('manage-notification-providers');
        $this->call(fn (WahaClient $client) => $client->logout(), __('Logged out. Link a number to send again.'));
        $this->dispatch('modal-close', name: 'waha-logout');
    }

    /**
     * @param  Closure(WahaClient): mixed  $action
     */
    private function call(Closure $action, string $done): void
    {
        $client = $this->client();

        try {
            if ($client !== null) {
                $action($client);
                $this->toast($done);
            }
        } catch (ConnectionException) {
            $this->toast(__('Cannot reach the WAHA server.'), 'danger');
        }

        $this->refresh();
    }

    private function client(): ?WahaClient
    {
        $settings = NotificationProvider::settingsFor(WahaWhatsApp::key());

        if (($settings['base_url'] ?? '') === '' || ($settings['api_key'] ?? '') === '') {
            return null;
        }

        $provider = app(NotificationRegistry::class)->makeProvider(WahaWhatsApp::key(), $settings);

        return $provider instanceof WahaWhatsApp ? $provider->client() : null;
    }
};
