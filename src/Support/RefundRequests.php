<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Contracts\RefundGateway;
use Goldnead\StatamicPayments\Contracts\RefundHistory;
use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mollie\Api\Exceptions\ApiException;
use Throwable;

class RefundRequests
{
    public function __construct(private RefundLines $allocation, private Gateways $gateways) {}

    public function ownsPayment(Payment $payment): bool
    {
        $owner = (int) $payment->brand_id;

        return Brands::mode() === Brands::SINGLE || ($owner > 0 && Brands::readerId() === $owner);
    }

    public function enabled(Payment $payment): bool
    {
        return $payment->isPaid() && ! $payment->charged_back_at && $payment->hasProviderId()
            && $payment->amount_cent > $payment->refunded_cent
            && (($this->isMollie($payment->provider) && str_starts_with($payment->provider_id, 'tr_'))
                || ($payment->provider === 'stripe' && Str::startsWith($payment->provider_id, ['cs_', 'pi_', 'ch_', 'in_'])));
    }

    /** Also a host's own adapter for Mollie accounts that are not this site's, under its own handle. */
    private function isMollie(?string $provider): bool
    {
        return $provider === 'mollie'
            || ($this->gateways->has($provider) && $this->gateways->resolve($provider) instanceof MollieGateway);
    }

    public function pending(Payment $payment): bool
    {
        return DB::table('payment_refund_requests')->where('payment_id', $payment->id)
            ->where(fn ($query) => $query->whereNotNull('reference')->orWhere('created_at', '>=', now()->subMinutes(15)))
            ->exists();
    }

    public function preview(Payment $payment, array $selection): array
    {
        $lines = $this->allocation->quote($payment, $selection);
        $amount = array_sum(array_column($lines, 'amount_cent'));
        $token = (string) Str::uuid();
        $target = $this->gateway($payment)->refundTarget($payment->provider_id);
        session()->put("payments.refund.$payment->id", [
            'token' => $token,
            'target' => $target,
            'lines' => $lines,
            'amount_cent' => $amount,
            'provider_id' => $payment->provider_id,
            'brand_id' => (int) $payment->brand_id,
            'currency' => $payment->currency,
            'refunded' => (int) $payment->refunded_cent,
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return ['token' => $token, 'amount' => Money::format($amount, $payment->currency)];
    }

    public function confirm(Payment $payment, string $token): void
    {
        $quote = session()->get("payments.refund.$payment->id");
        abort_unless($quote && $quote['token'] === $token && $quote['expires'] >= now()->timestamp, 409);

        $gateway = $this->gateway($payment);
        abort_unless($gateway instanceof RefundHistory, 422);
        try {
            $history = $gateway->refundsFor($quote['target'], true);
        } catch (Throwable $e) {
            report($e);
            abort(502, __('statamic-payments::messages.refund_check'));
        }

        // What the provider hears as "this very refund". A retry of an
        // unanswered request keeps the key of the first try.
        $key = $token;
        try {
            DB::transaction(function () use ($payment, $quote, $token, &$key, $history) {
                $fresh = Payment::query()->lockForUpdate()->findOrFail($payment->id);
                abort_unless($this->ownsPayment($fresh) && (int) $fresh->brand_id === $quote['brand_id']
                    && $this->enabled($fresh) && $fresh->provider_id === $quote['provider_id']
                    && $fresh->currency === $quote['currency'] && (int) $fresh->refunded_cent === $quote['refunded']
                    && $this->allocation->quote($fresh, $quote['lines']) === $quote['lines'], 409);

                // Dashboard movements have no allocation. Even a small difference
                // could consume precisely the item being confirmed.
                $known = DB::table('payment_refunds')->where('payment_id', $fresh->id)
                    ->whereNull('reversed_at')->pluck('amount_cent', 'reference');
                foreach ($history as $refund) {
                    if ($refund['failed'] ?? false) {
                        continue;
                    }
                    abort_if(($refund['pending'] ?? false) || (int) $known->pull($refund['id']) !== $refund['amount'], 409);
                }
                abort_unless($known->isEmpty(), 409);

                $stale = DB::table('payment_refund_requests')->where('payment_id', $fresh->id)
                    ->whereNull('reference')->where('created_at', '<', now()->subMinutes(15));
                $open = (clone $stale)->first();
                if ($open && (int) $open->amount_cent === $quote['amount_cent'] && json_decode($open->lines, true) == $quote['lines']) {
                    $key = $open->token;
                    $stale->update(['created_at' => now()]);

                    return;
                }
                $stale->delete();
                DB::table('payment_refund_requests')->insert([
                    'payment_id' => $payment->id,
                    'token' => $token,
                    'amount_cent' => $quote['amount_cent'],
                    'lines' => json_encode($quote['lines'], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409);
        }

        session()->forget("payments.refund.$payment->id");
        // A timeout may mean the provider already accepted the transfer.
        // Leave the reservation in place until the outcome is known.
        try {
            $result = $gateway->refund($quote['target'], $quote['amount_cent'], $payment->currency, $key);
        } catch (Throwable $e) {
            if (($e instanceof RefundRejected || $e instanceof ApiException)
                && $e->getCode() >= 400 && $e->getCode() < 500 && ! in_array($e->getCode(), [408, 409], true)) {
                DB::table('payment_refund_requests')->where('token', $key)->whereNull('reference')->delete();
            }
            report($e);
            abort(502, __('statamic-payments::messages.refund_check'));
        }

        DB::table('payment_refund_requests')->where('token', $key)->update(['reference' => $result['reference']]);
        if ($result['completed']) {
            app(Refunds::class)->record($payment, $quote['amount_cent'], $result['reference']);
        }
    }

    private function gateway(Payment $payment): RefundGateway
    {
        $gateway = $this->gateways->for($payment);
        abort_unless($gateway instanceof RefundGateway, 422);

        return $gateway;
    }
}
