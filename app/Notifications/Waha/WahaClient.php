<?php

namespace App\Notifications\Waha;

use App\Notifications\Attachment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The few WAHA (https://waha.devlike.pro) calls the panel makes, for one session. Every call throws
 * ConnectionException when WAHA cannot be reached; callers decide what that means. The sends wait longer for an
 * answer than the rest: a timeout there leaves the panel not knowing whether the message went out.
 */
final readonly class WahaClient
{
    public function __construct(private string $baseUrl, private string $apiKey, private string $session) {}

    public function session(): Response
    {
        return $this->http()->get('api/sessions/'.rawurlencode($this->session));
    }

    /**
     * Whether a number is on WhatsApp, and the chat id WhatsApp uses for it: {numberExists, chatId}.
     */
    public function checkExists(string $e164): Response
    {
        return $this->http()->get('api/contacts/check-exists', ['phone' => ltrim($e164, '+'), 'session' => $this->session]);
    }

    public function startTyping(string $chatId): Response
    {
        return $this->http()->post('api/startTyping', ['session' => $this->session, 'chatId' => $chatId]);
    }

    public function stopTyping(string $chatId): Response
    {
        return $this->http()->post('api/stopTyping', ['session' => $this->session, 'chatId' => $chatId]);
    }

    public function sendText(string $chatId, string $text): Response
    {
        return $this->http()->timeout(45)->post('api/sendText', ['session' => $this->session, 'chatId' => $chatId, 'text' => $text]);
    }

    public function sendFile(string $chatId, Attachment $file, ?string $caption): Response
    {
        $body = [
            'session' => $this->session,
            'chatId' => $chatId,
            'file' => ['mimetype' => $file->mimetype, 'filename' => $file->filename, 'data' => $file->base64()],
        ];

        if ($caption !== null && $caption !== '') {
            $body['caption'] = $caption;
        }

        return $this->http()->timeout(90)->post('api/sendFile', $body);
    }

    /**
     * The QR to link a phone, as JSON: {mimetype, data} with data base64.
     */
    public function qr(): Response
    {
        return $this->http()->get('api/'.rawurlencode($this->session).'/auth/qr', ['format' => 'image']);
    }

    /**
     * A pairing code to type into WhatsApp in place of scanning the QR.
     */
    public function requestCode(string $e164): Response
    {
        return $this->http()->post('api/'.rawurlencode($this->session).'/auth/request-code', ['phoneNumber' => ltrim($e164, '+')]);
    }

    public function start(): Response
    {
        return $this->http()->post('api/sessions/'.rawurlencode($this->session).'/start');
    }

    /**
     * Stops and starts the session: the way out of FAILED, such as after the QR code ran out unscanned.
     */
    public function restart(): Response
    {
        return $this->http()->post('api/sessions/'.rawurlencode($this->session).'/restart');
    }

    public function logout(): Response
    {
        return $this->http()->post('api/sessions/'.rawurlencode($this->session).'/logout');
    }

    /**
     * Makes the session and starts it, with its config: a fresh WAHA has none until one is made.
     *
     * @param  array<string, mixed>  $config
     */
    public function create(array $config): Response
    {
        return $this->http()->post('api/sessions', ['name' => $this->session, 'start' => true, 'config' => $config]);
    }

    /**
     * Replaces the session's whole config. WAHA restarts a running session to apply it.
     *
     * @param  array<string, mixed>  $config
     */
    public function updateConfig(array $config): Response
    {
        return $this->http()->put('api/sessions/'.rawurlencode($this->session), ['config' => $config]);
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/').'/')
            ->withHeaders(['X-Api-Key' => $this->apiKey])
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }
}
