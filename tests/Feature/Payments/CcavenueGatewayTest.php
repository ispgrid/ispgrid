<?php

use App\Actions\Billing\IssueInvoice;
use App\Contracts\UntestedGateway;
use App\Enums\InvoiceKind;
use App\Enums\OnlinePaymentStatus;
use App\Exceptions\GatewayUnavailable;
use App\Models\Account;
use App\Models\GatewaySetting;
use App\Models\OnlinePayment;
use App\Models\Payment;
use App\Payments\Ccavenue\CcavenueGateway;
use App\Payments\GatewayStatus;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

const CCAV_MERCHANT = '123456';
const CCAV_ACCESS = 'AVTESTACCESSCODE01';
const CCAV_KEY = 'ccavenue-working-key-for-tests-0001';
const CCAV_ATTEMPT = '01JQUICKPAYTESTORDER000007';

beforeEach(function () {
    $this->payment = OnlinePayment::factory()->create([
        'public_id' => CCAV_ATTEMPT, 'gateway' => 'ccavenue', 'gateway_order_id' => CCAV_ATTEMPT, 'amount' => '708.50', 'currency' => 'INR',
        'account_id' => Account::factory()->create(['fullname' => 'Asha Rao', 'mobile' => '9876543210', 'email' => 'asha@example.com']),
    ]);
});

/**
 * @param  array<string, string>  $settings
 */
function ccavenue(array $settings = []): CcavenueGateway
{
    return new CcavenueGateway(ccavenueSettings($settings));
}

/**
 * @param  array<string, string>  $settings
 * @return array<string, string>
 */
function ccavenueSettings(array $settings = []): array
{
    return [...['environment' => 'test', 'merchant_id' => CCAV_MERCHANT, 'access_code' => CCAV_ACCESS, 'working_key' => CCAV_KEY, 'host' => '', 'api_host' => ''], ...$settings];
}

/**
 * CCAvenue's kit encryption, written out here on its own so the test does not trust the class: AES-128-CBC, key =
 * MD5 of the working key (raw bytes), IV = bytes 0 to 15, hex text.
 */
function ccavenueKitEncrypt(string $plain, string $key = CCAV_KEY): string
{
    return bin2hex((string) openssl_encrypt($plain, 'aes-128-cbc', hex2bin(md5($key)), OPENSSL_RAW_DATA, hex2bin('000102030405060708090a0b0c0d0e0f')));
}

/**
 * @return array<string, mixed>
 */
function ccavenueOrder(string $status, string|float $amount = '708.50', string $orderNo = CCAV_ATTEMPT): array
{
    return ['reference_no' => '113000123456', 'order_no' => $orderNo, 'order_currncy' => 'INR', 'order_amt' => $amount, 'order_gross_amt' => $amount,
        'order_status' => $status, 'order_status_date_time' => '2026-12-12 10:15:00.0', 'order_bank_ref_no' => 'BANKREF77', 'order_option_type' => 'OPTUPI',
        'order_bill_name' => 'Asha Rao', 'order_bill_email' => 'asha@example.com', 'order_bill_tel' => '9876543210', 'order_card_name' => 'Visa',
        'order_bank_response' => 'Y', 'error_desc' => '', 'error_code' => '', 'status' => 0];
}

/**
 * @param  array<string, mixed>  $order
 */
function ccavenueFake(array $order, string $key = CCAV_KEY): void
{
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(['*/apis/servlet/DoWebTrans' => Http::response('status=0&enc_response='.ccavenueKitEncrypt((string) json_encode($order), $key)."&enc_error_code=\n")]);
}

/**
 * The encResp CCAvenue posts back to the return address.
 *
 * @param  array<string, string>  $fields
 * @return array<string, string>
 */
function ccavenueReturn(array $fields = [], string $key = CCAV_KEY): array
{
    $plain = http_build_query([...['order_id' => CCAV_ATTEMPT, 'tracking_id' => '113000123456', 'bank_ref_no' => 'BANKREF77', 'order_status' => 'Success',
        'amount' => '708.50', 'currency' => 'INR', 'merchant_param1' => CCAV_ATTEMPT], ...$fields]);

    return ['encResp' => ccavenueKitEncrypt($plain, $key), 'orderNo' => $fields['order_id'] ?? CCAV_ATTEMPT];
}

