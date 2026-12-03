<?php

namespace Tests\Feature\Notifications;

use App\Enums\NotificationChannel;
use App\Notifications\Contracts\Provider;
use App\Notifications\Contracts\SendsFiles;
use App\Notifications\Contracts\SendsRuleText;
use App\Notifications\OutgoingMessage;
use App\Notifications\SendResult;

/**
 * A provider for core tests that sends the rule's own text and files, like WAHA, without any HTTP.
 */
final class FakeTextProvider implements Provider, SendsFiles, SendsRuleText
{
    /** @var list<OutgoingMessage> */
    public static array $sent = [];

    /**
     * @param  array<string, string>  $settings
     */
    public function __construct(public array $settings) {}

    public static function key(): string
    {
        return 'faketext';
    }

    public static function label(): string
    {
        return 'Fake text (WhatsApp)';
    }

    public static function channel(): NotificationChannel
    {
        return NotificationChannel::WhatsApp;
    }

    public static function settingFields(): array
    {
        return [];
    }

    public static function templateFields(): array
    {
        return [];
    }

    public static function supportsConnectionTest(): bool
    {
        return false;
    }

    public function send(OutgoingMessage $message): SendResult
    {
        self::$sent[] = $message;

        return SendResult::sent('faketext-'.count(self::$sent));
    }

    public function testConnection(): SendResult
    {
        return SendResult::sent('');
    }
}
