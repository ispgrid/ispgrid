<?php

namespace App\Console\Commands;

use App\Models\NotificationProvider;
use App\Notifications\NotificationRegistry;
use App\Notifications\OperatorAlerts;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\LocalInstall;
use App\Notifications\Waha\SessionState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

#[Signature('waha:check')]
#[Description('Read the WhatsApp session from WAHA, for the red bar and the alerts')]
class CheckWaha extends Command
{
    public function handle(NotificationRegistry $registry): int
    {
        $config = NotificationProvider::query()->where('provider', WahaWhatsApp::key())->first();
        $provider = $config?->enabled ? $registry->makeProvider(WahaWhatsApp::key(), $config->settings ?? []) : null;

        if (! $provider instanceof WahaWhatsApp) {
            return self::SUCCESS;
        }

        $now = CarbonImmutable::now();

        try {
            $response = $provider->client()->session();
        } catch (ConnectionException) {
            $response = null;
        }

        match (true) {
            $response !== null && $response->successful() && is_array($response->json()) => SessionState::apply($response->json(), $now),
            $response !== null && $response->notFound() => SessionState::apply(['status' => 'STOPPED'], $now),
            default => SessionState::unreachable($now),
        };

        $this->checkDisk((string) ($config->settings['base_url'] ?? ''));

        return self::SUCCESS;
    }

    /**
     * A WAHA installed here keeps its data on a fixed volume: say once a day when it is nearly full.
     */
    private function checkDisk(string $baseUrl): void
    {
        $disk = LocalInstall::isLocal($baseUrl) ? LocalInstall::disk() : null;

        if ($disk !== null && LocalInstall::isNearlyFull($disk) && Cache::add('waha.disk-alerted', true, now()->addDay())) {
            OperatorAlerts::send(OperatorAlerts::WAHA_DISK, __('WAHA disk is over 80% full (:used of :total).', [
                'used' => round($disk['used'] / 1_073_741_824, 1).' GB',
                'total' => round($disk['total'] / 1_073_741_824, 1).' GB',
            ]));
        }
    }
}