it('is marked untested and charges in rupees only', function () {
    expect(ccavenue())->toBeInstanceOf(UntestedGateway::class)
        ->and(CcavenueGateway::key())->toBe('ccavenue')
        ->and(CcavenueGateway::label())->toBe('CCAvenue')
        ->and(CcavenueGateway::currencies())->toBe(['INR'])
        ->and(collect(CcavenueGateway::settingFields())->pluck('name')->all())->toBe(['environment', 'merchant_id', 'access_code', 'working_key', 'host', 'api_host'])
        ->and(collect(CcavenueGateway::settingFields())->firstWhere('name', 'working_key')->type)->toBe('secret');
});

it('encrypts like the CCAvenue kit and opens only its own text', function () {
    $plain = 'order_id=ABC&amount=1.00';

    expect(CcavenueGateway::encrypt($plain, CCAV_KEY))->toBe(ccavenueKitEncrypt($plain))
        ->and(CcavenueGateway::decrypt(ccavenueKitEncrypt($plain), CCAV_KEY))->toBe($plain)
        ->and(CcavenueGateway::decrypt(strtoupper(ccavenueKitEncrypt($plain))."\n", CCAV_KEY))->toBe($plain)
        ->and(CcavenueGateway::decrypt(ccavenueKitEncrypt($plain, 'another-key'), CCAV_KEY))->not->toBe($plain)
        ->and(CcavenueGateway::decrypt('not hex at all', CCAV_KEY))->toBeNull()
        ->and(CcavenueGateway::decrypt('abcd', CCAV_KEY))->toBeNull()
        ->and(CcavenueGateway::decrypt('', CCAV_KEY))->toBeNull();
});

it('starts a payment with an encrypted order for the attempt\'s amount and return url', function () {
    $return = 'https://isp.example/pay/return/ccavenue?attempt='.CCAV_ATTEMPT;
    $start = ccavenue()->start($this->payment, $return);

    parse_str((string) CcavenueGateway::decrypt($start->fields['encRequest'], CCAV_KEY), $order);

    expect($start->kind)->toBe('form')
        ->and($start->url)->toBe('https://test.ccavenue.com/transaction/transaction.do?command=initiateTransaction')
        ->and($start->orderId)->toBe(CCAV_ATTEMPT)
        ->and(array_keys($start->fields))->toBe(['encRequest', 'access_code'])
        ->and($start->fields['access_code'])->toBe(CCAV_ACCESS)
        ->and($order)->toBe([
            'merchant_id' => CCAV_MERCHANT, 'order_id' => CCAV_ATTEMPT, 'currency' => 'INR', 'amount' => '708.50', 'redirect_url' => $return,
            'cancel_url' => $return, 'language' => 'EN', 'billing_name' => 'Asha Rao', 'billing_tel' => '9876543210', 'billing_email' => 'asha@example.com',
            'merchant_param1' => CCAV_ATTEMPT,
        ])
        ->and(strlen((string) $start->orderId))->toBeLessThanOrEqual(30)
        ->and(json_encode($start->fields))->not->toContain(CCAV_KEY)->not->toContain('asha@example.com');
});

it('uses the live and overridden hosts and leaves out what the customer has not given', function () {
    $this->payment->account->update(['fullname' => 'R2-D2 <O\'Neil>', 'mobile' => null, 'email' => null]);

    $live = ccavenue(['environment' => 'live'])->start($this->payment->fresh(), 'https://isp.example/r');
    $custom = ccavenue(['host' => 'https://pay.example.net/'])->start($this->payment->fresh(), 'https://isp.example/r');
    parse_str((string) CcavenueGateway::decrypt($live->fields['encRequest'], CCAV_KEY), $order);

    expect($live->url)->toBe('https://secure.ccavenue.com/transaction/transaction.do?command=initiateTransaction')
        ->and($custom->url)->toBe('https://pay.example.net/transaction/transaction.do?command=initiateTransaction')
        ->and($order['billing_name'])->toBe('R2-D2 O\'Neil')
        ->and($order)->not->toHaveKey('billing_tel')->not->toHaveKey('billing_email');
});

it('refuses a start without the merchant id, access code or working key', function (string $missing) {
    expect(fn () => ccavenue([$missing => ''])->start($this->payment, 'https://isp.example/r'))->toThrow(GatewayUnavailable::class);
})->with(['merchant_id', 'access_code', 'working_key']);

