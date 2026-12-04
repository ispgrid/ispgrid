<?php

use App\Enums\NotificationChannel;
use App\Notifications\Attachment;
use App\Notifications\OutgoingMessage;
use App\Notifications\Providers\WahaWhatsApp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function waha(): WahaWhatsApp
{
    return new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000/', 'api_key' => 'waha_secret_key', 'session' => 'default']);
}

function wahaMessage(string $text = 'Dear Asha, we received 590.00.', array $attachments = []): OutgoingMessage
{
    return new OutgoingMessage('+919876543210', [], [], $text, '7', $attachments, $text);
}

function wahaOnWhatsApp(string $chatId = '919876543210@c.us'): array
{
    return ['waha.example.test:3000/api/contacts/check-exists*' => Http::response(['numberExists' => true, 'chatId' => $chatId])];
}

beforeEach(fn () => Sleep::fake());

it('checks the number, shows typing, then sends the text', function () {
    Http::fake([...wahaOnWhatsApp(), 'waha.example.test:3000/api/sendText' => Http::response(['id' => 'true_919876543210@c.us_ABC'], 201), '*' => Http::response([], 201)]);

    $result = waha()->send(wahaMessage());

    expect($result->sent)->toBeTrue()
        ->and($result->providerMessageId)->toBe('true_919876543210@c.us_ABC')
        ->and(WahaWhatsApp::channel())->toBe(NotificationChannel::WhatsApp)
        ->and(WahaWhatsApp::key())->toBe('waha');

    $paths = Http::recorded()->map(fn (array $pair): string => parse_url($pair[0]->url(), PHP_URL_PATH))->all();
    expect($paths)->toBe(['/api/contacts/check-exists', '/api/startTyping', '/api/stopTyping', '/api/sendText']);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'check-exists')
        && $request['phone'] === '919876543210' && $request['session'] === 'default' && $request->hasHeader('X-Api-Key', 'waha_secret_key'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sendText')
        && $request->data() === ['session' => 'default', 'chatId' => '919876543210@c.us', 'text' => 'Dear Asha, we received 590.00.']);
    Sleep::assertSleptTimes(1);
});

it('sends to the chat WhatsApp gives for the number', function () {
    Http::fake([...wahaOnWhatsApp('5511987654321@c.us'), '*' => Http::response(['id' => 'x'], 201)]);

    waha()->send(new OutgoingMessage('+55011987654321', [], [], 'Hi', '1', [], 'Hi'));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sendText') && $request['chatId'] === '5511987654321@c.us');
});

it('fails a number that is not on WhatsApp once, without retrying', function () {
    Http::fake(['waha.example.test:3000/api/contacts/check-exists*' => Http::response(['numberExists' => false])]);

    $result = waha()->send(wahaMessage());

    expect($result->sent)->toBeFalse()
        ->and($result->reason)->toBe('Not on WhatsApp')
        ->and($result->retryable)->toBeFalse()
        ->and($result->held)->toBeFalse();
    Http::assertSentCount(1);
});

it('sends each PDF with the text as the caption of the first only', function () {
    Http::fake([...wahaOnWhatsApp(), 'waha.example.test:3000/api/sendFile' => Http::sequence()->push(['id' => 'f-1'], 201)->push(['id' => 'f-2'], 201), '*' => Http::response([], 201)]);
    $files = [new Attachment('Receipt-RCPT-4.pdf', 'application/pdf', '%PDF-one'), new Attachment('Receipt-RCPT-5.pdf', 'application/pdf', '%PDF-two')];

    $result = waha()->send(wahaMessage('Thank you', $files));

    expect($result->providerMessageId)->toBe('f-2');
    $sends = Http::recorded()->map(fn (array $pair): Request => $pair[0])->filter(fn (Request $request): bool => str_ends_with($request->url(), '/api/sendFile'))->values();
    expect($sends)->toHaveCount(2)
        ->and($sends[0]['file'])->toBe(['mimetype' => 'application/pdf', 'filename' => 'Receipt-RCPT-4.pdf', 'data' => base64_encode('%PDF-one')])
        ->and($sends[0]['caption'])->toBe('Thank you')
        ->and($sends[1]['file']['data'])->toBe(base64_encode('%PDF-two'))
        ->and(isset($sends[1]['caption']))->toBeFalse();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sendText'));
});

