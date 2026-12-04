<?php

namespace App\Http\Controllers;

use App\Models\NotificationProvider;
use App\Models\WahaStatus;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\SessionState;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * WAHA's session.status events, signed with the key the panel gave it (HMAC SHA-512 of the body in
 * X-Webhook-Hmac). Anything unsigned is refused. A signed event more than ten minutes old, or one already taken,
 * is ignored, so a copied request cannot be sent again to change the state.
 */
class WahaWebhookController extends Controller
{
    private const MAX_AGE_SECONDS = 600;

    public function __invoke(Request $request): Response
    {
        $secret = (string) WahaStatus::current()->webhook_secret;
        $signature = (string) $request->header('X-Webhook-Hmac');

        abort_if($secret === '' || $signature === '' || ! hash_equals(hash_hmac('sha512', $request->getContent(), $secret), $signature), 403);

        $sentAt = $request->input('timestamp');
        $id = $request->input('id');

        if (is_numeric($sentAt) && abs(CarbonImmutable::now()->getTimestampMs() - (int) $sentAt) > self::MAX_AGE_SECONDS * 1000) {
            return response()->noContent();
        }

        if (is_string($id) && $id !== '' && ! Cache::add('waha-webhook:'.$id, true, self::MAX_AGE_SECONDS * 2)) {
            return response()->noContent();
        }

        $session = trim((string) (NotificationProvider::settingsFor(WahaWhatsApp::key())['session'] ?? '')) ?: 'default';

        if ($request->input('event') === 'session.status' && $request->input('session') === $session && is_array($request->input('payload'))) {
            SessionState::apply([...$request->input('payload'), 'me' => $request->input('me')], CarbonImmutable::now());
        }

        return response()->noContent();
    }
}
