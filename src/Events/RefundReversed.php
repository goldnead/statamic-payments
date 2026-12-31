<?php

namespace Goldnead\StatamicPayments\Events;

use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;

class RefundReversed
{
    use Dispatchable;

    public function __construct(
        public readonly Payment $payment,
        public readonly string $reference,
        public readonly int $amountCent,
        public readonly ?array $lines = null,
        public readonly ?int $refundId = null,
    ) {}
}
