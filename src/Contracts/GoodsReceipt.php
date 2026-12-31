<?php

namespace Goldnead\StatamicPayments\Contracts;

use DateTimeInterface;
use Goldnead\StatamicPayments\Models\Payment;

interface GoodsReceipt
{
    /** Null when the shop has no receipt date for this payment. */
    public function receivedAt(Payment $payment): ?DateTimeInterface;
}
