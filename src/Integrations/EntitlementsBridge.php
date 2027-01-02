<?php

namespace Goldnead\StatamicPayments\Integrations;

use Carbon\CarbonImmutable;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\PurchaseSubject;
use Goldnead\StatamicPayments\Support\Subscriptions;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The optional path from "paid" to "may have it".
 *
 * Off unless three things are true: the sibling is installed, the site turned
 * the bridge on, and the product says which entitlement it grants. That order
 * matters — a bridge that granted by default would hand out access on the first
 * site that installed both addons for unrelated reasons.
 *
 * Two rules learned elsewhere in this family and repeated here:
 *
 * 1. **`class_exists` on the class actually called**, not `interface_exists` on
 *    a contract the sibling may rename.
 * 2. **Never `method_exists()` on a Facade.** A Facade forwards through
 *    `__callStatic` and declares none of the methods it forwards, so the probe
 *    is always false. Ask the object behind it.
 */
class EntitlementsBridge
{
    use DetectsConcurrencyErrors;

    protected const FACADE = '\Goldnead\Entitlements\Facades\Entitlements';

    /** Die `source` jedes Zugangs, den diese Brücke schreibt. */
    public const SOURCE = 'statamic-payments';

    public function available(): bool
    {
        if (! config('statamic-payments.entitlements.enabled', false)) {
            return false;
        }

        $facade = self::FACADE;

        if (! class_exists($facade)) {
            return false;
        }

        try {
            $root = $facade::getFacadeRoot();
        } catch (Throwable) {
            return false;
        }

        return $root !== null && method_exists($root, 'grant');
    }

    /**
     * Grant what this payment bought, if the product says what that is.
     *
     * A failure here is logged, not thrown. The money is taken and the row says
     * so; an entitlements outage must not release the fulfilment claim and send
     * the whole webhook round again.
     *
     * One exception: the money went back in the meantime. See
     * {@see whileMoneyIsHere()}.
     *
     * @throws ProviderUnavailable
     */
    public function grantFor(Payment $payment): void
    {
        if (! $this->available()) {
            return;
        }

        // The difference an upgrade charges for the rest of a period. The access
        // it pays for was opened when the switch happened, up to the next
        // charge (`switchFor()`); a grant from here would add a second one,
        // open-ended, for the same product.
        if (is_array(data_get($payment->meta, 'subscription_change'))) {
            return;
        }

        // A cycle of an agreement this site knows. Its access is the
        // agreement's, renewed per cycle by `renewFor()`; a grant from here
        // wrote a second, open-ended access next to it, and a debit that
        // settled during a pause handed the paused access out for good
        // (Gauntlet 23.09.2026).
        $cycleOf = data_get($payment->meta, 'cycle_of.subscription_id');

        if (is_numeric($cycleOf) && Subscription::query()->whereKey((int) $cycleOf)->exists()) {
            return;
        }

        $subject = $this->subjectOfPayment($payment);

        if ($subject === null) {
            // Nothing to grant it to. Already logged loudly by the fulfilment.
            return;
        }

        if (! $this->whileMoneyIsHere($payment, fn () => $this->grantLines($payment, $subject))) {
            // Thrown, so the fulfilment claim goes back and the provider calls
            // again. That delivery finds the payment closed and ends quietly,
            // and if this refund fails later, the order can still be fulfilled.
            throw new ProviderUnavailable('statamic-payments: the payment was refunded or charged back while it was being fulfilled; no access was granted.');
        }
    }

    private function grantLines(Payment $payment, mixed $subject): void
    {
        // Every line, not just the primary one. An order bump the buyer ticked
        // and paid for is as bought as the thing they came for; granting only
        // the first would take money for the second and hand over nothing.
        foreach ($payment->items as $item) {
            if ($item->kind === PaymentItem::KIND_SHIPPING) {
                continue;
            }

            $frozen = is_array($item->meta) && array_key_exists('grants', $item->meta)
                ? (array) $item->meta['grants']
                : null;

            $this->grantLine($payment, $item->product, $subject, $frozen);
        }

        // A payment written before line items existed, or by something that
        // does not use the checkout, still has its handle on the payment.
        if ($payment->items->isEmpty()) {
            $this->grantLine($payment, $payment->product, $subject);
        }
    }

    /**
     * A cycle was charged. The access that goes with it runs one interval longer.
     *
     * Not a second `grant()`. That call refuses to widen an existing window on
     * purpose — a retry is not a renewal — so calling it once a month writes a
     * grant a month, and after a year the question "does this person have
     * access" has twelve answers. The sibling grew a `renew()` verb for exactly
     * this; if it is an older version without one, this stays quiet rather than
     * writing the wrong thing.
     *
     * The new end comes from the provider's own `next_payment_at` wherever it
     * has one. It knows when it will charge again; computing it here would mean
     * two clocks that drift. If it names no new one, nothing is renewed and the
     * payment keeps its note: the date still on the row is the day of this very
     * cycle, not the end of what it paid for.
     *
     * Never throws: the cycle is counted, and what follows (the coupon, the end
     * of a plan) must not wait for the access. What fails stays on the payment
     * as `meta.renewal_pending`, and `payments:agreement-catch-up` does it again.
     */
    public function renewFor(Subscription $subscription, Payment $payment): void
    {
        if ($this->tracksRenewals()) {
            $this->renewUntil($subscription, $payment, $subscription->next_payment_at ?? $this->endOfPause($subscription));
        }
    }

    /**
     * A cycle that settled after the agreement was cancelled. The provider names
     * no next date any more, so the period runs one interval from the money.
     */
    public function renewCancelled(Subscription $subscription, Payment $payment): void
    {
        if ($this->tracksRenewals()) {
            $this->renewUntil($subscription, $payment, $this->periodPaidBy($subscription, $payment));
        }
    }

    private function periodPaidBy(Subscription $subscription, Payment $payment): ?Carbon
    {
        $interval = trim((string) $subscription->interval);

        // Not after a switch: the interval on the row is the other product's.
        return $subscription->status === Subscription::STATUS_CANCELLED && $payment->product === $subscription->product
            && $payment->paid_at !== null && $interval !== ''
            ? Subscription::addInterval(Carbon::parse($payment->paid_at), $interval)
            : null;
    }

    /** Whether a paid cycle has an access to renew at all. */
    public function tracksRenewals(): bool
    {
        return $this->available() && $this->canRenew();
    }

