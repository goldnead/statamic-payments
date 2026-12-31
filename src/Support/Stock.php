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

    /** @param list<string> $handles */
    public static function holdCycle(Payment $payment, array $handles): void
    {
        // The provider initiated this charge. Refusing checkout is no longer an option.
        try {
            self::hold($payment, [[
                'requires_shipping' => $handles !== [],
                'physical_handles' => $handles,
                'quantity' => 1,
            ]], null);
        } catch (InsufficientStock) {
            self::unavailable($payment);
        }
    }

    private static function releaseChain(Payment $original): void
    {
        foreach (Payment::query()->whereKey(self::tree($original))
            ->where('stock_status', 'held')->get() as $held) {
            self::release($held);
        }
    }

    /** @return list<int> */
    private static function tree(Payment $original): array
    {
        $root = $original;
        $parents = [];
        while (($parent = $root->meta['resumed_from'] ?? null) && ! isset($parents[$parent])) {
            $parents[$parent] = true;
            $root = Payment::find($parent) ?? $root;
        }

        return [$root->id, ...self::descendants($root)];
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
        self::releaseIf($payment, fn ($query) => $query->where('status', '!=', Payment::STATUS_PAID)->whereNull('paid_at'));
    }

    private static function releaseIf(Payment $payment, \Closure $eligible): void
    {
        if ($payment->stock_status !== 'held') {
            return;
        }

        DB::transaction(function () use ($payment, $eligible) {
            $claimed = Payment::query()->whereKey($payment->id)
                ->where('stock_status', 'held')->whereNull('fulfilled_at')->where($eligible)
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
        $minutes = max(1, (int) config('statamic-payments.stock.orphan_minutes', 30));
        // Recheck the same conditions on UPDATE in case checkout finished during the sweep.
        $expired = fn ($query) => $query->where('created_at', '<=', $now->copy()->subDays($days))
            ->orWhere(fn ($orphan) => $orphan->where('status', Payment::STATUS_INITIATED)
                ->whereNull('paid_at')->whereNull('meta->checkout_url')
                ->where('created_at', '<', $now->copy()->subMinutes($minutes)));

        Payment::query()->where('stock_status', 'held')->whereNull('fulfilled_at')->where($expired)
            ->eachById(function (Payment $payment) use ($expired) {
                try {
                    self::releaseIf($payment, $expired);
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
        if (! in_array($payment->stock_status, ['held', 'released'], true)) {
            return;
        }

        if ($payment->stock_status === 'held' && app(HoldsStock::class)->commit($payment)) {
            $payment->forceFill(['stock_status' => 'committed'])->save();

            return;
        }

        self::unavailable($payment);
    }

    private static function unavailable(Payment $payment): void
    {
        $payment->forceFill([
            'stock_status' => 'unavailable',
            'meta' => ['stock_unavailable' => true, 'stock_event_pending' => true] + (array) $payment->meta,
        ])->save();
    }

    public static function announceUnavailable(Payment $payment): void
    {
        if (! ($payment->meta['stock_event_pending'] ?? false)) {
            return;
        }

        StockUnavailableAfterPayment::dispatch($payment);
        $payment->refresh();
        $meta = (array) $payment->meta;
        unset($meta['stock_event_pending']);
        $payment->forceFill(['meta' => $meta])->save();
    }
}
