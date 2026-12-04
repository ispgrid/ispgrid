<?php

use App\Actions\Billing\IssueInvoice;
use App\Billing\Pdf\InvoicePdf;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\NotificationStatus;
use App\Jobs\SendNotification;
use App\Jobs\SendWahaMessage;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Recharge;
use App\Models\WahaStatus;
use App\Notifications\MessageDocuments;
use App\Notifications\NotificationRegistry;
use App\Notifications\Notifier;
use App\Notifications\PaymentNotice;
use Carbon\CarbonImmutable;
use Database\Seeders\AppSettingSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Feature\Notifications\FakeProvider;

beforeEach(function () {
    $this->seed(AppSettingSeeder::class);
    AppSetting::put('phone_digits', '10');
    app(NotificationRegistry::class)->registerProvider(FakeProvider::class);
    NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://waha.example.test:3000', 'api_key' => 'k']]);
    NotificationProvider::query()->create(['provider' => 'fake', 'enabled' => true, 'settings' => ['token' => 'tok12345']]);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-08-19 10:00'));
    $this->account = Account::factory()->create(['fullname' => 'Asha', 'mobile' => '9876543210', 'expiry' => '2026-08-22 23:33:00',
        'plan_id' => Plan::factory()->create(['price' => 500])]);
});

function wahaRule(array $attributes = []): NotificationRule
{
    return NotificationRule::factory()->enabled()->create([
        'provider' => 'waha', 'template' => [], 'values' => ['customer_name'], 'approved_text' => 'Dear {1}, hello.', ...$attributes,
    ]);
}

it('queues a scheduled WAHA reminder behind instant messages', function () {
    wahaRule(['trigger' => 'before_expiry', 'trigger_settings' => ['days' => 3]]);

    app(Notifier::class)->dispatchScheduled(CarbonImmutable::now());

    $log = NotificationLog::query()->sole();
    expect($log->scheduled)->toBeTrue();
    Queue::assertPushedOn('whatsapp-later', SendWahaMessage::class, fn (SendWahaMessage $job): bool => $job->logId === $log->id);
    Queue::assertNotPushed(SendNotification::class);
});

it('queues a recharge message for WAHA at once, with what it is about', function () {
    wahaRule(['trigger' => 'recharge_done', 'trigger_settings' => []]);
    $recharge = Recharge::factory()->create(['account_id' => $this->account->id]);

    app(Notifier::class)->fire('recharge_done', $this->account, $recharge);

    $log = NotificationLog::query()->sole();
    expect($log->recharge_id)->toBe($recharge->id)
        ->and($log->scheduled)->toBeFalse();
    Queue::assertPushedOn('whatsapp-now', SendWahaMessage::class);
});

it('keeps other providers on the notifications queue', function () {
    NotificationRule::factory()->enabled()->create(['trigger' => 'recharge_done', 'trigger_settings' => []]);

    app(Notifier::class)->fire('recharge_done', $this->account, Recharge::factory()->create(['account_id' => $this->account->id]));

    Queue::assertPushedOn('notifications', SendNotification::class);
    Queue::assertNotPushed(SendWahaMessage::class);
});

it('picks one of the rule\'s wordings for each message', function () {
    wahaRule(['trigger' => 'recharge_done', 'trigger_settings' => [], 'other_texts' => ['Hi {1}, done.', '', 'Hello {1}, thanks.']]);

    foreach (range(1, 12) as $ignored) {
        app(Notifier::class)->fire('recharge_done', $this->account, Recharge::factory()->create(['account_id' => $this->account->id]));
    }

    $previews = NotificationLog::query()->pluck('preview')->unique()->values()->all();
    expect($previews)->each->toBeIn(['Dear Asha, hello.', 'Hi Asha, done.', 'Hello Asha, thanks.'])
        ->and(count($previews))->toBeGreaterThan(1);
});

