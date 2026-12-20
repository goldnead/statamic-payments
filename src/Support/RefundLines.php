<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundLines
{
    /** @return array<int, array{name:string, quantity:int, amount_cent:int}> */
    public function available(Payment $payment): array
    {
        $items = [];
        foreach ($payment->items as $item) {
            $items[$item->id] = [
                'name' => $item->name,
                'quantity' => $item->quantity,
                'amount_cent' => $item->lineTotalCent() - $item->discount_cent,
            ];
        }

        $bookings = DB::table('payment_refunds')->where('payment_id', $payment->id)
            ->whereNull('reversed_at')->whereNotNull('lines')->pluck('lines');
        $allocated = 0;
        foreach ($bookings as $json) {
            foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $line) {
                $allocated += $line['amount_cent'];
                $id = $line['payment_item_id'];
                if (isset($items[$id])) {
                    $items[$id]['quantity'] -= $line['quantity'];
                    $items[$id]['amount_cent'] -= $line['amount_cent'];
                }
            }
        }

        // A dashboard refund could have consumed any of the remaining units.
        if ($allocated !== (int) $payment->refunded_cent) {
            return [];
        }

        return array_filter($items, fn ($item) => $item['quantity'] > 0 && $item['amount_cent'] > 0);
    }

    /** @return list<array{payment_item_id:int,quantity:int,amount_cent:int}> */
    public function quote(Payment $payment, array $selection): array
    {
        $items = $this->available($payment);
        $lines = [];
        foreach ($selection as $row) {
            if (! is_array($row) || ! isset($row['payment_item_id'], $row['quantity'])) {
                $this->invalid();
            }
            $id = (int) $row['payment_item_id'];
            $quantity = (int) $row['quantity'];
            $item = $items[$id] ?? null;
            if (! $item || $quantity < 1 || $quantity > $item['quantity']) {
                $this->invalid();
            }
            unset($items[$id]);

            // Allocate any indivisible discount cents to the last units.
            $amount = intdiv($item['amount_cent'] * $quantity, $item['quantity']);
            if ($amount <= 0) {
                $this->invalid();
            }
            $lines[] = ['payment_item_id' => $id, 'quantity' => $quantity, 'amount_cent' => $amount];
        }

        if (! $lines || array_sum(array_column($lines, 'amount_cent')) > $payment->amount_cent - $payment->refunded_cent) {
            $this->invalid();
        }

        return $lines;
    }

    public function invalid(): never
    {
        throw ValidationException::withMessages(['lines' => __('statamic-payments::messages.refund_invalid')]);
    }
}
