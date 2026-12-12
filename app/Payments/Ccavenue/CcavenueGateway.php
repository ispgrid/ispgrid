<?php

namespace App\Payments\Ccavenue;

use App\Contracts\PaymentGateway;
use App\Contracts\UntestedGateway;
use App\Exceptions\GatewayUnavailable;
use App\Models\OnlinePayment;
use App\Notifications\SettingField;
use App\Payments\CustomerDetails;
use App\Payments\EnvironmentField;
use App\Payments\GatewayAmount;
use App\Payments\GatewayResult;
use App\Payments\GatewayStart;
use App\Payments\GatewayStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * CCAvenue, non-seamless checkout (the customer's browser posts the encrypted order to CCAvenue). Sources, checked
 * 2026-12-12: CCAvenue's Merchant API Version 1.2 Implementation Guide (22 May 2018: API hosts, the request and
 * response parameters, orderStatusTracker and its order_status values, IP registration) and the integration kit's
 * Crypto.php (AES-128-CBC, the key is the MD5 of the working key, the IV is the bytes 0 to 15, hex text).
 *
 * The access code and working key belong to one URL registered in the CCAvenue dashboard, so staff register the
 * panel's own address and use that pair. The status API answers only from a server IP registered with CCAvenue.
 *
 * Nothing the browser says is believed. The return post (encResp) decrypts only with our working key, so a readable
 * one only names an attempt, found through the order id saved at start; it can be replayed, which only causes a
 * re-check. Settling asks orderStatusTracker for the order; the amount and currency come from that answer. Only
 * Successful and Shipped count as paid; every other state stays pending (CCAvenue lets the customer retry the same
 * order), so nothing is recorded and the attempt runs out like any other unpaid one.
 */
final class CcavenueGateway implements PaymentGateway, UntestedGateway
{
    private const TEST_HOST = 'https://test.ccavenue.com';

    private const LIVE_HOST = 'https://secure.ccavenue.com';

    private const TEST_API_HOST = 'https://apitest.ccavenue.com';

    private const LIVE_API_HOST = 'https://api.ccavenue.com';

    private const PAID = ['Successful', 'Shipped'];

    /**
     * @param  array<string, string>  $settings
     */
    public function __construct(private array $settings) {}

    public static function key(): string
    {
        return 'ccavenue';
    }

    public static function label(): string
    {
        return 'CCAvenue';
    }

    public static function currencies(): array
    {
        return ['INR'];
    }

    public static function settingFields(): array
    {
        return [
            EnvironmentField::make(__('Test uses the CCAvenue test server.')),
            new SettingField('merchant_id', __('Merchant ID'), maxLength: 50),
            new SettingField('access_code', __('Access code'), help: __('From Settings, then API Keys in CCAvenue, for the URL of this panel. Register the panel\'s address there first.'), maxLength: 100),
            new SettingField('working_key', __('Working key'), 'secret', help: __('The working key shown for the same URL. It encrypts the payment and opens the answers.'), maxLength: 100),
            // https only: the replies decide whether a payment counts as paid.
            new SettingField('host', __('CCAvenue payment address'), 'url', required: false, help: __('Leave it empty. Fill it in only if :gateway tells you (for example by email) that this address has changed: paste the new address here.', ['gateway' => 'CCAvenue']), maxLength: 200, rules: ['url:https']),
            new SettingField('api_host', __('CCAvenue status address'), 'url', required: false, help: __('Leave it empty. Fill it in only if :gateway tells you (for example by email) that this address has changed: paste the new address here.', ['gateway' => 'CCAvenue']), maxLength: 200, rules: ['url:https']),
        ];
    }

    public function start(OnlinePayment $payment, string $returnUrl): GatewayStart
    {
        if ($this->setting('merchant_id') === '' || $this->setting('access_code') === '' || $this->setting('working_key') === '') {
            throw new GatewayUnavailable('CCAvenue needs the merchant ID, access code and working key.');
        }

        $details = CustomerDetails::for($payment->account);
        $order = array_filter([
            'merchant_id' => $this->setting('merchant_id'),
            'order_id' => $payment->public_id,
            'currency' => 'INR',
            'amount' => GatewayAmount::twoDecimals((string) $payment->amount),
            'redirect_url' => $returnUrl,
            'cancel_url' => $returnUrl,
            'language' => 'EN',
            'billing_name' => $this->name($details->name),
            'billing_tel' => $details->nationalPhone() ?? '',
            'billing_email' => $details->email ?? '',
            'merchant_param1' => $payment->public_id,
        ], fn (string $value): bool => $value !== '');

        return GatewayStart::form($this->host().'/transaction/transaction.do?command=initiateTransaction', [
            'encRequest' => self::encrypt(http_build_query($order), $this->setting('working_key')),
            'access_code' => $this->setting('access_code'),
        ], $payment->public_id);
    }

