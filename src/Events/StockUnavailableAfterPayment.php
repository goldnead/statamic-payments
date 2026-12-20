<?php

namespace Goldnead\StatamicPayments\Events;

use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;

class StockUnavailableAfterPayment
{
    use Dispatchable;

    public function __construct(public readonly Payment $payment) {}
}
