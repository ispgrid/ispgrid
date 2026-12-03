<?php

use App\Actions\Billing\IssueInvoice;
use App\Actions\Payments\SettleOnlinePayment;
use App\Actions\Payments\StartOnlinePayment;
use App\Billing\PaymentInput;
use App\Enums\InvoiceKind;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\NotificationLog;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Notifications\NotificationRegistry;
use App\Notifications\Notifier;
use App\Notifications\PaymentNotice;
use Database\Seeders\AppSettingSeeder;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Fakes\FakeGateway;
use Tests\Feature\Notifications\FakeProvider;

beforeEach(function () {
    $this->seed([AppSettingSeeder::class]);
    AppSetting::put('phone_digits', '10');
    app(NotificationRegistry::class)->registerProvider(FakeProvider::class);
    NotificationProvider::query()->create(['provider' => 'fake', 'enabled' => true, 'settings' => ['token' => 'tok12345']]);
    Queue::fake();
    turnQuickPayOn('7');
    $this->account = Account::factory()->create(['mobile' => '9876543210', 'plan_id' => Plan::factory()->create(['price' => 500]), 'expiry' => now()->addDays(20)]);
    $this->actingAs(staffHolding(...Permission::cases()));
    $this->rule = NotificationRule::factory()->enabled()->create(['trigger' => 'payment_recorded', 'trigger_settings' => [],
        'values' => ['customer_name', 'payment_amount', 'receipt_number', 'balance_due']]);
});

it('messages the customer when staff record a payment', function () {
    $invoice = app(IssueInvoice::class)->handle($this->account, billingLines('100'), false, InvoiceKind::Manual, now());

    Livewire::test('pages::customers.billing-tab', ['accountId' => $this->account->id])
        ->call('openRecordPayment', $invoice->id)
        ->set('payment_amount', '50')
        ->call('recordPayment')
        ->assertHasNoErrors();

    $payment = Payment::query()->sole();
    $log = NotificationLog::query()->sole();
    expect($log->once_key)->toBe("rule:{$this->rule->id}:payment:payment-{$payment->id}")
        ->and($log->values)->toBe([$this->account->fullname, '50.00', 'RCPT-'.$payment->id, '68.00'])
        ->and($log->payment_ids)->toBe([$payment->id]);
});

it('does not fire for a payment taken with a recharge or an invoice', function () {
    $cash = PaymentMethod::query()->where('name', 'Cash')->sole();
    app(IssueInvoice::class)->handle($this->account, billingLines('100'), false, InvoiceKind::Manual, now(), new PaymentInput($cash->id, '118', null, now(), null));

    expect(NotificationLog::query()->count())->toBe(0);
});

it('does not fire for an online payment', function () {
    app(IssueInvoice::class)->handle($this->account, billingLines('100'), false, InvoiceKind::Manual, now());
    $payment = app(StartOnlinePayment::class)->handle($this->account->id, 'fake')->payment;
    FakeGateway::pay($payment);

    app(SettleOnlinePayment::class)->handle($payment->public_id);

    expect(NotificationLog::query()->where('notification_rule_id', $this->rule->id)->count())->toBe(0);
});

it('messages a payment only once', function () {
    $notice = new PaymentNotice('payment-9', '50.00', 'RCPT-9', 'INV-1', 'Cash', '0.00');

    app(Notifier::class)->fire('payment_recorded', $this->account, payment: $notice, paymentIds: [9]);
    app(Notifier::class)->fire('payment_recorded', $this->account, payment: $notice, paymentIds: [9]);

    expect(NotificationLog::query()->count())->toBe(1);
});

it('offers the payment values on the rule form', function () {
    $trigger = app(NotificationRegistry::class)->trigger('payment_recorded');

    expect($trigger::label())->toBe('Payment recorded')
        ->and($trigger::scheduled())->toBeFalse()
        ->and($trigger::placeholders())->toContain('payment_amount', 'receipt_number', 'balance_due', 'customer_name');
});
