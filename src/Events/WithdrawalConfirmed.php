<?php

namespace Goldnead\StatamicPayments\Events;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Withdrawal;
use Illuminate\Foundation\Events\Dispatchable;

class WithdrawalConfirmed
{
    use Dispatchable;

    public function __construct(
        public readonly Withdrawal $withdrawal,
        public readonly ?Payment $payment,
    ) {}
}