it('reports paid for a successful order with the amount, currency and reference', function () {
    ccavenueFake(ccavenueOrder('Successful', '708.5'));

    $result = ccavenue()->status($this->payment);

    Http::assertSent(function (ClientRequest $request): bool {
        $data = $request->data();

        return $request->url() === 'https://apitest.ccavenue.com/apis/servlet/DoWebTrans' && $request->method() === 'POST'
            && array_diff_key($data, ['enc_request' => 1]) === ['access_code' => CCAV_ACCESS, 'command' => 'orderStatusTracker', 'request_type' => 'JSON', 'response_type' => 'JSON', 'version' => '1.2']
            && CcavenueGateway::decrypt($data['enc_request'], CCAV_KEY) === '{"order_no":"'.CCAV_ATTEMPT.'"}';
    });

    expect($result->status)->toBe(GatewayStatus::Paid)
        ->and($result->amount)->toBe('708.50')
        ->and($result->currency)->toBe('INR')
        ->and($result->txnId)->toBe('113000123456')
        ->and($result->providerStatus)->toBe('Successful');
});

it('counts a shipped order as paid, accepts a numeric amount and asks the live status host', function () {
    ccavenueFake(ccavenueOrder('Shipped', 708.5));

    expect(ccavenue(['environment' => 'live'])->status($this->payment)->amount)->toBe('708.50');
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.ccavenue.com/apis/servlet/DoWebTrans');

    ccavenueFake(ccavenueOrder('Shipped'));
    ccavenue(['api_host' => 'https://api.example.net/'])->status($this->payment);
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.example.net/apis/servlet/DoWebTrans');
});

it('reports pending for anything that is not a confirmed success, a failure too because CCAvenue allows a retry', function (array $order) {
    ccavenueFake($order);

    expect(ccavenue()->status($this->payment)->status)->toBe(GatewayStatus::Pending);
})->with([
    'aborted' => [ccavenueOrder('Aborted')],
    'unsuccessful' => [ccavenueOrder('Unsuccessful')],
    'awaited' => [ccavenueOrder('Awaited')],
    'initiated' => [ccavenueOrder('Initiated')],
    'refunded' => [ccavenueOrder('Refunded')],
    'lower case' => [ccavenueOrder('successful')],
    'inner error' => [['error_desc' => 'Order List: Invalid Parameter', 'error_code' => '51313', 'status' => 1]],
    'inner status 1' => [[...ccavenueOrder('Successful'), 'status' => 1]],
    'no inner status' => [array_diff_key(ccavenueOrder('Successful'), ['status' => 1])],
    'another order' => [ccavenueOrder('Successful', orderNo: 'SOMEOTHERORDER')],
    'no amount' => [array_diff_key(ccavenueOrder('Successful'), ['order_amt' => 1])],
    'junk amount' => [ccavenueOrder('Successful', 'abc')],
    'array amount' => [[...ccavenueOrder('Successful'), 'order_amt' => ['1']]],
    'array status' => [[...ccavenueOrder('Successful'), 'order_status' => ['Successful']]],
    'no currency' => [array_diff_key(ccavenueOrder('Successful'), ['order_currncy' => 1])],
]);

it('reports pending when the answer is refused, unreadable or unreachable', function (callable $fake) {
    $fake();

    expect(ccavenue()->status($this->payment)->status)->toBe(GatewayStatus::Pending);
})->with([
    'outer error' => [fn () => Http::fake(['*' => Http::response('status=1&enc_response=Access_code: Invalid Parameter&enc_error_code=51407')])],
    'another key' => [fn () => ccavenueFake(ccavenueOrder('Successful'), 'someone-elses-key')],
    'not json inside' => [fn () => Http::fake(['*' => Http::response('status=0&enc_response='.ccavenueKitEncrypt('Successful'))])],
    'empty body' => [fn () => Http::fake(['*' => Http::response('')])],
    'server error' => [fn () => Http::fake(['*' => Http::response('oops', 500)])],
    'unreachable' => [fn () => Http::fake(['*' => Http::failedConnection()])],
]);

it('asks nothing without an order id or a working key', function () {
    Http::fake();

    expect(ccavenue(['working_key' => ''])->status($this->payment)->status)->toBe(GatewayStatus::Pending);
    $this->payment->forceFill(['gateway_order_id' => null])->save();
    expect(ccavenue()->status($this->payment->fresh())->status)->toBe(GatewayStatus::Pending);

    Http::assertNothingSent();
});

it('accepts a genuine return and a plain return and names the attempt', function () {
    expect(ccavenue()->verify(Request::create('/pay/return/ccavenue?attempt='.CCAV_ATTEMPT, 'POST', ccavenueReturn())))->toBe(CCAV_ATTEMPT)
        ->and(ccavenue()->verify(Request::create('/pay/return/ccavenue', 'POST', ccavenueReturn(['order_status' => 'Aborted']))))->toBe(CCAV_ATTEMPT)
        ->and(ccavenue()->verify(Request::create('/pay/return/ccavenue', 'GET', ['attempt' => CCAV_ATTEMPT])))->toBe(CCAV_ATTEMPT);
});

