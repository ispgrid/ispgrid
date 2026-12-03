<?php

namespace App\Notifications\Triggers;

use App\Models\Account;
use App\Models\Recharge;
use App\Notifications\Contracts\PaymentTrigger;
use App\Notifications\Contracts\Trigger;
use App\Notifications\PaymentNotice;
use App\Notifications\Placeholders;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Fired when staff record a payment with the Record payment dialog. Not for a payment taken with a recharge (the
 * recharge message covers it) or an online payment (Online payment received).
 */
final class PaymentRecorded implements PaymentTrigger, Trigger
{
    public static function key(): string
    {
        return 'payment_recorded';
    }

    public static function label(): string
    {
        return __('Payment recorded');
    }

    public static function settingFields(): array
    {
        return [];
    }

    public static function placeholders(): array
    {
        return [...Placeholders::COMMON, ...Placeholders::PAYMENT];
    }

    public static function scheduled(): bool
    {
        return false;
    }

    public static function summary(array $settings): string
    {
        return __('When staff record a payment');
    }

    public function due(array $settings, CarbonImmutable $now): Builder
    {
        return Account::query()->whereRaw('1 = 0');
    }

    public function onceKey(int $ruleId, Account $account, ?Recharge $recharge): string
    {
        return "rule:{$ruleId}:account:{$account->id}:payment";
    }

    public function paymentOnceKey(int $ruleId, Account $account, PaymentNotice $payment): string
    {
        return "rule:{$ruleId}:payment:{$payment->key}";
    }
}
