<?php

namespace App\Notifications;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Sends plain text to a Telegram chat through the operator's bot (https://core.telegram.org/bots/api#sendmessage).
 * The bot token is part of the address, so every error is returned with the token taken out.
 */
final readonly class Telegram
{
    public function __construct(private string $token, private string $chatId) {}

    public function send(string $text): SendResult
    {
        try {
            $response = Http::timeout(15)->asJson()
                ->post('https://api.telegram.org/bot'.$this->token.'/sendMessage', [
                    'chat_id' => $this->chatId,
                    'text' => $text,
                    'disable_web_page_preview' => true,
                ]);
        } catch (ConnectionException $exception) {
            return SendResult::failed($this->scrub(__('Telegram could not be reached: :error', ['error' => $exception->getMessage()])), retryable: true);
        }

        if ($response->successful() && $response->json('ok') === true) {
            return SendResult::sent((string) $response->json('result.message_id'));
        }

        $reason = (string) ($response->json('description') ?? __('Telegram answered with HTTP :status.', ['status' => $response->status()]));
        $retryAfter = $response->json('parameters.retry_after');

        return SendResult::failed(
            $this->scrub($reason),
            retryable: $response->status() === 429 || $response->serverError(),
            retryAfterSeconds: is_int($retryAfter) ? $retryAfter : null,
        );
    }

    private function scrub(string $text): string
    {
        return Redactor::scrub($text, [$this->token]);
    }
}
