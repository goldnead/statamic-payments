<?php

namespace Goldnead\StatamicPayments\Console\Commands;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CatchUpStock extends Command
{
    protected $signature = 'payments:stock-catch-up {--dry-run}';

    public function getDescription(): string
    {
        return __('statamic-payments::checkout.stock_catch_up');
    }

    public function handle(Fulfilment $fulfilment, PaymentGateway $gateway): int
    {
        $failed = false;
        $payments = Payment::query()->where('status', Payment::STATUS_PAID)
            ->whereNotNull('paid_at')->whereNull('fulfilled_at')
            ->where(fn ($query) => $query->where('meta->stock_commit_pending', true)
                ->orWhere('meta->stock_event_pending', true));

        foreach ($payments->lazyById() as $payment) {
            $this->line(__('statamic-payments::checkout.stock_pending', ['id' => $payment->id]));
            if ($this->option('dry-run')) {
                continue;
            }

            try {
                $result = match ($payment->provider) {
                    'free' => $fulfilment->fulfilFree($payment),
                    $gateway->provider() => $fulfilment->handle((string) $payment->provider_id),
                    default => null,
                };
                if ($result?->isFulfilled()) {
                    continue;
                }
            } catch (Throwable $error) {
                Log::error('statamic-payments: stock catch-up failed.', [
                    'payment_id' => $payment->id,
                    'exception' => $error::class,
                ]);
            }

            $this->error(__('statamic-payments::checkout.stock_failed', ['id' => $payment->id]));
            $failed = true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