it('rejects a return that does not open with our key or names no attempt of this gateway', function () {
    OnlinePayment::factory()->create(['public_id' => 'OTHERGATEWAYATTEMPT00002', 'gateway' => 'fake', 'gateway_order_id' => 'OTHERGWORDER']);
    $post = fn (array $fields): Request => Request::create('/pay/return/ccavenue', 'POST', $fields);

    expect(ccavenue()->verify($post(ccavenueReturn(key: 'someone-elses-key'))))->toBeNull()
        ->and(ccavenue()->verify($post(['encResp' => 'deadbeef'])))->toBeNull()
        ->and(ccavenue()->verify($post(['encResp' => ['x']])))->toBeNull()
        ->and(ccavenue()->verify($post([])))->toBeNull()
        ->and(ccavenue()->verify($post(['encResp' => ccavenueKitEncrypt('tracking_id=1&order_status=Success')])))->toBeNull()
        ->and(ccavenue()->verify($post(ccavenueReturn(['order_id' => 'UNKNOWNORDER']))))->toBeNull()
        ->and(ccavenue()->verify($post(ccavenueReturn(['order_id' => 'OTHERGWORDER']))))->toBeNull()
        ->and(ccavenue(['working_key' => ''])->verify($post(ccavenueReturn())))->toBeNull()
        ->and(ccavenue()->verify(Request::create('/pay/return/ccavenue?attempt='.CCAV_ATTEMPT, 'POST')))->toBeNull()
        ->and(ccavenue()->verify(Request::create('/pay/return/ccavenue', 'GET', ['attempt' => 'NOSUCHATTEMPT'])))->toBeNull()
        ->and(ccavenue()->verify(Request::create('/pay/return/ccavenue', 'GET', ['attempt' => 'OTHERGATEWAYATTEMPT00002'])))->toBeNull()
        ->and(ccavenue()->verify(Request::create('/pay/return/ccavenue', 'GET')))->toBeNull();
});

describe('through the routes', function () {
    beforeEach(function () {
        GatewaySetting::query()->updateOrCreate(['gateway' => 'ccavenue'], ['enabled' => true, 'settings' => ccavenueSettings()]);
    });

    it('records the payment only when the status API confirms it', function () {
        turnQuickPayOn('7');
        app(IssueInvoice::class)->handle($this->payment->account, billingLines('100'), false, InvoiceKind::Manual, now());
        $this->payment->update(['amount' => '118.00', 'dues_amount' => '118.00']);

        ccavenueFake(ccavenueOrder('Awaited', '118.00'));
        $this->post(route('pay.return', ['ccavenue', 'attempt' => CCAV_ATTEMPT]), ccavenueReturn(['amount' => '118.00']));

        expect(Payment::query()->count())->toBe(0)->and($this->payment->fresh()->status)->toBe(OnlinePaymentStatus::Pending);

        ccavenueFake(ccavenueOrder('Successful', '118.00'));
        $this->post(route('pay.webhook', 'ccavenue'), ccavenueReturn(['amount' => '118.00']))->assertOk();

        expect($this->payment->fresh()->status)->toBe(OnlinePaymentStatus::Paid)->and(Payment::query()->count())->toBe(1);
    });

    it('flags an amount that differs from the attempt', function () {
        ccavenueFake(ccavenueOrder('Successful', '1.00'));

        $this->post(route('pay.return', ['ccavenue', 'attempt' => CCAV_ATTEMPT]), ccavenueReturn(['amount' => '1.00']));

        expect(Payment::query()->count())->toBe(0)->and($this->payment->fresh()->status)->toBe(OnlinePaymentStatus::NeedsAttention);
    });

    it('keeps keys and customer details out of the stored answer', function () {
        ccavenueFake(ccavenueOrder('Awaited'));

        $this->post(route('pay.return', ['ccavenue', 'attempt' => CCAV_ATTEMPT]), ccavenueReturn());

        $stored = (string) json_encode($this->payment->fresh()->gateway_response);
        expect($stored)->toContain('113000123456')->toContain('Awaited')
            ->not->toContain(CCAV_KEY)->not->toContain(CCAV_ACCESS)->not->toContain('9876543210')->not->toContain('asha@example.com')
            ->not->toContain('Asha Rao')->not->toContain('BANKREF77')->not->toContain('Visa');
    });
});
