<?php

namespace App\Notifications;

use App\Jobs\SendOperatorAlert;
use App\Models\NotificationProvider;

/**
 * Messages to the operator (not to customers) through their Telegram bot. The token and chat are saved encrypted in
 * the notification_providers row "telegram", with one switch per alert; Notifications, Operator alerts edits them.
 */
final class OperatorAlerts
{
    public const PROVIDER = 'telegram';

    public const NAS_DOWN = 'nas_down';

    public const NAS_UP = 'nas_up';

    public const WHATSAPP_DOWN = 'whatsapp_down';

    public const WHATSAPP_UP = 'whatsapp_up';

    public const WHATSAPP_LIMITED = 'whatsapp_limited';

    public const WAHA_DISK = 'waha_disk';

    /**
     * Every alert with its label, in the order the settings page lists them.
     *
     * @return array<string, string>
     */
    public static function alerts(): array
    {
        return [
            self::NAS_DOWN => __('A NAS goes down'),
            self::NAS_UP => __('A NAS is back up'),
            self::WHATSAPP_DOWN => __('WhatsApp is disconnected'),
            self::WHATSAPP_UP => __('WhatsApp is connected again'),
            self::WHATSAPP_LIMITED => __('WhatsApp limited new chats'),
            self::WAHA_DISK => __('WAHA disk is over 80% full'),
        ];
    }

    /**
     * Queues the alert when Telegram is on and this alert is switched on.
     */
    public static function send(string $alert, string $text): void
    {
        $config = NotificationProvider::query()->where('provider', self::PROVIDER)->first();

        if ($config === null || ! $config->enabled || ($config->settings[$alert] ?? '1') !== '1') {
            return;
        }

        SendOperatorAlert::dispatch($text);
    }

    /**
     * The saved Telegram sender, or null when the token or chat is missing.
     */
    public static function telegram(): ?Telegram
    {
        $settings = NotificationProvider::settingsFor(self::PROVIDER);
        $token = $settings['bot_token'] ?? '';
        $chat = $settings['chat_id'] ?? '';

        return $token === '' || $chat === '' ? null : new Telegram($token, $chat);
    }
}
