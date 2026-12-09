<?php

namespace App\Billing;

/**
 * Money staff returned to the customer: how, how much (the amount staff saw and confirmed) and an optional reference.
 */
final readonly class RefundInput
{
    public function __construct(
        public int $methodId,
        public string $amount,
        public ?string $reference,
    ) {}
}
