<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Events\StockUnavailableAfterPayment;
use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class Stock
{
    /** @param list<array<string, mixed>> $lines */
    public static function required(array $lines): bool
    {
        return app()->bound(HoldsStock::class) && collect($lines)->contains(
            fn (array $line) => $line['requires_shipping'] && ($line['setup_fee'] ?? false) !== true
        );
    }

    /** @param list<array<string, mixed>> $lines */
    public static function hold(Payment $payment, array $lines, ?Payment $original): void
    {
        if (! app()->bound(HoldsStock::class)) {
            return;
        }

        $goods = [];
        foreach ($lines as $line) {
            if ($line['requires_shipping'] && ($line['setup_fee'] ?? false) !== true) {
                foreach ($line['physical_handles'] as $handle) {
                    $goods[] = ['handle' => $handle, 'quantity' => $line['quantity']];
                }
            }
        }

        if ($goods === []) {
            return;
        }

        // Transfer an active hold inside the same transaction, even for the last unit.
        if ($original !== null) {
            self::releaseChain($original);
        }

        if (! app(HoldsStock::class)->hold($payment, $goods)) {
            throw new InsufficientStock;
        }

        $payment->forceFill(['stock_status' => 'held'])->save();
    }

    private static function releaseChain(Payment $original): void
    {
        $root = $original;
        $parents = [];
        while (($parent = $root->meta['resumed_from'] ?? null) && ! isset($parents[$parent])) {
            $parents[$parent] = true;
            $root = Payment::find($parent) ?? $root;
        }

        foreach (Payment::query()->whereKey([$root->id, ...self::descendants($root)])
            ->where('stock_status', 'held')->get() as $held) {
            self::release($held);
        }
    }

    /** @return list<int> */
    public static function descendants(Payment $payment): array
    {
        $ids = [$payment->id];
        $seen = $ids;
        while ($ids !== []) {
            $ids = Payment::query()->whereIn('meta->resumed_from', $ids)
                ->whereNotIn('id', $seen)->pluck('id')->all();
            $seen = array_merge($seen, $ids);
        }

        return array_slice($seen, 1);
    }

    public static function release(Payment $payment): void
    {
        if ($payment->stock_status !== 'held') {
            return;
        }

        DB::transaction(function () use ($payment) {
            $claimed = Payment::query()->whereKey($payment->id)
                ->where('stock_status', 'held')->where('status', '!=', Payment::STATUS_PAID)
                ->whereNull('meta->stock_commit_pending')->whereNull('fulfilled_at')->whereNull('paid_at')
                ->update(['stock_status' => 'released', 'checkout_key' => null]);

            if ($claimed) {
                app(HoldsStock::class)->release($payment);
            }
        });
    }

    public static function sweep(Carbon $now): void
    {
        if (! app()->bound(HoldsStock::class)) {
            return;
        }

        $days = max(1, (int) config('statamic-payments.stock.hold_days', 3));
        Payment::query()->where('stock_status', 'held')
            ->whereNull('paid_at')->whereNull('fulfilled_at')
            ->where('created_at', '<=', $now->copy()->subDays($days))
            ->eachById(function (Payment $payment) {
                try {
                    self::release($payment);
                } catch (Throwable $error) {
                    Log::error('statamic-payments: stock release failed.', [
                        'payment_id' => $payment->id,
                        'exception' => $error::class,
                    ]);
                }
            });
    }

    /** Called only by the winner of the fulfilment claim. */
    public static function commit(Payment $payment): void
    {
        if ($payment->meta['stock_event_pending'] ?? false) {
            self::announceUnavailable($payment);

            return;
        }

        if (! in_array($payment->stock_status, ['held', 'released'], true)) {
            return;
        }

        DB::transaction(function () use ($payment) {
            $meta = (array) $payment->meta;
            unset($meta['stock_commit_pending']);
            if ($payment->stock_status === 'held' && app(HoldsStock::class)->commit($payment)) {
                $payment->forceFill(['stock_status' => 'committed', 'meta' => $meta])->save();

                return;
            }

            $payment->forceFill([
                'stock_status' => 'unavailable',
                'meta' => ['stock_unavailable' => true, 'stock_event_pending' => true] + $meta,
            ])->save();
        });

        if ($payment->stock_status === 'unavailable') {
            self::announceUnavailable($payment);
        }
    }

    private static function announceUnavailable(Payment $payment): void
    {
        StockUnavailableAfterPayment::dispatch($payment);
        $payment->refresh();
        $meta = (array) $payment->meta;
        unset($meta['stock_event_pending']);
        $payment->forceFill(['meta' => $meta])->save();
    }
}
