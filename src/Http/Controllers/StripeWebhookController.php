<?php

namespace Goldnead\StatamicPayments\Http\Controllers;

use Goldnead\StatamicPayments\Gateways\StripeGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stripe's webhook, which is not Mollie's.
 *
 * Its own endpoint rather than a branch inside the existing one, for three
 * reasons that are all the same reason — the two providers agree on nothing:
 *
 * 1. **Mollie posts an id; Stripe posts an event.** Mollie's body is not worth
 *    reading, so it needs no signature: the status is fetched afterwards and a
 *    forged call can only ask this site to re-check a payment. Stripe's body
 *    carries a refund amount and an event type that decide what happens, so it
 *    is signed, and an unsigned body here is refused before it is parsed.
 * 2. **Stripe redelivers until it gets a 2xx.** Mollie's redelivery is harmless
 *    because fulfilment is claimed on the payment row. Refunds have
 *    unique movement references, so their event ids can be saved last.
 * 3. **The provider is known from the URL.** That is the whole of the gateway
 *    resolution fix at this end: a Stripe delivery is handled by the Stripe
 *    adapter, so `Fulfilment` scopes its lookups to `provider = 'stripe'` and a
 *    Stripe id can never match a Mollie row, or the other way round.
 *
 * Still 200 for anything that is genuinely Stripe's, whatever the outcome. A
 * non-2xx makes Stripe retry, and there is nothing to retry when the answer is
 * "that payment is not paid". The exception is a listener that throws: that
 * *should* be retried, so the event claim is released and the exception is left
 * to reach the error handler.
 */
class StripeWebhookController
{
    public function __invoke(Request $request, Gateways $gateways): JsonResponse
    {
        $secret = (string) config('statamic-payments.stripe.webhook_secret', '');
        $body = $request->getContent();

        // Before anything is parsed. A body this site cannot verify is not a
        // Stripe event, and reading a type or an amount out of it first would
        // be acting on a stranger's instructions.
        if (! StripeGateway::verifySignature($body, $request->header('Stripe-Signature'), $secret)) {
            // Says nothing about which half failed — a missing secret, a bad
            // signature and a stale timestamp look identical from outside.
            return response()->json(['message' => __('statamic-payments::messages.webhook_not_verified')], 400);
        }

        $event = json_decode($body, true);

        if (! is_array($event)) {
            return response()->json(['message' => __('statamic-payments::messages.webhook_not_verified')], 400);
        }

        $id = $event['id'] ?? null;
        $type = is_string($event['type'] ?? null) ? $event['type'] : null;

        if (! is_string($id) || $id === '' || strlen($id) > 191) {
            return response()->json(['message' => __('statamic-payments::messages.missing_payment_id')], 422);
        }

        // Refund movements have their own unique claims. A crash before
        // completion must leave this delivery retryable.
        $refund = in_array($type, ['charge.refunded', 'refund.updated', 'refund.failed'], true);
        if ($refund ? DB::table('payment_webhook_events')->where('provider', 'stripe')->where('event_id', $id)->exists()
            : ! $this->claim($id, $type)) {
            // Seen before. Answered exactly like a fresh one so a redelivery
            // cannot be told apart from a first delivery from outside.
            return response()->json(['received' => true]);
        }

        try {
            $this->act($gateways, $type, $event['data']['object'] ?? null);
            if ($refund) {
                $this->claim($id, $type);
            }
        } catch (ProviderUnavailable $e) {
            // Stripe could not be asked. The claim goes back and the answer is
            // 503, which is the one status that makes Stripe try again.
            //
            // A 200 here would be the most expensive bug this package could
            // have: the event id stays claimed, so the delivery never returns —
            // and neither does the Resend button, which sends the same id into
            // the same claim. The buyer paid and the order sits there.
            //
            // For refunds too: this run did not save the id, but a twin of the
            // same delivery may have, on the strength of a claim this run has
            // just given back. Working through it again changes nothing.
            $this->release($id);

            Log::warning('statamic-payments: Stripe could not be asked about this event; it was left for redelivery.', [
                'event' => $id,
                'type' => $type,
                'exception' => $e->getMessage(),
            ]);

            return response()->json(['received' => false], 503);
        } catch (Throwable $e) {
            // The claim is released, not held. Holding it would be "at most
            // once", whose failure mode is a buyer who paid and got nothing,
            // silently, for ever.
            $this->release($id);

            throw $e;
        }

        return response()->json(['received' => true]);
    }

