<?php

use App\Actions\Customers\RechargeAccount;
use App\Billing\ChargeOptions;
use App\Billing\PaymentInput;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Recharge;
use App\Models\User;
use App\Notifications\PaymentNotice;
use App\Notifications\Placeholders;
use App\Notifications\Providers\Msg91Sms;
use App\Notifications\Providers\WacrmWhatsApp;
use App\Payments\PayCode;
use Carbon\CarbonImmutable;
use Database\Seeders\AppSettingSeeder;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    $this->seed(AppSettingSeeder::class);
    AppSetting::put('notice_isp_name', 'Fast Net');
    AppSetting::put('notice_phone', '1800 123');
});

it('fills every value a rule can use', function () {
    $now = CarbonImmutable::parse('2026-08-19 10:00');
    $plan = Plan::factory()->create(['name' => 'Home 25', 'download' => '25M', 'price' => 2000]);
    $account = Account::factory()->create([
        'username' => 'asha01', 'fullname' => 'Asha Rao', 'mobile' => '9876543210', 'plan_id' => $plan->id,
        'expiry' => '2026-08-22 23:33:00',
    ]);
    $recharge = Recharge::query()->create(['account_id' => $account->id, 'plan_id' => $plan->id, 'new_expiry' => $account->expiry, 'amount' => '2000', 'note' => 'UPI 412345678901']);
    $recharge->forceFill(['created_at' => '2026-08-19 09:45:00'])->save();

    $keys = array_keys(Placeholders::labels());
    $payment = new PaymentNotice('ORDER1', '590', 'RCPT-7, RCPT-8', 'INV-3', 'Online (Paytm)', '100');
    $result = (new Placeholders)->values($keys, $account, $recharge, $now, $payment);

    expect(array_combine($keys, $result['values']))->toBe([
        'customer_name' => 'Asha Rao',
        'username' => 'asha01',
        'mobile' => '9876543210',
        'plan_name' => 'Home 25',
        'plan_speed' => '25M',
        'plan_price' => '2000.00',
        'amount_paid' => '2000.00',
        'recharge_reference' => (string) $recharge->id,
        'recharge_note' => 'UPI 412345678901',
        'recharge_date' => '19-Aug-2026',
        'recharge_datetime' => '19-Aug-2026 09:45AM',
        'expiry_date' => '22-Aug-2026',
        'expiry_datetime' => '22-Aug-2026 11:33PM',
        'days_left' => '3',
        'isp_name' => 'Fast Net',
        'support_number' => '1800 123',
        'payment_amount' => '590.00',
        'receipt_number' => 'RCPT-7, RCPT-8',
        'invoice_number' => 'INV-3',
        'payment_method' => 'Online (Paytm)',
        'balance_due' => '100.00',
        'pay_code' => '',
        'pay_link' => '',
        'selfcare_url' => url('/selfcare'),
        'selfcare_password' => '********',
        'pppoe_password' => '********',
        'service' => '',
        'service_expiry' => '',
        'static_ip' => '',
    ])->and($result['trimmed'])->toBeFalse();
});

it('gives the money taken with an invoiced recharge as the amount paid, not the invoice total', function (?string $paid, string $expected) {
    turnInvoicingOn();
    $this->actingAs(User::factory()->create());
    $plan = Plan::factory()->create(['price' => 500]);
    $account = Account::factory()->create(['plan_id' => $plan->id]);
    $payment = $paid === null ? null : new PaymentInput(PaymentMethod::query()->where('name', 'Cash')->sole()->id, $paid, null, now(), null);

    $recharge = app(RechargeAccount::class)->handle($account->id, $plan->id, now()->addDays(30), '500', null, charge: new ChargeOptions(payment: $payment));

    expect((new Placeholders)->values(['amount_paid'], $account->refresh(), $recharge, CarbonImmutable::now())['values'])->toBe([$expected]);
})->with([
    'part paid' => ['300', '300.00'],
    'nothing paid yet' => [null, '0.00'],
]);

it('gives the whole pay link, never cut, only while the pay page is open', function () {
    URL::forceRootUrl('http://billing.fastnet-broadband.example');
    $account = Account::factory()->create();
    $payLink = fn (): array => (new Placeholders)->values(['pay_link'], $account, null, CarbonImmutable::now());

    expect($payLink()['values'][0])->toBe('');

    turnQuickPayOn();

    expect($payLink()['values'][0])->toBe('http://billing.fastnet-broadband.example/p/'.PayCode::for($account->id))
        ->and($payLink()['trimmed'])->toBeFalse();
});

it('gives the pay code only while the pay page is open', function () {
    $account = Account::factory()->create();
    $payCode = fn (): string => (new Placeholders)->values(['pay_code'], $account, null, CarbonImmutable::now())['values'][0];

    expect($payCode())->toBe('');

    turnQuickPayOn();

    expect($payCode())->toBe(PayCode::for($account->id))
        ->and(PayCode::for($account->id))->toMatch('/^'.$account->id.'-[0-9a-z]{6}$/');
});

it('cuts a value to the DLT limit of 30 characters for MSG91 and says so', function () {
    $account = Account::factory()->create(['fullname' => str_repeat('A', 40)]);

    $result = (new Placeholders)->values(['customer_name'], $account, null, CarbonImmutable::now(), maxLength: Placeholders::maxLengthFor(Msg91Sms::class));

    expect($result['values'][0])->toBe(str_repeat('A', 30))
        ->and($result['trimmed'])->toBeTrue();
});

it('keeps every value whole for a provider without a length limit', function () {
    $account = Account::factory()->create(['fullname' => str_repeat('A', 40)]);

    $result = (new Placeholders)->values(['customer_name'], $account, null, CarbonImmutable::now(), maxLength: Placeholders::maxLengthFor(WacrmWhatsApp::class));

    expect($result['values'][0])->toBe(str_repeat('A', 40))
        ->and($result['trimmed'])->toBeFalse();
});

it('says zero days left once the plan has expired, and nothing for a customer who never expires', function () {
    $now = CarbonImmutable::parse('2026-08-19 10:00');
    $expired = Account::factory()->create(['expiry' => '2026-08-17 10:00']);
    $never = Account::factory()->create(['expiry' => null]);

    expect((new Placeholders)->values(['days_left', 'expiry_date'], $expired, null, $now)['values'])->toBe(['0', '17-Aug-2026'])
        ->and((new Placeholders)->values(['days_left', 'expiry_date'], $never, null, $now)['values'])->toBe(['', '']);
});

it('shows the value names when there is no customer to take values from', function () {
    expect((new Placeholders)->values(['customer_name', 'plan_name'], null, null, CarbonImmutable::now())['values'])
        ->toBe(['[Customer name]', '[Plan name]']);
});

it('fills the approved text for the preview', function () {
    expect(Placeholders::preview('Dear {1}, renew by {2}. {1}!', ['Asha', '22-Aug-2026']))->toBe('Dear Asha, renew by 22-Aug-2026. Asha!')
        ->and(Placeholders::preview(null, ['Asha']))->toBeNull();
});
