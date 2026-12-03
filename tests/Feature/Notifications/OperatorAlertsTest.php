<?php

use App\Enums\Permission;
use App\Jobs\SendOperatorAlert;
use App\Models\NotificationProvider;
use App\Models\User;
use App\Notifications\OperatorAlerts;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

const BOT_TOKEN = '123456789:AAEsecretTokenPart';

function saveTelegram(array $settings = [], bool $enabled = true): void
{
    NotificationProvider::query()->updateOrCreate(['provider' => OperatorAlerts::PROVIDER], ['enabled' => $enabled,
        'settings' => [...['bot_token' => BOT_TOKEN, 'chat_id' => '-1001234567890', 'nas_down' => '1', 'nas_up' => '1'], ...$settings]]);
}

function runAlert(string $text = 'NAS tower1 is down.'): SendOperatorAlert
{
    $job = (new SendOperatorAlert($text))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

it('sends the alert to the saved chat through the bot', function () {
    saveTelegram();
    Cache::forever(SendOperatorAlert::LAST_FAILURE, ['at' => now()->toIso8601String(), 'reason' => 'old']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    runAlert()->assertNotReleased();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot'.BOT_TOKEN.'/sendMessage'
        && $request['chat_id'] === '-1001234567890' && $request['text'] === 'NAS tower1 is down.');
    expect(Cache::get(SendOperatorAlert::LAST_FAILURE))->toBeNull();
});

it('tries again after the wait Telegram asks for', function () {
    saveTelegram();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 30]], 429)]);

    runAlert()->assertReleased(30);
});

it('keeps a refused alert for the settings page without the token', function () {
    saveTelegram();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found for bot'.BOT_TOKEN], 400)]);

    runAlert()->assertNotReleased();

    expect(Cache::get(SendOperatorAlert::LAST_FAILURE)['reason'])->toBe('Bad Request: chat not found for bot••••');
});

it('drops a queued alert once operator alerts are switched off', function () {
    saveTelegram(enabled: false);
    Http::fake();

    runAlert();

    Http::assertNothingSent();
});

it('saves the bot with the token encrypted and keeps the token when the box is left empty', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::notifications.alerts')
        ->assertSet('alerts', ['nas_down' => true, 'nas_up' => true, 'whatsapp_down' => true, 'whatsapp_up' => true, 'whatsapp_limited' => true, 'waha_disk' => true])
        ->set('enabled', true)
        ->set('bot_token', BOT_TOKEN)
        ->set('chat_id', '-1001234567890')
        ->set('alerts.nas_up', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('bot_token', '');

    Livewire::test('pages::notifications.alerts')
        ->assertSee('Saved. Leave empty to keep it.')
        ->set('chat_id', '@my_noc')
        ->call('save')
        ->assertHasNoErrors();

    $row = NotificationProvider::query()->where('provider', OperatorAlerts::PROVIDER)->sole();

    expect($row->settings)->toBe(['bot_token' => BOT_TOKEN, 'chat_id' => '@my_noc', 'nas_down' => '1', 'nas_up' => '0', 'whatsapp_down' => '1', 'whatsapp_up' => '1', 'whatsapp_limited' => '1', 'waha_disk' => '1'])
        ->and($row->getRawOriginal('settings'))->not->toContain(BOT_TOKEN)
        ->and(Activity::query()->where('event', 'operator-alerts')->latest('id')->first()->attribute_changes['attributes']['changed'])->toBe('Chat ID')
        ->and(json_encode(Activity::query()->pluck('attribute_changes')))->not->toContain(BOT_TOKEN);
});

it('asks for a token and chat before alerts are switched on, in the shapes Telegram uses', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::notifications.alerts')->set('enabled', true)->call('save')->assertHasErrors(['bot_token', 'chat_id']);
    Livewire::test('pages::notifications.alerts')->set('bot_token', 'not-a-token')->set('chat_id', 'my group')->call('save')->assertHasErrors(['bot_token', 'chat_id']);
});

it('keeps the operator bot out of the providers a customer rule can pick', function () {
    saveTelegram();

    expect(NotificationProvider::enabledKeys())->toBe([]);
});

it('sends a test message with the saved bot', function () {
    $this->actingAs(User::factory()->create());
    saveTelegram();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);

    Livewire::test('pages::notifications.alerts')->call('sendTest')->assertDispatched('toast', message: 'Test message sent. Check the Telegram chat.', variant: 'success');

    Http::assertSentCount(1);
});

it('shows only staff who manage notification providers the page', function () {
    $this->actingAs(staffHolding(Permission::ManageNotificationRules))->get(route('notifications.alerts'))->assertForbidden();
});