    /**
     * Pending whenever CCAvenue cannot be reached, refuses the call or does not report the order as paid.
     */
    public function status(OnlinePayment $payment): GatewayResult
    {
        $orderNo = $payment->gateway_order_id;

        if ($orderNo === null || $orderNo === '' || $this->setting('working_key') === '') {
            return new GatewayResult(GatewayStatus::Pending);
        }

        $answer = $this->orderStatus($orderNo);

        if ($answer === null) {
            return new GatewayResult(GatewayStatus::Pending);
        }

        $state = is_string($answer['order_status'] ?? null) ? $answer['order_status'] : null;
        $raw = $this->safeRaw($answer);
        $callStatus = $answer['status'] ?? null;

        if (! is_scalar($callStatus) || (string) $callStatus !== '0' || ($answer['order_no'] ?? null) !== $orderNo || ! in_array($state, self::PAID, true)) {
            return new GatewayResult(GatewayStatus::Pending, providerStatus: $state, raw: $raw);
        }

        $amount = $answer['order_amt'] ?? null;
        $currency = $answer['order_currncy'] ?? null;

        try {
            $converted = match (true) {
                is_string($amount), is_int($amount) => GatewayAmount::twoDecimals((string) $amount),
                is_float($amount) => GatewayAmount::twoDecimals((string) json_encode($amount)),
                default => null,
            };
        } catch (GatewayUnavailable) {
            $converted = null;
        }

        if ($converted === null || ! is_string($currency) || $currency === '') {
            return new GatewayResult(GatewayStatus::Pending, providerStatus: $state, raw: $raw);
        }

        $reference = $answer['reference_no'] ?? null;

        return new GatewayResult(
            status: GatewayStatus::Paid,
            amount: $converted,
            txnId: is_scalar($reference) && (string) $reference !== '' ? (string) $reference : null,
            providerStatus: $state,
            raw: $raw,
            currency: $currency,
        );
    }

    /**
     * Only names an attempt. A POST (the return or the cancel) must carry an encResp that opens with our working key
     * and names an order id saved on an attempt of this gateway. A plain GET (a customer who came back without a
     * post) is looked up by our own `attempt` parameter so it can be re-checked.
     */
    public function verify(Request $request): ?string
    {
        if (! $request->isMethod('POST')) {
            $attempt = $request->query('attempt');

            return is_string($attempt) && $attempt !== '' && OnlinePayment::query()->where('public_id', $attempt)->where('gateway', self::key())->exists() ? $attempt : null;
        }

        $encrypted = $request->input('encResp');

        if (! is_string($encrypted) || $this->setting('working_key') === '') {
            return null;
        }

        $plain = self::decrypt($encrypted, $this->setting('working_key'));

        if ($plain === null) {
            return null;
        }

        parse_str($plain, $fields);
        $orderId = $fields['order_id'] ?? null;

        if (! is_string($orderId) || $orderId === '') {
            return null;
        }

        $found = OnlinePayment::query()->where('gateway_order_id', $orderId)->where('gateway', self::key())->value('public_id');

        return is_string($found) ? $found : null;
    }

    /**
     * CCAvenue's encryption: AES-128-CBC with the MD5 of the working key and a fixed IV, as lowercase hex.
     */
    public static function encrypt(string $plain, string $workingKey): string
    {
        return bin2hex((string) openssl_encrypt($plain, 'AES-128-CBC', md5($workingKey, true), OPENSSL_RAW_DATA, self::iv()));
    }

    /**
     * The opposite of encrypt(), or null when the text is not hex or does not open with this key.
     */
    public static function decrypt(string $hex, string $workingKey): ?string
    {
        $hex = trim($hex);

        if ($hex === '' || strlen($hex) % 32 !== 0 || ! ctype_xdigit($hex)) {
            return null;
        }

        $plain = openssl_decrypt((string) hex2bin($hex), 'AES-128-CBC', md5($workingKey, true), OPENSSL_RAW_DATA, self::iv());

        return $plain === false ? null : $plain;
    }

    private static function iv(): string
    {
        return implode('', array_map('chr', range(0, 15)));
    }

    /**
     * The decrypted orderStatusTracker answer, or null when the call failed, was refused or does not decrypt.
     *
     * @return ?array<string, mixed>
     */
    private function orderStatus(string $orderNo): ?array
    {
        try {
            $response = Http::asForm()->timeout(20)->post($this->apiHost().'/apis/servlet/DoWebTrans', [
                'enc_request' => self::encrypt((string) json_encode(['order_no' => $orderNo]), $this->setting('working_key')),
                'access_code' => $this->setting('access_code'),
                'command' => 'orderStatusTracker',
                'request_type' => 'JSON',
                'response_type' => 'JSON',
                'version' => '1.2',
            ]);
        } catch (ConnectionException|HttpClientException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        // The answer is form encoded: status=0&enc_response=... (status 1 carries a plain error in enc_response).
        parse_str(trim($response->body()), $outer);

        if (($outer['status'] ?? null) !== '0' || ! is_string($outer['enc_response'] ?? null)) {
            return null;
        }

        $plain = self::decrypt($outer['enc_response'], $this->setting('working_key'));
        $decoded = $plain === null ? null : json_decode($plain, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Letters, digits and the punctuation CCAvenue takes in a name, at most 60 characters.
     */
    private function name(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N} .\'_-]+/u', ' ', $name))), 0, 60);
    }

    /**
     * What is kept on the attempt: ids, states and the amount, never the card, bank or customer details.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function safeRaw(array $answer): array
    {
        return array_intersect_key($answer, array_flip(['reference_no', 'order_no', 'order_status', 'order_amt', 'order_currncy', 'order_status_date_time',
            'order_option_type', 'order_bank_response', 'error_code', 'error_desc']));
    }

    private function host(): string
    {
        $host = rtrim($this->setting('host'), '/');

        if ($host !== '') {
            return $host;
        }

        return $this->setting('environment') === 'live' ? self::LIVE_HOST : self::TEST_HOST;
    }

    private function apiHost(): string
    {
        $host = rtrim($this->setting('api_host'), '/');

        if ($host !== '') {
            return $host;
        }

        return $this->setting('environment') === 'live' ? self::LIVE_API_HOST : self::TEST_API_HOST;
    }

    private function setting(string $name): string
    {
        return trim($this->settings[$name] ?? '');
    }
}
