<?php

namespace Goldnead\StatamicPayments\Contracts;

use Goldnead\StatamicPayments\Models\Payment;

/** Use the payment's database transaction. Key all operations by payment ID. */
interface HoldsStock
{
    /**
     * Atomically reserve every line or return false without reserving any.
     *
     * @param  list<array{handle:string, quantity:int}>  $lines
     */
    public function hold(Payment $payment, array $lines): bool;

    /** Idempotent. Never undo a sale. */
    public function release(Payment $payment): void;

    /** True for a new or existing sale, false if the hold is unavailable. */
    public function commit(Payment $payment): bool;
}
