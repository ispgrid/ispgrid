<?php

namespace App\Notifications\Providers;

use App\Enums\NotificationChannel;
use App\Notifications\Contracts\Provider;
use App\Notifications\Contracts\SendsFiles;
use App\Notifications\Contracts\SendsRuleText;
use App\Notifications\OutgoingMessage;
use App\Notifications\SendResult;
use App\Notifications\SettingField;
use App\Notifications\Waha\WahaClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/**
 * WhatsApp from an ordinary number through WAHA (https://waha.devlike.pro). Unofficial: WhatsApp may ban the number,
 * so it sends like a careful person (check the number, show typing, then send) and never restarts or logs out the
 * session itself. A WAHA that is down or a WhatsApp limit holds the message (it waits without using a try); the
 * pacing between messages is SendWahaMessage's job.
 */
final class WahaWhatsApp implements Provider, SendsFiles, SendsRuleText
{
    public const HELD_UNREACHABLE = 'unreachable';

    public const HELD_DISCONNECTED = 'disconnected';

    public const HELD_TIMELOCK = 'timelock';

    public const HELD_CAPPING = 'capping';

    /**
     * @param  array<string, string>  $settings
     */
    public function __construct(private array $settings) {}

    public static function key(): string
    {
        return 'waha';
    }

    public static function label(): string
    {
        return 'WAHA (WhatsApp)';
    }

    public static function channel(): NotificationChannel
    {
        return NotificationChannel::WhatsApp;
    }

    public static function settingFields(): array
    {
        return [
            new SettingField('base_url', __('WAHA address'), 'url', help: __('Where your WAHA runs, e.g. http://203.0.113.5:3000')),
            new SettingField('api_key', __('API key'), 'secret', help: __('The WAHA_API_KEY your WAHA was started with.'), maxLength: 200),
            new SettingField('session', __('Session name'), required: false, help: __('Leave empty for "default".'), maxLength: 50, rules: ['regex:/^[A-Za-z0-9_-]+$/']),
        ];
    }

    public static function templateFields(): array
    {
        return [];
    }

    public static function supportsConnectionTest(): bool
    {
        return true;
    }

    public function client(): WahaClient
    {
        $session = trim($this->settings['session'] ?? '');

        return new WahaClient($this->settings['base_url'] ?? '', $this->settings['api_key'] ?? '', $session === '' ? 'default' : $session);
    }

    public function send(OutgoingMessage $message): SendResult
    {
        $client = $this->client();
        $text = (string) ($message->text ?? $message->preview);

        try {
            $exists = $client->checkExists($message->to);

            if (! $exists->successful()) {
                return $this->failure($exists);
            }

            if (! is_bool($exists->json('numberExists'))) {
                return self::notWaha();
            }

            if (! $exists->json('numberExists')) {
                return SendResult::failed(__('Not on WhatsApp'));
            }

            $chatId = (string) ($exists->json('chatId') ?: ltrim($message->to, '+').'@c.us');

            $client->startTyping($chatId);
            Sleep::for(min(8, max(2, intdiv(mb_strlen($text), 40))))->seconds();
            $client->stopTyping($chatId);
        } catch (ConnectionException) {
            return self::unreachable();
        }

        try {
            if ($message->attachments === []) {
                $response = $client->sendText($chatId, $text);

                return $response->successful() ? $this->sent($response) : $this->failure($response);
            }

            $result = SendResult::failed(__('Nothing to send.'));

            foreach ($message->attachments as $index => $file) {
                $response = $client->sendFile($chatId, $file, $index === 0 ? $text : null);

                if (! $response->successful()) {
                    return $this->failure($response);
                }

                $result = $this->sent($response);
            }

            return $result;
        } catch (ConnectionException $exception) {
            // Refused or no such host: WAHA never got the message. Anything else (a timeout) may come after WAHA sent
            // it, and sending again would reach the customer twice.
            return preg_match('/^cURL error (6|7):/', $exception->getMessage()) === 1
                ? self::unreachable()
                : SendResult::failed(__('WAHA did not answer while sending, so the message may have gone out. Check the chat before you retry it.'));
        }
    }

    public function testConnection(): SendResult
    {
        try {
            $response = $this->client()->session();
        } catch (ConnectionException) {
            return self::unreachable();
        }

        if (! $response->successful()) {
            return $this->failure($response);
        }

        $status = $response->json('status');

        if (! is_string($status)) {
            return self::notWaha();
        }

        return $status === 'WORKING'
            ? SendResult::sent('')
            : SendResult::failed(__('Connected to WAHA; the session is :status.', ['status' => $status]));
    }

    private function sent(Response $response): SendResult
    {
        $id = $response->json('id._serialized') ?? $response->json('id') ?? $response->json('key.id');

        return is_string($id) && $id !== '' ? SendResult::sent($id) : (is_array($response->json()) ? SendResult::sent('') : self::notWaha());
    }

    private static function unreachable(): SendResult
    {
        return SendResult::held(__('Cannot reach the WAHA server.'), 60, self::HELD_UNREACHABLE);
    }

    /**
     * A 2xx answer without WAHA's JSON: the address points at something else, such as a web page.
     */
    private static function notWaha(): SendResult
    {
        return SendResult::failed(__('The WAHA address did not answer like WAHA. Check the address.'));
    }

    private function failure(Response $response): SendResult
    {
        $status = $response->status();
        $code = $response->json('code') ?? $response->json('error.code') ?? $response->json('statusCode');

        if ($status === 463 || $code === 463) {
            return SendResult::held(__('WhatsApp limited new chats (timelock).'), 900, self::HELD_TIMELOCK);
        }

        if ($status === 475 || $code === 475) {
            return SendResult::held(__('WhatsApp limited new chats (capping).'), 900, self::HELD_CAPPING);
        }

        if ($response->serverError()) {
            return self::unreachable();
        }

        if ($status === 422 || $status === 409) {
            return SendResult::held(__('WhatsApp is disconnected.'), 60, self::HELD_DISCONNECTED);
        }

        if ($status === 401 || $status === 403) {
            return SendResult::failed(__('API key refused'));
        }

        if ($status === 429) {
            $retryAfter = $response->header('Retry-After');

            return SendResult::failed('http_429: '.$response->reason(), true, $retryAfter !== '' ? (int) $retryAfter : null);
        }

        $message = $response->json('message');

        return SendResult::failed('http_'.$status.': '.(is_string($message) ? $message : $response->reason()));
    }
}