it('sends a held password through WAHA in the text but keeps the mask in the log', function () {
    wahaRule(['trigger' => 'pppoe_password', 'trigger_settings' => [], 'values' => ['pppoe_password'], 'approved_text' => 'Your new password is {1}']);

    app(Notifier::class)->fire('pppoe_password', $this->account, secret: 'Pw12345x');

    $log = NotificationLog::query()->sole();
    expect($log->preview)->toBe('Your new password is ********')
        ->and($log->toMessage()->text)->toBe('Your new password is Pw12345x');
});

describe('documents', function () {
    beforeEach(function () {
        turnInvoicingOn();
        Storage::fake('billing');
        Storage::fake('local');
    });

    it('attaches the invoice of an invoiced recharge, made in memory', function () {
        $rule = wahaRule(['trigger' => 'recharge_done', 'trigger_settings' => []]);
        $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Recharge, now());
        $recharge = Recharge::factory()->create(['account_id' => $this->account->id, 'invoice_id' => $invoice->id]);
        $log = NotificationLog::factory()->create(['provider' => 'waha', 'once_key' => fake()->uuid(), 'notification_rule_id' => $rule->id, 'recharge_id' => $recharge->id]);

        $files = MessageDocuments::for($log);

        expect($files)->toHaveCount(1)
            ->and($files[0]->filename)->toBe("Invoice-{$invoice->number}.pdf")
            ->and($files[0]->mimetype)->toBe('application/pdf')
            ->and($files[0]->contents)->toStartWith('%PDF')
            ->and(MessageDocuments::missing($log))->toBeFalse()
            ->and(Storage::disk('billing')->allFiles())->toBe([])
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('sends the text alone for a recharge without an invoice', function () {
        $rule = wahaRule(['trigger' => 'recharge_done', 'trigger_settings' => []]);
        $recharge = Recharge::factory()->create(['account_id' => $this->account->id, 'invoice_id' => null]);
        $log = NotificationLog::factory()->create(['provider' => 'waha', 'once_key' => fake()->uuid(), 'notification_rule_id' => $rule->id, 'recharge_id' => $recharge->id]);

        expect(MessageDocuments::for($log))->toBe([])
            ->and(MessageDocuments::missing($log))->toBeFalse();
    });

    it('sends the text alone when the PDF cannot be made, and says why', function () {
        Sleep::fake();
        Http::fake(['*/api/contacts/check-exists*' => Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us']), '*' => Http::response(['id' => 'w-1'], 201)]);
        WahaStatus::query()->create(['status' => 'WORKING', 'reachable' => true]);
        app()->instance(InvoicePdf::class, new class implements InvoicePdf
        {
            public function render(Invoice $invoice): string
            {
                throw new RuntimeException('The logo file cannot be read.');
            }
        });
        $rule = wahaRule(['trigger' => 'recharge_done', 'trigger_settings' => []]);
        $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Recharge, now());
        $recharge = Recharge::factory()->create(['account_id' => $this->account->id, 'invoice_id' => $invoice->id]);
        $log = NotificationLog::factory()->create(['provider' => 'waha', 'channel' => 'whatsapp', 'to' => '+919876543210', 'once_key' => fake()->uuid(),
            'notification_rule_id' => $rule->id, 'account_id' => $this->account->id, 'recharge_id' => $recharge->id]);

        app()->call([(new SendWahaMessage($log->id))->withFakeQueueInteractions(), 'handle']);

        expect($log->fresh()->status)->toBe(NotificationStatus::Sent)
            ->and($log->fresh()->error)->toBe('PDF not attached: The logo file cannot be read.');
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sendFile'));
    });

    it('notes a cancelled invoice as missing', function () {
        $rule = wahaRule(['trigger' => 'recharge_done', 'trigger_settings' => []]);
        $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Recharge, now());
        $recharge = Recharge::factory()->create(['account_id' => $this->account->id, 'invoice_id' => $invoice->id]);
        $invoice->update(['status' => InvoiceStatus::Cancelled]);
        $log = NotificationLog::factory()->create(['provider' => 'waha', 'once_key' => fake()->uuid(), 'notification_rule_id' => $rule->id, 'recharge_id' => $recharge->id]);

        expect(MessageDocuments::for($log))->toBe([])
            ->and(MessageDocuments::missing($log))->toBeTrue();
    });

    it('attaches a receipt for each payment', function () {
        $rule = wahaRule(['trigger' => 'payment_recorded', 'trigger_settings' => []]);
        $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Manual, now());
        $payments = Payment::factory()->count(2)->create(['invoice_id' => $invoice->id, 'amount' => '100.00']);
        $log = NotificationLog::factory()->create(['provider' => 'waha', 'once_key' => fake()->uuid(), 'notification_rule_id' => $rule->id, 'payment_ids' => $payments->pluck('id')->all()]);

        expect(array_map(fn ($file): string => $file->filename, MessageDocuments::for($log)))
            ->toBe(["Receipt-RCPT-{$payments[0]->id}.pdf", "Receipt-RCPT-{$payments[1]->id}.pdf"]);
    });

    it('sends each further receipt as its own paced message', function () {
        wahaRule(['trigger' => 'payment_recorded', 'trigger_settings' => []]);
        $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Manual, now());
        $payments = Payment::factory()->count(3)->create(['invoice_id' => $invoice->id, 'amount' => '100.00']);

        app(Notifier::class)->fire('payment_recorded', $this->account, payment: new PaymentNotice('online-7', '300.00', 'RCPT-7', 'INV-1', 'Online', '0.00'), paymentIds: $payments->pluck('id')->all());

        $logs = NotificationLog::query()->orderBy('id')->get();
        expect($logs)->toHaveCount(3)
            ->and($logs[0]->payment_ids)->toBe([$payments[0]->id])
            ->and($logs[0]->preview)->toBe('Dear Asha, hello.')
            ->and($logs[1]->payment_ids)->toBe([$payments[1]->id])
            ->and($logs[1]->preview)->toBe("Receipt RCPT-{$payments[1]->id}")
            ->and($logs[2]->preview)->toBe("Receipt RCPT-{$payments[2]->id}")
            ->and(array_map(fn ($file): string => $file->filename, MessageDocuments::for($logs[1])))->toBe(["Receipt-RCPT-{$payments[1]->id}.pdf"]);
        Queue::assertPushedOn('whatsapp-now', SendWahaMessage::class);
        Queue::assertPushed(SendWahaMessage::class, 3);
    });

    it('attaches nothing when the rule says not to, or for a provider that sends no files', function () {
        $rule = wahaRule(['trigger' => 'payment_recorded', 'trigger_settings' => [], 'attach_document' => false]);
        $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Manual, now());
        $payment = Payment::factory()->create(['invoice_id' => $invoice->id]);

        expect(MessageDocuments::for(NotificationLog::factory()->create(['provider' => 'waha', 'once_key' => fake()->uuid(), 'notification_rule_id' => $rule->id, 'payment_ids' => [$payment->id]])))->toBe([])
            ->and(MessageDocuments::for(NotificationLog::factory()->create(['provider' => 'fake', 'once_key' => fake()->uuid(), 'notification_rule_id' => $rule->id, 'payment_ids' => [$payment->id]])))->toBe([]);
    });

    it('makes a sample invoice and receipt from made-up data', function () {
        app(IssueInvoice::class)->handle($this->account, billingLines('500'), false, InvoiceKind::Manual, now());

        $invoice = MessageDocuments::sample('recharge_done');
        $receipt = MessageDocuments::sample('payment_recorded');

        expect($invoice->filename)->toBe('Invoice-INV-SAMPLE.pdf')
            ->and($invoice->contents)->toStartWith('%PDF')
            ->and($receipt->filename)->toBe('Receipt-RCPT-SAMPLE.pdf')
            ->and($receipt->contents)->toStartWith('%PDF')
            ->and(MessageDocuments::sample('before_expiry'))->toBeNull();
    });
});