    /**
     * Take this event's id, or find it is already taken.
     *
     * The insert *is* the claim. Asking first and inserting afterwards loses to
     * a second delivery that asks before the first has written, which is what
     * two redeliveries milliseconds apart are.
     */
    protected function claim(string $eventId, ?string $type): bool
    {
        try {
            DB::table('payment_webhook_events')->insert([
                'provider' => 'stripe',
                'event_id' => $eventId,
                'event_type' => $type === null ? null : mb_substr($type, 0, 191),
                'created_at' => now(),
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    protected function release(string $eventId): void
    {
        DB::table('payment_webhook_events')
            ->where('provider', 'stripe')
            ->where('event_id', $eventId)
            ->delete();
    }

    /**
     * What this event means, in this package's terms.
     *
     * Only the object's **id** is taken from the event. Everything that decides
     * an outcome is fetched from Stripe afterwards, exactly as on the Mollie
     * side — a signature proves who sent a body, not that the body still
     * describes the world.
     */
    protected function act(Gateways $gateways, ?string $type, mixed $object): void
    {
        if (! is_array($object)) {
            // Loud, like everything else on this path. A verified Stripe event
            // whose object this package could not read is answered 200 and
            // never retried, so without a line here it leaves no trace at all.
            Log::warning('statamic-payments: a verified Stripe event carried no object to act on.', ['type' => $type]);

            return;
        }

        $gateway = $gateways->resolve('stripe');

        if (! $gateway instanceof StripeGateway) {
            // A host has pointed the `stripe` handle at something that is not
            // this adapter. Refused rather than half-run: this endpoint reads
            // Stripe's own event shapes and needs the two lookups only this
            // class has, so carrying on would mean acting on a body with a
            // provider that cannot answer for it.
            Log::error('statamic-payments: the `stripe` handle resolves to something that is not the Stripe adapter; the delivery was not acted on.', [
                'resolved' => $gateway::class,
            ]);

            return;
        }

        // Which of these say "this charge failed" in so many words.
        //
        // It matters because Stripe's own object often does not. An invoice
        // whose charge failed stays `open` through the whole smart-retry
        // window and only becomes `uncollectible` afterwards, if the account is
        // set up that way — so a dunning sequence that waited for the status
        // would never start on Stripe at all.
        //
        // The event type is only ever allowed to make a **not paid** payment
        // count as failed. It cannot make anything paid; that still comes from
        // asking Stripe.
        $announcesFailure = in_array($type, [
            'checkout.session.async_payment_failed',
            'invoice.payment_failed',
            'payment_intent.payment_failed',
        ], true);

        match ($type) {
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
            'checkout.session.expired',
            'invoice.paid',
            'invoice.payment_succeeded',
            'invoice.payment_failed',
            'payment_intent.succeeded',
            'payment_intent.payment_failed' => $this->fulfil($gateway, $object, $announcesFailure),

            'charge.refunded' => $this->refund($gateway, $object),
            'refund.updated', 'refund.failed' => $this->refundChanged($gateway, $object),

            // The bank taking money back. `created` and not `closed`: a dispute
            // that has been opened has already removed the money, and waiting
            // for the outcome would leave the buyer with their access and the
            // seller with neither the goods nor the payment for weeks. If the
            // dispute is later won, restoring access is a human decision — the
            // same line this package holds on cancelling an invoice.
            'charge.dispute.created' => $this->chargeback($gateway, $object),

            // Everything else Stripe sends, and it sends a lot. Ignored on
            // purpose and answered 200, so Stripe stops retrying something this
            // package was never going to act on.
            default => null,
        };
    }

    /** @param  array<string, mixed>  $object */
    protected function fulfil(StripeGateway $gateway, array $object, bool $announcedFailure = false): void
    {
        $id = $object['id'] ?? null;

        if (! is_string($id) || $id === '') {
            Log::warning('statamic-payments: a Stripe event named no object id; nothing was fulfilled.', [
                'object' => $object['object'] ?? null,
            ]);

            return;
        }

        // A PaymentIntent that belongs to no row of ours is the twin of a
        // checkout this endpoint already handles.
        //
        // Stripe fires `payment_intent.succeeded` alongside
        // `checkout.session.completed` for the very same purchase. The row was
        // stamped with the session id (`cs_`), so the intent (`pi_`) matches
        // nothing — and `Fulfilment` would then log "webhook for an unknown
        // payment id", which is this package's only alarm for a buyer who paid
        // into thin air. Firing it on every single sale is worse than not
        // having it: an alarm that always rings is an alarm nobody reads.
        //
        // Follow-up charges are the case where a `pi_` really is the row's own
        // id (`FollowUp::accept()` stores what `chargeAgain()` returned), and
        // those still go through. The check is on the row, not on the event.
        if (str_starts_with($id, 'pi_') && ! $this->hasRow($gateway, $id)) {
            return;
        }

        // Built with the Stripe adapter rather than the container's default.
        // This is what stops a Stripe delivery from being looked up among
        // Mollie's rows: `Fulfilment` scopes every query to the gateway's own
        // handle, and this one says `stripe`.
        app()->makeWith(Fulfilment::class, ['gateway' => $gateway])->handle($id, $announcedFailure);
    }

    /**
     * A dispute, which is not a refund.
     *
     * Stripe has its own event for it, so unlike Mollie nothing has to be
     * inferred from a payment's state. The dispute's own id (`dp_…`) is the
     * claim: `Chargebacks::record()` puts it in a unique index, so Stripe's
     * redeliveries — and it redelivers until it gets a 2xx — revoke access once
     * and fire the event once.
     *
     * Read from the event body rather than fetched back, and that is a
     * deliberate exception: the body is signed, a dispute has no "current
     * status" worth re-asking for at this moment, and the amount is the one
     * Stripe has already removed. The row it belongs to is still looked up the
     * hard way, scoped to this provider.
     *
     * @param  array<string, mixed>  $dispute
     */
    protected function chargeback(StripeGateway $gateway, array $dispute): void
    {
        $reference = $dispute['id'] ?? null;
        $intentId = is_string($dispute['payment_intent'] ?? null) && $dispute['payment_intent'] !== '' ? $dispute['payment_intent'] : null;
        $chargeId = is_string($dispute['charge'] ?? null) && $dispute['charge'] !== '' ? $dispute['charge'] : null;

        // Der Anspruch braucht die Widerspruchskennung, und gefunden werden muss
        // die Zeile ueber **eines** von beidem.
        //
        // `payment_intent` zu verlangen war falsch: in Stripes eigenem Schema
        // ist `charge` nicht nullbar und `payment_intent` ausdruecklich schon,
        // und ihr Beispiel-Widerspruch zeigt genau das — ein `ch_…` neben einem
        // `"payment_intent": null`. Ein Widerspruch zu einer Belastung ohne
        // PaymentIntent wurde damit protokolliert und weggeworfen: Geld weg,
        // Zugang bleibt. Und die Rechnungs-Ersatzsuche darunter, die es fuer
        // Abo-Raten gibt, war hinter derselben Wache unerreichbar.
        if (! is_string($reference) || $reference === '' || ($intentId === null && $chargeId === null)) {
            Log::warning('statamic-payments: a Stripe dispute arrived with neither a charge nor a payment intent; it could not be matched to an order.', [
                'dispute' => is_string($reference) ? $reference : null,
            ]);

            return;
        }

        // A subscription cycle's row carries the **invoice** id, not a session
        // and not the intent — so a dispute on a renewal would otherwise match
        // nothing at all. Asked of Stripe only when the cheaper lookups came up
        // empty.
        $payment = ($intentId === null ? null : $this->paymentFor($gateway, $intentId))
            ?? ($chargeId === null ? null : $this->paymentForInvoice($gateway, $chargeId));

        if (! $payment) {
            // Loud. Money left the account for an order this site cannot name,
            // and somebody still has whatever it bought.
            Log::warning('statamic-payments: Stripe reported a dispute for a charge this site has no payment for.', [
                'dispute' => $reference,
                'payment_intent' => $intentId,
            ]);

            return;
        }

        Brands::runFor($payment->brand_id, fn () => app(Chargebacks::class)->record(
            $payment,
            $reference,
            (int) ($dispute['amount'] ?? 0),
            is_string($dispute['reason'] ?? null) ? $dispute['reason'] : null,
        ));
    }

    /** The row for the invoice this charge paid, where it paid one. */
    protected function paymentForInvoice(StripeGateway $gateway, string $chargeId): ?Payment
    {
        $invoiceId = $gateway->invoiceForCharge($chargeId);

        if ($invoiceId === null) {
            return null;
        }

        return Payment::query()
            ->where('provider', $gateway->provider())
            ->where('provider_id', $invoiceId)
            ->first();
    }

    private function refundChanged(StripeGateway $gateway, array $object): void
    {
        if (! is_string($id = $object['id'] ?? null) || $id === '') {
            return;
        }
        // Events can arrive out of order. Always read the current outcome.
        $refund = $gateway->fetchRefund($id);
        if (($refund['id'] ?? null) !== $id || ! is_int($amount = $refund['amount'] ?? null) || $amount <= 0) {
            throw new ProviderUnavailable('statamic-payments: Stripe sent a refund that cannot be read.');
        }
        // A refund without a charge is a valid answer, just not about an order.
        if (! is_string($charge = $refund['charge'] ?? null)) {
            return;
        }
        $this->refund($gateway, ['id' => $charge, 'payment_intent' => $refund['payment_intent'] ?? null], $refund);
    }

    /** Whether this provider id is one this site actually stamped on a row. */
    protected function hasRow(StripeGateway $gateway, string $providerId): bool
    {
        return Payment::query()
            ->where('provider', $gateway->provider())
            ->where('provider_id', $providerId)
            ->exists();
    }

    /**
     * Money that went back.
     *
     * The amounts are read from Stripe, not from the event: a charge object in
     * a webhook body carries at most the first ten refunds and `amount_refunded`
     * is a running total, so booking that number would count the first refund
     * again on the second. Each refund is recorded under its own id, and
     * `Refunds::record()` ignores one it has already seen.
     *
     * @param  array<string, mixed>  $charge
     */
    protected function refund(StripeGateway $gateway, array $charge, ?array $changed = null): void
    {
        $chargeId = is_string($charge['id'] ?? null) && $charge['id'] !== '' ? $charge['id'] : null;
        $intentId = is_string($charge['payment_intent'] ?? null) && $charge['payment_intent'] !== '' ? $charge['payment_intent'] : null;

        if ($chargeId === null) {
            Log::warning('statamic-payments: a Stripe refund arrived on a charge with no id; it could not be matched to an order.');

            return;
        }

        $payment = Payment::query()->where('provider', $gateway->provider())->where('provider_id', $chargeId)->first()
            ?? ($intentId === null ? null : $this->paymentFor($gateway, $intentId))
            ?? $this->paymentForInvoice($gateway, $chargeId);

        if (! $payment) {
            // Loud, because the alternative is silence about money that left
            // the account for an order this site cannot name.
            Log::warning('statamic-payments: Stripe refunded a charge this site has no payment for.', [
                'charge' => $chargeId,
                'payment_intent' => $intentId,
            ]);

            return;
        }

        $refunds = app(Refunds::class);

        Brands::runFor($payment->brand_id, function () use ($gateway, $chargeId, $refunds, $payment, $changed) {
            if ($changed !== null) {
                $token = $changed['metadata']['payments_refund'] ?? null;
                $row = ['id' => $changed['id'], 'amount' => $changed['amount']];
                if (is_string($token)) {
                    $row['token'] = $token;
                }
                if (($changed['status'] ?? null) === 'succeeded') {
                    $refunds->fromProvider($payment, $row);
                } elseif (in_array($changed['status'] ?? null, ['failed', 'canceled'], true)) {
                    $refunds->releaseFailed($payment, $row);

                    if (! $this->awaitsFulfilment($payment)) {
                        return;
                    }

                    // The full refund held fulfilment back, and the event that
                    // reported the payment is used up: only this delivery can
                    // catch up.
                    //
                    // Decided on the row, not on whether this call reversed
                    // something. After an outage or a throwing listener the
                    // reversal is already stored and the redelivery still has
                    // to fulfil. A payment that is still open is left to its
                    // own event.
                    //
                    // Another refund may have succeeded with its event still on
                    // the way. Booked first, so the claim sees it. Asked for
                    // the whole list, because only that form refuses an entry
                    // it cannot read instead of skipping it.
                    foreach ($gateway->refundsFor($chargeId, true) as $refund) {
                        if (empty($refund['pending']) && empty($refund['failed'])) {
                            $refunds->fromProvider($payment, $refund);
                        }
                    }

                    app()->makeWith(Fulfilment::class, ['gateway' => $gateway])->onlyFulfil()->handle((string) $payment->provider_id);

                    // `handle()` stays quiet when Stripe does not say `paid` or
                    // does not know the id. Here that is no answer: the row
                    // says it was paid, and this event is the last one coming.
                    if ($this->awaitsFulfilment($payment)) {
                        throw new ProviderUnavailable('statamic-payments: the refund failed, but the payment could not be fulfilled.');
                    }
                } elseif (! in_array($changed['status'] ?? null, ['pending', 'requires_action'], true)) {
                    throw new ProviderUnavailable('statamic-payments: Stripe named no known status for this refund.');
                }

                return;
            }

            foreach ($gateway->refundsFor($chargeId) as $refund) {
                $refunds->fromProvider($payment, $refund);
            }
        });
    }

    /**
     * Paid, money still here, nothing delivered. Read from the row, not from the caller.
     *
     * @phpstan-impure
     */
    private function awaitsFulfilment(Payment $payment): bool
    {
        $fresh = $payment->fresh();

        return $fresh !== null && $fresh->isPaid() && ! $fresh->isFulfilled() && $fresh->charged_back_at === null
            && $fresh->refunded_cent < $fresh->amount_cent;
    }

    /**
     * The row a Stripe charge belongs to.
     *
     * A first payment was stamped with the Checkout Session id, a follow-up
     * with the PaymentIntent id. Both are tried, and both are scoped to
     * `provider = 'stripe'` — a Mollie row must never be reachable from here.
     */
    protected function paymentFor(StripeGateway $gateway, string $intentId): ?Payment
    {
        $candidates = array_filter([$gateway->sessionIdForIntent($intentId), $intentId]);

        return Payment::query()
            ->where('provider', $gateway->provider())
            ->whereIn('provider_id', $candidates)
            ->first();
    }
}