    /**
     * Note that this payment still has an access to renew.
     *
     * Called in the transaction that counts the cycle, so a counted cycle
     * without its renewal cannot exist unnoticed, not even after a crash or a
     * lock that also stops the failure from being written down.
     *
     * @param  Carbon|null  $due  the next charge the row named before this cycle
     */
    public function expectRenewal(Payment $payment, ?Carbon $due = null): void
    {
        if ($this->tracksRenewals()) {
            $this->noteRenewal($payment, array_filter([
                'since' => Carbon::now()->toIso8601String(),
                'due' => $due?->toIso8601String(),
            ]));
        }
    }

    /**
     * Renew what `meta.renewal_pending` says is still open. Nothing else: no
     * count, no event of this package.
     *
     * @return bool false if it is still open
     */
    public function catchUpRenewal(Payment $payment): bool
    {
        $payment = $payment->fresh() ?? $payment;
        $marker = data_get($payment->meta, 'renewal_pending');

        if (! is_array($marker)) {
            return true;
        }

        $subscription = Subscription::query()->find($payment->subscription_id);

        if (! $subscription instanceof Subscription || ! $this->tracksRenewals()) {
            Log::error('statamic-payments: a renewal is open and cannot be caught up; the agreement is gone or entitlements is switched off.', [
                'payment_id' => $payment->getKey(),
            ]);

            return false;
        }

        $since = Carbon::parse($marker['since'] ?? $payment->paid_at ?? $payment->created_at);

        // The end as it was when the cycle was paid; the agreement has moved on
        // since. Without one the provider is asked again, and never a guess.
        $bis = $this->newEnd($payment, is_string($marker['until'] ?? null) ? Carbon::parse($marker['until']) : null)
            ?? $this->newEnd($payment, $this->endOfPause($subscription))
            ?? $this->endFromProvider($subscription, $payment)
            ?? $this->periodPaidBy($subscription, $payment);

        // Asking takes time. What happened to the agreement meanwhile counts.
        $subscription = $subscription->fresh() ?? $subscription;

        // Paused after this cycle, and the pause ended the access at once. On
        // time the renewal came first and the pause then closed it. `paused_at`
        // stands until it resumes, a cancellation in between included.
        if ($subscription->paused_at?->greaterThanOrEqualTo($since)
            && config('statamic-payments.pause.access', 'period_end') === 'immediate'
            && ! $this->isPaidForGood($subscription)) {
            Log::info('statamic-payments: an open renewal is settled without renewing; the agreement was paused since and its access ended with the pause.', [
                'subscription_id' => $subscription->getKey(),
                'payment_id' => $payment->getKey(),
            ]);
            $this->noteRenewal($payment, null);

            return true;
        }

        return $this->renewUntil($subscription, $payment, $bis, $since);
    }

    /** `$bis` if it can be the end of what this payment paid for: after the day it was paid. */
    private function newEnd(Payment $payment, ?Carbon $bis): ?Carbon
    {
        return $payment->paid_at !== null && $bis?->lessThanOrEqualTo($payment->paid_at) ? null : $bis;
    }

    /**
     * The end the provider names today, if it can still be the one of this cycle.
     *
     * Not after a switch, the date is the other product's then. And not once it
     * has charged again: that date lies more than an interval after this payment.
     */
    private function endFromProvider(Subscription $subscription, Payment $payment): ?Carbon
    {
        if ($payment->product !== $subscription->product) {
            return null;
        }

        $bis = $this->newEnd($payment, app(Subscriptions::class)->nextDateFromProvider($subscription));

        return $bis?->lessThanOrEqualTo($this->latestEnd($subscription, $payment)) ? $bis : null;
    }

    /**
     * The latest day one cycle can have paid for. A limit to check dates
     * against, never a date to write down.
     */
    private function latestEnd(Subscription $subscription, Payment $payment): Carbon
    {
        $interval = (string) $subscription->interval;
        $latest = Subscription::addInterval(Carbon::parse($payment->paid_at ?? $payment->created_at), $interval);

        // From the 28th of February a month runs to the 31st of March.
        return preg_match('/month|year/i', $interval) ? $latest->addDays(3) : $latest;
    }

    /**
     * During a pause there is no next charge; a debit that settled then paid up
     * to the day the pause will resume on.
     */
    private function endOfPause(Subscription $subscription): ?Carbon
    {
        $bis = data_get($subscription->meta, 'pause.next_payment_at');

        return $subscription->isPaused() && is_string($bis) ? Carbon::parse($bis) : null;
    }