it('holds the message when WAHA cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    $result = waha()->send(wahaMessage());

    expect($result->held)->toBeTrue()
        ->and($result->heldKind)->toBe('unreachable')
        ->and($result->retryAfterSeconds)->toBe(60)
        ->and($result->reason)->toBe('Cannot reach the WAHA server.');
});

it('does not send again when WAHA stops answering during the send itself', function () {
    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/api/sendText')) {
            throw new ConnectionException('cURL error 28: Operation timed out after 45001 milliseconds with 0 bytes received');
        }

        return str_contains($request->url(), 'check-exists')
            ? Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us'])
            : Http::response([], 201);
    });

    $result = waha()->send(wahaMessage());

    expect($result->sent)->toBeFalse()
        ->and($result->held)->toBeFalse()
        ->and($result->retryable)->toBeFalse()
        ->and($result->reason)->toBe('WAHA did not answer while sending, so the message may have gone out. Check the chat before you retry it.');
});

it('holds the message when WAHA refuses the connection for the send', function () {
    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/api/sendText')) {
            throw new ConnectionException('cURL error 7: Failed to connect to waha.example.test port 3000: Connection refused');
        }

        return str_contains($request->url(), 'check-exists')
            ? Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us'])
            : Http::response([], 201);
    });

    $result = waha()->send(wahaMessage());

    expect($result->held)->toBeTrue()
        ->and($result->heldKind)->toBe(WahaWhatsApp::HELD_UNREACHABLE);
});

it('holds the message on a WAHA server error', function () {
    Http::fake(['*' => Http::response('Bad gateway', 502)]);

    expect(waha()->send(wahaMessage())->heldKind)->toBe('unreachable');
});

it('holds the message when the session is not working', function () {
    Http::fake([...wahaOnWhatsApp(), '*' => Http::response(['message' => 'Session status is not as expected'], 422)]);

    $result = waha()->send(wahaMessage());

    expect($result->held)->toBeTrue()
        ->and($result->heldKind)->toBe('disconnected')
        ->and($result->reason)->toBe('WhatsApp is disconnected.');
});

it('holds a timelock or capping for 15 minutes', function (int $status, string $kind) {
    Http::fake([...wahaOnWhatsApp(), 'waha.example.test:3000/api/sendText' => Http::response(['message' => 'limited'], $status), '*' => Http::response([], 201)]);

    $result = waha()->send(wahaMessage());

    expect($result->held)->toBeTrue()
        ->and($result->heldKind)->toBe($kind)
        ->and($result->retryAfterSeconds)->toBe(900);
})->with([[463, 'timelock'], [475, 'capping']]);

it('fails for good when WAHA refuses the API key, without the key in the reason', function () {
    Http::fake(['*' => Http::response(['message' => 'Unauthorized'], 401)]);

    $result = waha()->send(wahaMessage());

    expect($result->sent)->toBeFalse()
        ->and($result->held)->toBeFalse()
        ->and($result->retryable)->toBeFalse()
        ->and($result->reason)->toBe('API key refused')
        ->and($result->reason)->not->toContain('waha_secret_key');
});

it('retries a rate limit after the wait WAHA asks for', function () {
    Http::fake([...wahaOnWhatsApp(), '*' => Http::response('Too Many Requests', 429, ['Retry-After' => '120'])]);

    $result = waha()->send(wahaMessage());

    expect($result->retryable)->toBeTrue()
        ->and($result->held)->toBeFalse()
        ->and($result->retryAfterSeconds)->toBe(120);
});

it('does not take a web page at the WAHA address for an answer', function () {
    Http::fake(['*' => Http::response('<html>hello</html>', 200, ['Content-Type' => 'text/html'])]);

    expect(waha()->send(wahaMessage())->reason)->toBe('The WAHA address did not answer like WAHA. Check the address.')
        ->and(waha()->testConnection()->sent)->toBeFalse();
});

it('says the session state on Test connection', function () {
    Http::fake(['waha.example.test:3000/api/sessions/default' => Http::sequence()
        ->push(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '919876543210@c.us']])
        ->push(['name' => 'default', 'status' => 'SCAN_QR_CODE'])]);

    expect(waha()->testConnection()->sent)->toBeTrue()
        ->and(waha()->testConnection()->reason)->toBe('Connected to WAHA; the session is SCAN_QR_CODE.');
});

it('uses the default session when none is set', function () {
    Http::fake(['waha.example.test:3000/api/sessions/default' => Http::response(['name' => 'default', 'status' => 'WORKING'])]);

    expect((new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'k']))->testConnection()->sent)->toBeTrue();
});
