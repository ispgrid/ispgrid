<?php

use App\Models\Account;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\Plan;
use App\Models\User;
use App\Models\WahaStatus;
use Database\Seeders\AppSettingSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(AppSettingSeeder::class);
    Sleep::fake();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function wahaSettingsForm()
{
    return Livewire::test('pages::notifications.providers')
        ->set('settings.waha.base_url', 'http://waha.example.test:3000')
        ->set('settings.waha.api_key', 'waha_key_1234')
        ->set('enabled.waha', true);
}

describe('providers page', function () {
    it('will not switch WAHA on without the risk tick', function () {
        Http::fake();

        wahaSettingsForm()->call('save', 'waha')->assertHasErrors('wahaRiskAccepted');

        expect(NotificationProvider::enabledKeys())->toBe([]);
    });

    it('logs who accepted the ban risk and registers the webhook', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['name' => 'default'])]);

        wahaSettingsForm()->set('wahaRiskAccepted', true)->call('save', 'waha')->assertHasNoErrors()
            ->assertDispatched('toast', message: 'Provider saved.', variant: 'success');

        $settings = NotificationProvider::settingsFor('waha');
        expect(NotificationProvider::enabledKeys())->toBe(['waha'])
            ->and($settings['risk_accepted_by'])->toBe((string) $this->user->id)
            ->and($settings['risk_accepted_at'])->not->toBe('')
            ->and(Activity::query()->where('event', 'waha-risk-accepted')->sole()->causer_id)->toBe($this->user->id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/sessions/default'));
    });

    it('still saves when WAHA does not take the webhook', function () {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        wahaSettingsForm()->set('wahaRiskAccepted', true)->call('save', 'waha')->assertHasNoErrors()
            ->assertDispatched('toast', message: 'Saved, but WAHA did not take the webhook. Disconnects show within a minute instead.', variant: 'danger');

        expect(NotificationProvider::enabledKeys())->toBe(['waha']);
    });

    it('switches WAHA off when the tick is taken away', function () {
        Http::fake();
        NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://waha.example.test:3000', 'api_key' => 'k', 'risk_accepted_at' => '2026-12-03T10:00:00+00:00', 'risk_accepted_by' => '1']]);

        Livewire::test('pages::notifications.providers')->assertSet('wahaRiskAccepted', true)
            ->set('wahaRiskAccepted', false)->call('save', 'waha')->assertHasNoErrors();

        expect(NotificationProvider::enabledKeys())->toBe([])
            ->and(NotificationProvider::settingsFor('waha'))->not->toHaveKey('risk_accepted_at');
        Http::assertNothingSent();
    });

    it('links the install page in a new tab and shows the session state', function () {
        WahaStatus::query()->create(['status' => 'WORKING', 'phone' => '+919876543210']);

        Livewire::test('pages::notifications.providers')
            ->assertSeeHtml('href="'.url('notifications/whatsapp/install').'" target="_blank"')
            ->assertSee('Install WAHA on your own server')
            ->assertSee('I understand WhatsApp may ban this number, and that WAHA is not meant for more than 300 active customers. I use it at my own risk.')
            ->assertSee('+919876543210');
    });
});

describe('rule form', function () {
    beforeEach(function () {
        NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://waha.example.test:3000', 'api_key' => 'k']]);
    });

    function wahaRuleForm(string $trigger = 'recharge_done')
    {
        return Livewire::test('pages::notifications.rule-form')
            ->set('name', 'Recharge on WhatsApp')
            ->set('provider', 'waha')
            ->set('trigger', $trigger)
            ->set('values', ['customer_name']);
    }

    it('previews every wording', function () {
        Account::factory()->create(['fullname' => 'Asha Rao', 'expiry' => '2026-08-22 23:33:00']);

        wahaRuleForm()->set('approved_text', 'Dear {1}, done.')->set('otherTexts', ['Hi {1}, all set.', ''])
            ->assertSee('Dear Asha Rao, done.')
            ->assertSee('Hi Asha Rao, all set.');
    });

    it('needs the message text for WAHA, and keeps the other wordings and attach switch', function () {
        wahaRuleForm()->call('save')->assertHasErrors('approved_text');

        wahaRuleForm()->set('approved_text', 'Dear {1}, done.')->set('otherTexts', ['Hi {1}, done.', ''])->set('attachDocument', false)
            ->call('save')->assertHasNoErrors();

        $rule = NotificationRule::query()->sole();
        expect($rule->other_texts)->toBe(['Hi {1}, done.'])
            ->and($rule->attach_document)->toBeFalse()
            ->and($rule->template)->toBe([]);
    });

    it('needs the password in every wording, and no value the rule does not have', function () {
        $form = fn () => wahaRuleForm('pppoe_password')->set('values', ['customer_name', 'pppoe_password']);

        $form()->set('approved_text', 'Dear {1}, your password is {2}.')->set('otherTexts', ['Hi {1}, it changed.', ''])
            ->call('save')->assertHasErrors('otherTexts.0')->assertHasNoErrors('approved_text');
        $form()->set('approved_text', 'Dear {1}, it changed.')->call('save')->assertHasErrors('approved_text');
        $form()->set('approved_text', 'Dear {1}, password {2}, see {3}.')->call('save')->assertHasErrors('approved_text');
        $form()->set('approved_text', 'Dear {1}, password {2}.')->set('otherTexts', ['Hi {1}: {2}', ''])->call('save')->assertHasNoErrors();
    });

    it('limits each other wording to 1000 characters', function () {
        wahaRuleForm()->set('approved_text', 'Dear {1}')->set('otherTexts', [str_repeat('x', 1001), ''])->call('save')->assertHasErrors('otherTexts.0');
    });

    it('offers the attach box only for triggers with a document', function () {
        wahaRuleForm('recharge_done')->assertSee('Attach the invoice PDF')->assertSee('Message text');
        wahaRuleForm('payment_recorded')->assertSee('Attach the receipt PDF');
        wahaRuleForm('before_expiry')->assertDontSee('Attach the invoice PDF')->assertDontSee('Attach the receipt PDF');
    });

    it('sends a sample invoice with a Send test, never a real one', function () {
        turnInvoicingOn();
        Account::factory()->create(['plan_id' => Plan::factory()->create(), 'expiry' => now()->addDays(3)]);
        $rule = NotificationRule::factory()->enabled()->create(['provider' => 'waha', 'trigger' => 'recharge_done', 'trigger_settings' => [], 'template' => [],
            'values' => ['customer_name'], 'approved_text' => 'Dear {1}, done.', 'attach_document' => true]);
        Http::fake([
            '*/api/contacts/check-exists*' => Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us']),
            '*/api/sendFile' => Http::response(['id' => 'f-1'], 201),
            '*' => Http::response([], 201),
        ]);

        Livewire::test('pages::notifications.rule-form', ['rule' => $rule->id])->set('testNumber', '9876543210')->call('sendTest')
            ->assertDispatched('toast', message: 'Test message sent.', variant: 'success');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sendFile')
            && $request['file']['filename'] === 'Invoice-INV-SAMPLE.pdf' && $request['caption'] !== '');
    });
});
