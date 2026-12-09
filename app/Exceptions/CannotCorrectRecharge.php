<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Correct recharge was refused. $why says what stands in the way: 'not-latest' (a newer recharge exists, or this one
 * is cancelled or a plan switch), 'too-old' (recorded before cancelling was possible), 'advance-waiting' (an advance
 * renewal waits), 'first-login-started' (a first-login validity whose clock has started), 'refund-needed' (the
 * customer paid more than the corrected recharge costs and no refund was given) or 'refund-changed' (the refund
 * confirmed is not the amount due now).
 */
class CannotCorrectRecharge extends RuntimeException
{
    public function __construct(public readonly string $why)
    {
        parent::__construct("The recharge cannot be corrected: {$why}.");
    }
}