    /** @return bool false if it failed and is noted as open */
    private function renewUntil(Subscription $subscription, Payment $payment, ?Carbon $bis, ?Carbon $since = null): bool
    {
        $error = 'the entitlement could not be renewed, see the log';

        try {
            $subject = $this->subjectOfSubscription($subscription, $payment);
            $renewed = true;

            if ($since === null && $subject !== null) {
                $bis = $this->newEnd($payment, $bis);
                $bis = $this->isStillTheOldDate($subscription, $payment, $subject, $bis) ? null : $bis;
            }

            if ($bis === null) {
                $error = 'the provider names no new date for this cycle';
            }

            // The note goes in the same transaction as the renewal: both or neither.
            $here = $subject === null || $this->whileMoneyIsHere($payment, function () use ($subscription, $payment, $subject, $bis, $since, &$renewed): void {
                $renewed = $since === null
                    ? $this->extendFor($subscription, $subject, $bis)
                    : $this->extendFor($subscription, $subject, $bis, $since, $payment);

                if ($renewed) {
                    $this->noteRenewal($payment, null);
                }
            }, 3);

            if (! $here) {
                Log::warning('statamic-payments: a cycle was refunded or charged back before its access was renewed; nothing was renewed.', [
                    'subscription_id' => $subscription->getKey(),
                    'payment_id' => $payment->getKey(),
                ]);
            }

            if (! $here || $subject === null) {
                $this->noteRenewal($payment, null);
            }

            if ($renewed) {
                return true;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();

            Log::error('statamic-payments: a paid cycle did not renew its access; it is marked renewal_pending.', [
                'subscription_id' => $subscription->getKey(),
                'payment_id' => $payment->getKey(),
                'exception' => $e,
            ]);
        }

        try {
            $before = data_get($payment->fresh()?->meta, 'renewal_pending');

            $this->noteRenewal($payment, [
                'since' => $before['since'] ?? Carbon::now()->toIso8601String(),
                'last_attempt_at' => Carbon::now()->toIso8601String(),
                'attempts' => (int) ($before['attempts'] ?? 0) + 1,
                'until' => $before['until'] ?? $bis?->toIso8601String(),
                'error' => mb_substr($error, 0, 500),
            ]);
        } catch (Throwable $e) {
            // The note from `expectRenewal()` still stands, only less detailed.
            Log::critical('statamic-payments: a failed renewal could not be written down.', [
                'payment_id' => $payment->getKey(),
                'exception' => $e,
            ]);
        }

        return false;
    }

    /**
     * Whether `$bis` is still the day of this cycle itself.
     *
     * {@see newEnd()} catches most of that by the payment. Here the row's date
     * did not move with the cycle, and either lies within a day of the payment
     * (a date without a time, read in another zone, can be a few hours later),
     * or the access reaches it already and nothing would be renewed. The same
     * date alone proves nothing: a sweep may have fetched the new one before
     * the webhook came.
     */
    private function isStillTheOldDate(Subscription $subscription, Payment $payment, mixed $subject, ?Carbon $bis): bool
    {
        $due = data_get($payment->fresh()?->meta, 'renewal_pending.due');

        if ($bis === null || ! is_string($due) || $bis->greaterThan(Carbon::parse($due))) {
            return false;
        }

        if ($payment->paid_at !== null && $bis->lessThanOrEqualTo($payment->paid_at->copy()->addDay())) {
            return true;
        }

        $refs = $this->refsForSubscription($subscription);

        foreach ($this->slugsFor($subscription->product) as $slug) {
            $grant = $this->ownGrant($subject, $slug, $refs);

            if ($grant?->expires_at !== null && $bis->lessThanOrEqualTo($grant->expires_at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write `meta.renewal_pending`, or take it away with null.
     *
     * @param  array<string, mixed>|null  $note
     */
    private function noteRenewal(Payment $payment, ?array $note): void
    {
        $row = Payment::query()->whereKey($payment->getKey())->first();
        $meta = $row->meta ?? [];

        if ($row === null || ($note === null && ! array_key_exists('renewal_pending', $meta))) {
            return;
        }

        unset($meta['renewal_pending']);
        $row->forceFill(['meta' => $note === null ? $meta : $meta + ['renewal_pending' => $note]])->saveQuietly();
    }

    /**
     * Run `$write` only if the money is still here, and keep it so until it is done.
     *
     * A refund or a chargeback can be booked after the fulfilment claim. Its
     * withdrawal then finds no access yet, and an access written afterwards
     * would stay open for good. So the check and the write share one
     * transaction that holds the payment row: money booked before it is seen
     * here, money booked after it waits and finds the access to withdraw.
     *
     * The write to the row comes first because it locks on every engine.
     * `lockForUpdate()` compiles to nothing on SQLite.
     *
     * @param  int  $attempts  how often to try when the database reports a lock.
     *                         Each try fires the events inside `$write` again.
     * @return bool false if the money is gone and nothing was written
     */
    private function whileMoneyIsHere(Payment $payment, callable $write, int $attempts = 1): bool
    {
        // Nothing was paid, so nothing can go back.
        if ($payment->amount_cent <= 0) {
            $write();

            return true;
        }

        return DB::transaction(function () use ($payment, $write): bool {
            $row = Payment::query()->whereKey($payment->getKey());
            (clone $row)->update(['updated_at' => Carbon::now()]);
            $fresh = (clone $row)->lockForUpdate()->first();

            if ($fresh === null || $fresh->charged_back_at !== null || $fresh->refunded_cent >= $fresh->amount_cent) {
                return false;
            }

            $write();

            // Failures inside `$write` are logged, not thrown. On Postgres a
            // failed statement has already undone the whole transaction and the
            // commit would say nothing. Any query says it.
            (clone $row)->exists();

            return true;
        }, $attempts);
    }

    /**
     * After a deadlock MySQL has undone the whole transaction, accesses already
     * written included. Logging and carrying on would lose them silently.
     */
    private function throwIfTransactionIsLost(Throwable $e): void
    {
        if (DB::transactionLevel() > 0 && $this->causedByConcurrencyError($e)) {
            throw $e;
        }
    }

    /**
     * A paused agreement runs again: the access runs to its next charge.
     *
     * The same verb as a renewal, and on purpose: whatever the pause did to the
     * window, `renew()` pushes it to the next charge and never shortens it.
     */
    public function resumeFor(Subscription $subscription): void
    {
        if (! $this->available() || ! $this->canRenew()) {
            return;
        }

        $subject = $this->subjectOfSubscription($subscription);

        if ($subject === null) {
            return;
        }

        $this->extendFor($subscription, $subject, $subscription->next_payment_at);
    }

    /**
     * An upgrade: the new product's access starts now and runs to the next charge.
     *
     * The old product is closed by {@see closeFor()} as on a cancellation — its
     * paid period stays.
     */
    public function switchFor(Subscription $subscription): void
    {
        $this->resumeFor($subscription);
    }

    /**
     * What a pause does to the access, as `pause.access` says.
     *
     * - `period_end` (default): the paid period stays, then the access rests. A
     *   grant with an end date already ends there, because nothing renews it; an
     *   open-ended one is given that end here.
     * - `immediate`: the access ends now. Not a revocation — resuming renews it.
     * - `keep`: the access stays. With a date to resume on, a grant is pushed
     *   to that date so it does not lapse in between.
     *
     * @param  Carbon|null  $paidThrough  the end of the paid period, taken before
     *                                    the pause cleared `next_payment_at`
     */
    public function pauseFor(Subscription $subscription, string $mode, ?Carbon $paidThrough, ?Carbon $resumesAt): void
    {
        if (! $this->available() || ! $this->canRenew()) {
            return;
        }

        $subject = $this->subjectOfSubscription($subscription);

        // The last instalment can settle while a pause is still being set up.
        if ($subject === null || $this->isPaidForGood($subscription)) {
            return;
        }

        foreach ($this->slugsFor($subscription->product) as $slug) {
            try {
                $facade = self::FACADE;

                if ($mode === 'keep') {
                    if ($resumesAt !== null) {
                        $this->renewOwn($subject, $slug, $this->refsForSubscription($subscription), $resumesAt);
                    }

                    continue;
                }

                $query = $this->ownedBy($facade::forSubject($subject), $this->refsForSubscription($subscription))
                    ->where('product_slug', $slug)
                    ->whereNull('revoked_at');

                if ($mode === 'immediate') {
                    $now = Carbon::now();
                    $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                        ->get()
                        ->each(fn ($grant) => $grant->forceFill(['expires_at' => $now])->save());

                    continue;
                }

                $bis = $paidThrough ?? $subscription->paidThroughAt() ?? Carbon::now();

                $query->whereNull('expires_at')
                    ->get()
                    ->each(fn ($grant) => $grant->forceFill(['expires_at' => $bis])->save());
            } catch (Throwable $e) {
                Log::error('statamic-payments: the entitlements bridge could not follow a pause.', [
                    'subscription_id' => $subscription->getKey(),
                    'grants' => $slug,
                    'mode' => $mode,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Push every grant of this agreement's product to `$bis`, or grant it.
     *
     * @param  Carbon|null  $since  when a renewal that is being caught up was due.
     *                              An access withdrawn after that stays withdrawn:
     *                              on time it would have been renewed first and
     *                              withdrawn then.
     * @param  Payment|null  $paid  the cycle being caught up. Its product is the
     *                              one that was paid for; the agreement may have
     *                              switched since.
     * @return bool false if one of them was not renewed; the others are done
     */
    protected function extendFor(Subscription $subscription, mixed $subject, ?Carbon $bis, ?Carbon $since = null, ?Payment $paid = null): bool
    {
        $product = $paid->product ?? $subscription->product;

        if ($paid !== null && app(Catalogue::class)->find($product) === null) {
            Log::error('statamic-payments: a renewal is open for a product the catalogue does not know; nobody can say what it grants.', [
                'subscription_id' => $subscription->getKey(),
                'payment_id' => $paid->getKey(),
                'product' => $product,
            ]);

            return false;
        }

        // With the last instalment the end date a running plan was given goes
        // away again; `$bis` then means "no end".
        $forGood = $this->isPaidForGood($subscription);

        if ($forGood) {
            $bis = null;
        }

        if ($bis === null && ! $forGood) {
            // Kein Datum vom Anbieter: lieber nichts verlaengern als raten. Ein
            // geratenes Ende ist ein Zugang, der zu frueh oder zu spaet endet,
            // und beides merkt erst der Kunde.
            Log::warning('statamic-payments: a renewal without a next date; the entitlement was left as it was.', [
                'subscription_id' => $subscription->getKey(),
            ]);
        }

        // Je Slug einzeln, und der Fehlschlag des einen haelt den naechsten
        // nicht auf: ein Abo auf ein Buendel verlaengert drei Zugaenge, und
        // zwei verlaengerte sind besser als keiner.
        $refs = $this->refsForSubscription($subscription);
        $alle = true;

        foreach ($this->slugsFor($product) as $slug) {
            try {
                $facade = self::FACADE;

                if ($paid !== null) {
                    $grant = $this->ownGrant($subject, $slug, $refs);

                    // Ohne Ende: jemand hat ihn inzwischen auf Dauer gestellt,
                    // oder er war es immer. Nachholen gibt, es nimmt nichts.
                    // Oder er reicht, ohne dass ein Datum zu haben waere, laengst
                    // so weit, wie diese Rate reichen kann.
                    if ($grant !== null && ($grant->expires_at === null
                        || (! $forGood && $bis === null && $grant->expires_at->greaterThanOrEqualTo($this->latestEnd($subscription, $paid))))) {
                        continue;
                    }

                    if ($grant === null && $since !== null && $this->ownedBy($facade::forSubject($subject), $refs)
                        ->where('product_slug', $slug)->whereNotNull('revoked_at')->get()
                        ->contains(fn ($grant) => $grant->revoked_at->greaterThanOrEqualTo($since))) {
                        continue;
                    }
                }

                if ($bis === null && ! $forGood) {
                    $alle = false;

                    continue;
                }

                // Never for good where one of this plan's accesses was withdrawn
                // by hand: that would bring it back without an end.
                if ($forGood && $this->ownedBy($facade::forSubject($subject), $refs)
                    ->where('product_slug', $slug)->whereNotNull('revoked_at')->exists()) {
                    continue;
                }

                $verlaengert = $this->renewOwn($subject, $slug, $refs, $bis);

                // Nichts zu verlaengern heisst: es gab noch keinen Zugang. Das ist
                // der erste Zyklus eines Abos, das vor dieser Bruecke begann, oder
                // eine Installation, die sie gerade erst eingeschaltet hat. Dann
                // ist Vergeben richtig.
                if ($verlaengert === null) {
                    $facade::grant(
                        $subject,
                        $slug,
                        self::SOURCE,
                        (string) $subscription->provider_id,
                        expiresAt: $bis,
                    );
                }
            } catch (Throwable $e) {
                $this->throwIfTransactionIsLost($e);

                Log::error('statamic-payments: the entitlements bridge could not renew; the charge stands, the access does not follow.', [
                    'subscription_id' => $subscription->getKey(),
                    'product' => $product,
                    'grants' => $slug,
                    'exception' => $e->getMessage(),
                ]);

                $alle = false;
            }
        }

        return $alle;
    }

    /**
     * The subscription was cancelled, or it ran out.
     *
     * Deliberately **not** a revocation. Somebody who cancels has paid for the
     * period they are in and keeps it to its end; revoking would take away time
     * they bought, and `revoke()` in the sibling carries a reason precisely
     * because it means "taken away deliberately". Ending a subscription means
     * the window simply stops being pushed forward — which needs no call at all.
     *
     * What this does do is close an open-ended grant. A membership granted
     * without an expiry date would otherwise outlive the subscription that paid
     * for it, forever, silently.
     */
    public function closeFor(Subscription $subscription): void
    {
        if (! $this->available() || ! $this->canRenew()) {
            return;
        }

        $subject = $this->subjectOfSubscription($subscription);

        // A paid-off plan can still be cancelled (paused when its last
        // instalment settled). There is nothing left to take back.
        if ($subject === null || $this->isPaidForGood($subscription)) {
            return;
        }

        // Bis zum Ende des bezahlten Zeitraums, und wenn es keinen gibt, bis
        // jetzt. Das Datum des Anbieters ist auch hier die Wahrheit.
        //
        // **Das zweite Glied ist kein Schmuck.** `cancel()` setzt
        // `next_payment_at` auf `null`, bevor `SubscriptionCancelled` feuert —
        // richtig, es wird ja nichts mehr eingezogen. Ohne `paidThroughAt()`
        // fiel die Kette danach auf `ended_at`, und das ist der Kündigungstag:
        // wer kündigte, verlor den Zugang in derselben Sekunde, obwohl er den
        // laufenden Zeitraum bezahlt hatte. Am 15.09.2026 an einem echten
        // Testkauf gemessen, Ratenzahlung 3 × 520 €, erste Rate bezahlt.
        //
        // Die Absicht stand die ganze Zeit oben im Klassenkopf und in
        // {@see \Goldnead\StatamicPayments\Listeners\FollowSubscriptionWithEntitlement}.
        // Es war eine Reihenfolge, kein Denkfehler — und ein Test, der eine
        // gekündigte Zeile beschrieb, wie sie im Betrieb nicht vorkommt.
        $bis = $subscription->next_payment_at
            ?? $subscription->paidThroughAt()
            ?? $subscription->ended_at
            ?? Carbon::now();

        $refs = $this->refsForSubscription($subscription);

        foreach ($this->slugsFor($subscription->product) as $slug) {
            try {
                $facade = self::FACADE;
                $grant = $this->ownedBy($facade::forSubject($subject), $refs)
                    ->where('product_slug', $slug)
                    ->whereNull('expires_at')
                    ->orderByDesc('id')
                    ->first();

                if ($grant === null) {
                    // Ein Zugang mit Ablaufdatum laeuft von selbst aus. Nichts
                    // zu tun — aber die uebrigen Slugs noch pruefen, statt hier
                    // die ganze Schleife zu verlassen.
                    continue;
                }

                $grant->forceFill(['expires_at' => $bis])->save();
            } catch (Throwable $e) {
                Log::error('statamic-payments: the entitlements bridge could not close an open-ended grant.', [
                    'subscription_id' => $subscription->getKey(),
                    'grants' => $slug,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Whether this is a payment plan with every instalment paid and kept, for a
     * product that gives access without an end. A window the product set itself
     * (`meta.access.days` on the first payment) stays as it is.
     */
    private function isPaidForGood(Subscription $subscription): bool
    {
        if ($subscription->times === null || $subscription->times_charged < $subscription->times) {
            return false;
        }

        $payments = Payment::query()->where('subscription_id', $subscription->getKey())->orderBy('id')->get();
        $first = $payments->first();

        $wentBack = $payments->contains(fn (Payment $p) => $p->charged_back_at !== null
            || ($p->amount_cent > 0 && $p->refunded_cent >= $p->amount_cent));

        // Without the first payment (a taken-over agreement) nobody knows what
        // window it was sold with, so nothing changes.
        return $first !== null && data_get($first->meta, 'cycle_of') === null
            && ! $wentBack && self::accessWindow($first)[1] === null;
    }

    /** Whether the installed sibling knows how to renew. */
    protected function canRenew(): bool
    {
        try {
            $root = (self::FACADE)::getFacadeRoot();
        } catch (Throwable) {
            return false;
        }

        return $root !== null && method_exists($root, 'renew');
    }

    /**
     * What a product grants. Empty when it grants nothing.
     *
     * **One product may grant several things, and it has to.** A bundle is one
     * line at one price that hands over three courses; `statamic-offers` sells
     * exactly that, and before this returned a list, a bundle handed over the
     * first slug and dropped the rest — `is_string()` on an array is false, so
     * a `grants` list granted *nothing at all*. Silently: the payment settled,
     * the invoice was written, and no access arrived.
     *
     * @return list<string>
     */
    protected function slugsFor(?string $handle): array
    {
        if (! is_string($handle) || $handle === '') {
            return [];
        }

        // Through the catalogue, not past it. Reading the config array
        // directly skips every resolver another addon registered — and
        // `statamic-offers` registers one. Anything bought through an offer
        // therefore granted nothing at all: the customer paid, the payment
        // settled, and the access never arrived. Nothing errored, because
        // "this product grants nothing" and "I could not find this product"
        // came back as the same null.
        $product = app(Catalogue::class)->find($handle);

        if ($product === null) {
            // Said out loud, because the catalogue is stricter than the raw
            // config array this used to read: an entry without an integer
            // `amount_cent` does not exist to it at all. For a payment that
            // was never sellable through the checkout — imported, entered by
            // hand, left over from an older catalogue — that turns "grants
            // nothing" into "grants nothing, and nobody notices".
            Log::warning('statamic-payments: no catalogue entry for a paid product, so no access was granted', [
                'product' => $handle,
            ]);

            return [];
        }

        return self::slugList($product['grants'] ?? null);
    }

    /**
     * One slug, a list of them, or nothing.
     *
     * A single string stays allowed and is the common case; wrapping it here
     * rather than at every call site is what keeps `'grants' => 'kurs'` in a
     * config file that was written years ago working unchanged.
     *
     * Duplicates go: granting the same entitlement twice from one payment is
     * two rows that say the same thing, and the second one has no meaning the
     * first did not already carry.
     *
     * @return list<string>
     */
    protected static function slugList(mixed $grants): array
    {
        if (is_string($grants)) {
            $grants = [$grants];
        }

        if (! is_array($grants)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $grants,
            static fn (mixed $slug): bool => is_string($slug) && $slug !== '',
        )));
    }

    /**
     * Money went back, so the access goes with it.
     *
     * **This is the one place in the bridge that revokes.** Everywhere else the
     * rule is that a window simply stops being extended — cancelling a
     * subscription leaves the paid period intact, because it was paid for. A
     * refund is the opposite fact: it was *not* paid for after all, and letting
     * somebody keep a course they were repaid for is the failure this whole
     * method exists to end.
     *
     * Only on a **full** refund. Half the money back does not mean half a
     * course, and there is no honest way to withdraw half an access — so a
     * partial refund is recorded and left to a person, which is what the
     * Control Panel screen is for.
     *
     * The reason is mandatory in the sibling, on purpose: a revocation nobody
     * can explain later is a revocation somebody undoes.
     */
    public function revokeFor(Payment $payment, bool $isFull, string $reason = 'Zahlung erstattet'): void
    {
        if (! $isFull || ! $this->available()) {
            return;
        }

        $subject = $this->subjectOfPayment($payment);

        if ($subject === null) {
            return;
        }

        $handles = $payment->items->isNotEmpty()
            ? $payment->items->where('kind', '!=', PaymentItem::KIND_SHIPPING)->pluck('product')->all()
            : [$payment->product];

        // Nur was diese Zahlung (oder ihr Abo) vergeben hat. Siehe ownedBy().
        $refs = $this->refsForPayment($payment);

        // Der erste Fehler, nach dem Loggen weitergeworfen, aber erst nach
        // allen Zugaengen: einer, der nicht ging, haelt die anderen nicht auf.
        // Geschluckt hiesse es, `Refunds::record()` und `Chargebacks::record()`
        // nehmen nie zurueck, und keine weitere Zustellung entzoege den
        // Zugang. Ein erneuter Lauf ist harmlos: `revoke()` in entitlements
        // nimmt nur, was noch nicht entzogen ist.
        $erster = null;

        foreach ($handles as $handle) {
            // Ein Buendel gibt mehrere Zugaenge her, und eine Erstattung nimmt
            // alle zurueck. Einen davon stehen zu lassen waere die Haelfte
            // einer Rueckabwicklung.
            foreach ($this->slugsFor($handle) as $slug) {
                try {
                    $facade = self::FACADE;

                    $grants = $this->ownedBy($facade::forSubject($subject), $refs)
                        ->where('product_slug', $slug)
                        ->get();

                    foreach ($grants as $grant) {
                        $facade::revoke($grant, $reason);
                    }
                } catch (Throwable $e) {
                    // Laut, nicht still: hier bleibt jemand mit Zugang zurueck, den
                    // er zurueckgezahlt bekommen hat. Das ist der Fall, in dem ein
                    // Mensch nachsehen muss.
                    Log::error('statamic-payments: money went back but the access could not be withdrawn.', [
                        'reason' => $reason,
                        'payment_id' => $payment->getKey(),
                        'product' => $handle,
                        'grants' => $slug,
                        'exception' => $e->getMessage(),
                    ]);

                    $erster ??= $e;
                }
            }
        }

        if ($erster !== null) {
            throw $erster;
        }
    }

    /**
     * The buyer, in the shape the entitlements addon accepts.
     *
     * A bare email string is refused there, deliberately: a grant is a fact
     * about a *subject*, and a subject is a `(type, id)` pair so that it can
     * outlive the record it points at. This bridge used to hand over the string
     * and every paid order logged an error and granted nothing — built, wired,
     * documented and never once working, because the tests mocked the facade
     * and a mock accepts anything.
     *
     * `email` as the type is the honest answer **when nobody knows better**. A
     * payment knows an address and nothing else: there may be no user account
     * and no contact, and inventing one to hang a grant on would be worse than
     * saying what we have.
     *
     * **Aber gefragt wird zuerst der Host.** Der Satz „a host that wants grants
     * against its own users binds its own `SubjectResolver`" stand hier schon,
     * und die Naht gibt es auch — nur ging diese Methode daran vorbei. Sie baute
     * das Paar selbst, und `EntitlementManager::reference()` reichte ein
     * fertiges Paar unverändert durch: der Resolver des Hosts wurde nie
     * gefragt.
     *
     * Am 09.09.2026 auf adriangoldner.com gemessen, mit dem Zugang eines echten
     * Testkaufs: über die E-Mail gefunden 0, über den Nutzer 1. Dort hängen
     * Zugänge am eigenen `User`, und damit waren `renewFor()` und `closeFor()`
     * **stille Nichtstuer** — die Mahnstrecke lief bis zum Ende durch, meldete
     * den Entzug und entzog nichts. Wer aufhörte zu zahlen, behielt den Zugang.
     *
     * Also: erst den Resolver mit dem rohen Wert fragen. Wirft er (die
     * Vorgabe `MorphSubjectResolver` kann mit einer Zeichenkette nichts
     * anfangen), bleibt es beim `email`-Paar wie bisher. Ein Host, der seine
     * Nutzer erreichen will, bindet dafür einen Resolver — genau wofür die Naht
     * da ist.
     */
    protected function subjectFor(string $email): mixed
    {
        $email = mb_strtolower(trim($email));

        $klasse = '\\Goldnead\\Entitlements\\Support\\SubjectReference';

        if (! class_exists($klasse)) {
            // An older sibling that still takes a string. Handing it the pair
            // would break it, so the string stands.
            return $email;
        }

        // **Ohne führenden Backslash.** `interface_exists()` und `new` verzeihen
        // ihn, der Dienstbehälter nicht: gebunden ist der Name ohne, und
        // `app('\Goldnead\…')` sucht die Zeichenkette wörtlich, findet nichts
        // und baut sich stattdessen eine neue Vorgabe — die mit einer Adresse
        // nichts anfangen kann. Der Rückfall unten griff dann immer, und die
        // Naht sah aus, als gäbe es sie nicht.
        $vertrag = 'Goldnead\\Entitlements\\Contracts\\SubjectResolver';

        if (interface_exists($vertrag)) {
            try {
                // Nicht das Ergebnis zurückgeben, sondern den Rohwert: gibt der
                // Resolver eine Antwort, ist er zuständig, und `forSubject()`
                // fragt ihn gleich noch einmal mit demselben Wert. Zweimal
                // dieselbe Antwort ist billiger als zwei Wege, auf denen sie
                // auseinanderlaufen können.
                app($vertrag)->reference($email);

                return $email;
            } catch (Throwable) {
                // Der Host kennt diese Adresse nicht oder hat gar keinen
                // eigenen Resolver. Kein Fehler: dann gilt die Adresse selbst
                // als Subjekt, wie bisher.
            }
        }

        return new $klasse('email', $email);
    }

    /**
     * Wem der Zugang aus dieser Zahlung gehört.
     *
     * `meta.entitlement_subject = {type, id}`, wenn der Aufrufer es gesetzt
     * hat, sonst die Adresse wie bisher. So kauft eine Person für ein Team
     * (`Teams::checkout()` in statamic-teams setzt genau das), und der Zugang
     * gehört dem Team statt der Person, die geklickt hat.
     *
     * Eine Folgezahlung trägt das Feld auch: sie erbt die Angaben der ersten
     * Zahlung (`Fulfilment::fromTheFirstPayment()`).
     */
    protected function subjectOfPayment(Payment $payment): mixed
    {
        $explicit = $this->explicitSubject($payment->meta, ['payment_id' => $payment->getKey()]);

        if ($explicit !== null) {
            return $explicit;
        }

        return is_string($payment->email) && $payment->email !== ''
            ? $this->subjectFor($payment->email)
            : null;
    }

    /**
     * Wem der Zugang aus diesem Abo gehört, für Verlängerung, Pause, Kündigung
     * und Ende.
     *
     * Zuerst das Abo selbst (seit 1.27 übernimmt es die Angaben der ersten
     * Zahlung), dann die Zahlung, um die es gerade geht, dann die erste
     * Zahlung des Abos. Die letzte Stufe gilt Abos, die vor 1.27 angelegt
     * wurden: ihr `meta` kennt das Feld nicht, ihre erste Zahlung schon.
     */
    protected function subjectOfSubscription(Subscription $subscription, ?Payment $payment = null): mixed
    {
        $context = ['subscription_id' => $subscription->getKey()];

        $explicit = $this->explicitSubject($subscription->meta, $context);

        if ($explicit === null && $payment !== null) {
            $explicit = $this->explicitSubject($payment->meta, $context + ['payment_id' => $payment->getKey()]);
        }

        if ($explicit === null && ! is_array(data_get($subscription->meta, 'entitlement_subject'))) {
            $first = Payment::query()
                ->where('subscription_id', $subscription->getKey())
                ->orderBy('id')
                ->first();

            if ($first !== null) {
                $explicit = $this->explicitSubject($first->meta, $context + ['payment_id' => $first->getKey()]);
            }
        }

        if ($explicit !== null) {
            return $explicit;
        }

        $email = $subscription->email ?: $payment?->email;

        return is_string($email) && $email !== '' ? $this->subjectFor($email) : null;
    }

    /**
     * `meta.entitlement_subject`, geprüft, als `SubjectReference`.
     *
     * Gesetzt hat es das Paket selbst, aus `$details['for']` (siehe
     * {@see PurchaseSubject}). Geprüft wird hier trotzdem noch einmal der Typ:
     * eine Zeile kann von Hand oder von einer älteren Version geschrieben
     * sein. Ein Typ, unter dem entitlements nichts findet, wäre ein Zugang,
     * der niemandem gehört. Dann gilt die Adresse, und das Log sagt, warum.
     *
     * @param  array<string, mixed>  $context
     */
    protected function explicitSubject(mixed $meta, array $context): mixed
    {
        $raw = data_get($meta, 'entitlement_subject');

        if ($raw === null) {
            return null;
        }

        $klasse = '\\Goldnead\\Entitlements\\Support\\SubjectReference';
        $pair = PurchaseSubject::fromMeta($meta);

        if ($pair !== null && class_exists($klasse)) {
            return new $klasse($pair['type'], $pair['id']);
        }

        Log::warning('statamic-payments: meta.entitlement_subject names nothing entitlements can resolve; the access goes to the buyer\'s address instead.', $context + [
            'entitlement_subject' => $raw,
        ]);

        return null;
    }

    /**
     * Die `source_ref`, unter denen diese Brücke Zugänge für eine Zahlung
     * geschrieben hat.
     *
     * Vergeben wird mit der Anbieter-Kennung der Zahlung ({@see grantSlug()}).
     * Gehört sie zu einem Abo, zählen dessen Kennungen mit: der Zugang eines
     * Abos steht unter der Kennung seiner ersten Zahlung oder, wenn er erst
     * mit einem Zyklus entstand, unter der des Abos.
     *
     * @return list<string>
     */
    protected function refsForPayment(Payment $payment): array
    {
        $refs = [(string) $payment->provider_id];

        $subscriptionId = $payment->subscription_id ?? data_get($payment->meta, 'cycle_of.subscription_id');
        $subscription = is_numeric($subscriptionId) ? Subscription::query()->find((int) $subscriptionId) : null;

        if ($subscription instanceof Subscription) {
            $refs = [...$refs, ...$this->refsForSubscription($subscription)];
        }

        return array_values(array_unique(array_filter($refs, fn ($ref) => $ref !== '')));
    }

    /**
     * Die `source_ref` der Zugänge eines Abos: seine Anbieter-Kennung, frühere
     * Kennungen (ein wieder aufgenommenes Mollie-Abo bekommt eine neue) und
     * die Kennungen seiner eigenen Zahlungen (die erste Zahlung vergibt).
     *
     * @return list<string>
     */
    protected function refsForSubscription(Subscription $subscription): array
    {
        $refs = [
            (string) $subscription->provider_id,
            ...array_filter((array) data_get($subscription->meta, 'previous_provider_ids', []), 'is_string'),
            ...Payment::query()->where('subscription_id', $subscription->getKey())->pluck('provider_id')->map(fn ($id) => (string) $id)->all(),
        ];

        return array_values(array_unique(array_filter($refs, fn ($ref) => $ref !== '')));
    }

    /**
     * Nur was diese Brücke für genau diesen Kauf vergeben hat.
     *
     * Ohne diese Einschränkung nahm eine Erstattung dem Team **jeden** Zugang
     * auf das Produkt: den zweiten Kauf, den von Hand im Control Panel
     * vergebenen, den aus einem anderen Addon. Bei einer Person fiel das kaum
     * auf, sie kauft selten zweimal; ein Team kauft Plätze nach.
     *
     * @param  list<string>  $refs
     */
    protected function ownedBy(mixed $query, array $refs): mixed
    {
        return $query->where('source', self::SOURCE)->whereIn('source_ref', $refs);
    }

    /**
     * Der eigene, nicht entzogene Zugang eines Abos auf ein Produkt.
     *
     * @param  list<string>  $refs
     */
    private function ownGrant(mixed $subject, string $slug, array $refs): ?object
    {
        return $this->ownedBy((self::FACADE)::forSubject($subject), $refs)
            ->where('product_slug', $slug)
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Den eigenen Zugang dieses Abos bis `$bis` verlängern. Null, wenn es
     * keinen gibt; dann vergibt der Aufrufer.
     *
     * **Nicht `renew()` aus entitlements.** Das nimmt irgendeinen Zugang des
     * Subjekts auf das Produkt, und ein befristeter von Hand sortiert vor dem
     * offenen des Abos: die Verlängerung schob den fremden Zugang weiter, und
     * die Erstattung ließ ihn danach stehen (Kritik R2, 25.09.2026, als Test
     * in TeamSubjectTest). Hier nur, was {@see ownedBy()} diesem Abo zuordnet.
     *
     * Dieselben Regeln wie dort: nie verkürzen, Nachfrist weg, Zustand wieder
     * aktiv, `EntitlementRenewed` für die Zuhörer von entitlements.
     *
     * @param  list<string>  $refs
     */
    protected function renewOwn(mixed $subject, string $slug, array $refs, ?Carbon $bis): ?object
    {
        $grant = $this->ownGrant($subject, $slug, $refs);

        if ($grant === null) {
            return null;
        }

        $bisher = $grant->expires_at ?? null;

        // Never shorter. `null` is "no end", longer than any date.
        if ($bis === null ? $bisher === null : ($bisher !== null && $bis->lessThanOrEqualTo($bisher))) {
            return $grant;
        }

        $state = '\\Goldnead\\Entitlements\\Enums\\EntitlementState';
        $active = enum_exists(ltrim($state, '\\')) ? $state::Active->value : 'active';

        $grant->forceFill([
            'expires_at' => $bis,
            'grace_until' => null,
            'status' => $active,
            'announced_state' => $active,
        ])->save();

        $event = '\\Goldnead\\Entitlements\\Events\\EntitlementRenewed';

        if (class_exists($event) && method_exists($grant, 'fresh')) {
            $bisher = $bisher === null ? null : CarbonImmutable::parse($bisher);

            // Erst nach dem Commit: davor läse ein Job das alte Datum, und ein
            // Rollback ließe eine Verlängerung gemeldet, die es nicht gibt. Der
            // Zugang steht dann schon, ein kaputter Zuhörer nimmt ihn nicht zurück.
            DB::afterCommit(function () use ($event, $grant, $bisher): void {
                try {
                    event(new $event($grant->fresh() ?? $grant, $bisher));
                } catch (Throwable $e) {
                    report($e);
                }
            });
        }

        return $grant;
    }

    /**
     * `meta.access` = `['starts_at' => 'Y-m-d'|null, 'days' => int|null]`.
     *
     * Der Beginn ist der Tagesanfang des genannten Datums in der Zeitzone der
     * Anwendung; das Ende liegt `days` Tage nach dem Beginn — oder nach
     * `$from`, wenn kein Beginn genannt ist: beim Vergeben ist das jetzt, für
     * eine Anzeige später der Zahlungszeitpunkt. Ein unlesbares Datum wird
     * ignoriert und gemeldet, statt einen Zugang zu verhindern: der Kunde hat
     * bezahlt.
     *
     * Öffentlich, weil die Detailseite dieselbe Rechnung zeigt und zwei
     * Rechnungen zwei Antworten wären.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    public static function accessWindow(Payment $payment, ?Carbon $from = null): array
    {
        $access = data_get($payment->meta, 'access');

        if (! is_array($access)) {
            return [null, null];
        }

        $startsAt = null;

        if (is_string($access['starts_at'] ?? null) && trim($access['starts_at']) !== '') {
            try {
                $startsAt = Carbon::parse(trim($access['starts_at']))->startOfDay();
            } catch (Throwable) {
                Log::warning('statamic-payments: meta.access.starts_at on a payment is not a date; access starts at once.', [
                    'payment_id' => $payment->getKey(),
                    'starts_at' => $access['starts_at'],
                ]);
            }
        }

        $days = $access['days'] ?? null;
        $days = is_numeric($days) ? (int) $days : null;

        $expiresAt = $days !== null && $days > 0
            ? ($startsAt?->copy() ?? $from?->copy() ?? Carbon::now())->addDays($days)
            : null;

        return [$startsAt, $expiresAt];
    }

    protected function grantLine(Payment $payment, ?string $handle, mixed $subject, ?array $frozen = null): void
    {
        if (! is_string($handle) || $handle === '') {
            return;
        }

        // Same reason as slugsFor(): the catalogue is where a handle becomes a
        // product, and an offer's handle only resolves there.
        $product = app(Catalogue::class)->find($handle);
        $slugs = self::slugList(is_array($product) ? ($product['grants'] ?? null) : null);

        // **What the checkout froze, when the catalogue has nothing to say
        // any more.** An offer with a quantity limit stops resolving the
        // moment its last piece is paid — and the webhook for exactly that
        // payment arrives afterwards. The buyer of the last seat paid and got
        // nothing (report-offers.md, 23.09.2026). The line knew all along what
        // it grants; it is written onto it at the till.
        if ($slugs === [] && $frozen !== null) {
            $slugs = self::slugList($frozen);
        }

        // Je Slug ein eigener Versuch. Scheitert der zweite von drei, sind die
        // anderen beiden trotzdem vergeben — und die Zeile im Log nennt genau
        // den, der fehlt, statt „das Buendel".
        // Das Zugangsfenster des Angebots, wenn der Funnel eines mitgegeben hat
        // (`meta.access`, aus `Offer::accessWindow()`): ab wann, wie lange.
        // Ohne Angabe bleibt es beim Sofort-und-unbefristet, das immer galt.
        [$startsAt, $expiresAt] = self::accessWindow($payment);

        foreach ($slugs as $slug) {
            try {
                $this->grantSlug($payment, $slug, $subject, $startsAt, $expiresAt);
            } catch (Throwable $e) {
                $this->throwIfTransactionIsLost($e);

                Log::error('statamic-payments: the entitlements bridge failed; the payment stands, the grant does not.', [
                    'payment_id' => $payment->getKey(),
                    'product' => $handle,
                    'grants' => $slug,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /** One grant, through the sibling. */
    protected function grantSlug(Payment $payment, string $slug, mixed $subject, ?Carbon $startsAt, ?Carbon $expiresAt): void
    {
        $facade = self::FACADE;
        $facade::grant(
            $subject,
            $slug,
            self::SOURCE,
            (string) $payment->provider_id,
            startsAt: $startsAt,
            expiresAt: $expiresAt,
        );
    }
}
