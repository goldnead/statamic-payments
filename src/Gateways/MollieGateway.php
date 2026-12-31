<?php

namespace Goldnead\StatamicPayments\Gateways;

use Goldnead\StatamicPayments\Contracts\ClosesCheckout;
use Goldnead\StatamicPayments\Contracts\ListsSubscriptions;
use Goldnead\StatamicPayments\Contracts\MandateGateway;
use Goldnead\StatamicPayments\Contracts\ReadsCardExpiry;
use Goldnead\StatamicPayments\Contracts\RefundGateway;
use Goldnead\StatamicPayments\Contracts\RefundHistory;
use Goldnead\StatamicPayments\Contracts\SubscriptionGateway;
use Goldnead\StatamicPayments\Contracts\UpdatesSubscriptions;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\RejectedKey;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\StatamicPayments\Support\RemoteSubscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Exceptions\NetworkRequestException;
use Mollie\Api\Exceptions\ServerException;
use Mollie\Api\Exceptions\TooManyRequestsException;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Types\SequenceType;
use Throwable;

/**
 * Mollie, behind the seam.
 *
 * Chosen over Stripe for a German and European audience: SEPA direct debit,
 * Sofort, iDEAL and Bancontact are what people actually reach for here, and
 * Mollie's pricing has no monthly floor — which matters for a client site that
 * takes four payments a month.
 *
 * Built on Mollie's plain PHP SDK rather than their Laravel wrapper. The
 * wrapper pins `illuminate/support` to ^12 at the latest, and Statamic 6 runs
 * on Laravel 12 *or 13* — so the wrapper would have made this addon
 * uninstallable on half the versions its own composer.json promises. Found by
 * installing it, not by reading it.
 */
class MollieGateway implements ClosesCheckout, ListsSubscriptions, MandateGateway, ReadsCardExpiry, RefundGateway, RefundHistory, SubscriptionGateway, UpdatesSubscriptions
{
    public function supportsFollowUp(): bool
    {
        return true;
    }

    public function supportsMandateUpdate(): bool
    {
        return true;
    }

    /**
     * A new card for a buyer Mollie already knows.
     *
     * Mollie's only mechanism, and it is worth being blunt about it: there is no
     * SetupIntent here and no zero-amount authorisation. A mandate comes from a
     * payment made with `sequenceType: first` against the customer, and nothing
     * else. So changing a payment method **charges the buyer**, once, a small
     * amount — the same trade `Subscriptions` refuses to hide behind the word
     * "trial", refused again here.
     *
     * **No webhook on this payment, deliberately.** It buys a mandate, not a
     * product: there is no local row for it, nothing to fulfil, and no
     * entitlement to grant. Handing Mollie a webhook URL would deliver a paid
     * payment this site has no record of into the fulfilment path, which logs it
     * as a phantom purchase — a loud alarm about something that went exactly to
     * plan.
     *
     * What makes it work afterwards is that this package never pins a `mandateId`
     * when it creates a subscription. Mollie charges the customer's valid mandate,
     * so the newest one wins from the next cycle onwards without anything here
     * having to rewrite the agreement.
     */
    public function startMandateUpdate(string $customerReference, array $payload): CheckoutSession
    {
        $payment = $this->client->customerPayments->createForId($customerReference, $payload + [
            'sequenceType' => SequenceType::FIRST,
        ]);

        return new CheckoutSession(
            providerId: (string) $payment->id,
            checkoutUrl: (string) $payment->getCheckoutUrl(),
        );
    }

    /**
     * What the buyer pays to put a new card on file.
     *
     * From configuration, because the floor is a property of the payment method
     * rather than of Mollie: a card accepts a cent, SEPA and some local methods
     * do not. Clamped to at least one minor unit — Mollie rejects a zero amount,
     * and a site that set it to zero would get an error on the buyer's screen
     * instead of a mandate.
     */
    public function mandateVerificationCent(): int
    {
        return max(1, (int) config('statamic-payments.portal.mandate_verification_cent', 1));
    }

    public function supportsSubscriptions(): bool
    {
        return true;
    }

    /**
     * `idempotencyKey` in the payload is not Mollie's field but this package's
     * way of saying "this is one request": it goes into the `Idempotency-Key`
     * header, so a retry of a resume cannot start a second agreement.
     */
    public function createSubscription(string $customerReference, array $payload): RemoteSubscription
    {
        $key = is_string($payload['idempotencyKey'] ?? null) ? $payload['idempotencyKey'] : null;
        unset($payload['idempotencyKey']);

        if ($key !== null) {
            $this->client->setIdempotencyKey($key);
        }

        try {
            $subscription = $this->client->subscriptions->createForId($customerReference, $payload);
        } finally {
            if ($key !== null) {
                $this->client->resetIdempotencyKey();
            }
        }

        return $this->asRemote($subscription);
    }

    public function cancelSubscription(string $customerReference, string $subscriptionId): RemoteSubscription
    {
        // Mollie answers 410 for one that is already gone. That is the outcome
        // the caller wanted, so it is read as such rather than thrown: a second
        // cancel click must not look like a failure.
        try {
            $subscription = $this->client->subscriptions->cancelForId($customerReference, $subscriptionId);
        } catch (ApiException $e) {
            if ($e->getCode() === 410) {
                return new RemoteSubscription($subscriptionId, Subscription::STATUS_CANCELLED);
            }

            throw $e;
        }

        return $this->asRemote($subscription);
    }

    public function fetchSubscription(string $customerReference, string $subscriptionId): RemoteSubscription
    {
        return $this->asRemote($this->client->subscriptions->getForId($customerReference, $subscriptionId));
    }

    /**
     * Every agreement of this customer, with its metadata. `iteratorForId()`
     * exists under that name in SDK v2 and v3.
     */
    public function subscriptionsFor(string $customerReference): array
    {
        $out = [];

        foreach ($this->client->subscriptions->iteratorForId($customerReference) as $subscription) {
            $out[] = $this->asRemote($subscription);
        }

        return $out;
    }

    /**
     * A new amount from the next charge on. Mollie prorates nothing itself,
     * which is what `Contracts\UpdatesSubscriptions` asks for anyway.
     */
    public function updateSubscription(string $customerReference, string $subscriptionId, array $payload): RemoteSubscription
    {
        $subscription = $this->client->subscriptions->update($customerReference, $subscriptionId, array_filter([
            'amount' => $payload['amount'] ?? null,
            'description' => $payload['description'] ?? null,
        ], fn ($v) => $v !== null));

        if ($subscription === null) {
            // The SDK answers null only when Mollie sent no body back. The
            // agreement's state is then asked for rather than assumed.
            return $this->fetchSubscription($customerReference, $subscriptionId);
        }

        return $this->asRemote($subscription);
    }

    /**
     * The expiry of the newest valid credit card mandate.
     *
     * Mollie records it on the mandate (`details.cardExpiryDate`), for cards
     * only. A customer charged by SEPA direct debit has no expiry and gets null.
     */
    public function cardExpiry(string $customerReference): ?Carbon
    {
        $newest = null;

        // `iteratorForId()` because it is the one name v2 and v3 share (v3
        // calls a page `pageForId()`, v2 `listForId()`), and composer allows
        // both majors. A customer has a handful of mandates.
        foreach ($this->client->mandates->iteratorForId($customerReference) as $mandate) {
            if (($mandate->status ?? null) !== 'valid' || ($mandate->method ?? null) !== 'creditcard') {
                continue;
            }

            $expiry = $mandate->details->cardExpiryDate ?? null;

            if (! is_string($expiry) || $expiry === '') {
                continue;
            }

            try {
                $date = Carbon::parse($expiry)->startOfDay();
            } catch (Throwable) {
                continue;
            }

            $created = (string) ($mandate->createdAt ?? '');

            if ($newest === null || strcmp($created, $newest[0]) > 0) {
                $newest = [$created, $date];
            }
        }

        return $newest[1] ?? null;
    }

    protected function asRemote(mixed $subscription): RemoteSubscription
    {
        return new RemoteSubscription(
            providerId: (string) $subscription->id,
            status: $this->normaliseSubscription((string) $subscription->status),
            nextPaymentAt: isset($subscription->nextPaymentDate) ? (string) $subscription->nextPaymentDate : null,
            timesCharged: isset($subscription->timesRemaining, $subscription->times)
                ? max(0, (int) $subscription->times - (int) $subscription->timesRemaining)
                : null,
            meta: json_decode(json_encode($subscription->metadata) ?: '{}', true) ?: [],
        );
    }

    /**
     * Mollie's subscription vocabulary, mapped to ours.
     *
     * Same rule as for payments and for the same reason: an unknown status must
     * not be read as running. `suspended` is the safe landing here rather than
     * `active`, because acting on a suspended agreement as if it were live is
     * the error that keeps somebody's access open after their card stopped
     * working.
     */
    protected function normaliseSubscription(string $status): string
    {
        $known = match ($status) {
            'active' => Subscription::STATUS_ACTIVE,
            'pending' => Subscription::STATUS_PENDING,
            'canceled', 'cancelled' => Subscription::STATUS_CANCELLED,
            'completed' => Subscription::STATUS_COMPLETED,
            'suspended' => Subscription::STATUS_SUSPENDED,
            default => null,
        };

        if ($known === null) {
            Log::warning('statamic-payments: unknown Mollie subscription status, treated as suspended.', ['status' => $status]);

            return Subscription::STATUS_SUSPENDED;
        }

        return $known;
    }

    public function rememberBuyer(array $buyer): string
    {
        $customer = $this->client->customers->create(array_filter([
            'name' => $buyer['name'] ?? null,
            'email' => $buyer['email'] ?? null,
        ]));

        return (string) $customer->id;
    }

    /**
     * Mollie's recurring path.
     *
     * The first payment has to have been made with `sequenceType: first` and a
     * customer attached — that is what leaves a mandate behind. Without one,
     * Mollie refuses, which is the correct outcome: it means the buyer never
     * agreed to be charged again.
     */
    public function chargeAgain(string $customerReference, array $payload): RemotePayment
    {
        // Same as `createSubscription()`: a retry after a timeout must not
        // charge twice (the difference of a switch, Gauntlet 23.09.2026).
        $key = is_string($payload['idempotencyKey'] ?? null) ? $payload['idempotencyKey'] : null;
        unset($payload['idempotencyKey']);

        if ($key !== null) {
            $this->client->setIdempotencyKey($key);
        }

        try {
            $payment = $this->client->customerPayments->createForId($customerReference, $payload + [
                'sequenceType' => SequenceType::RECURRING,
            ]);
        } finally {
            if ($key !== null) {
                $this->client->resetIdempotencyKey();
            }
        }

        return new RemotePayment(
            providerId: (string) $payment->id,
            status: $this->normalise((string) $payment->status),
            metadata: json_decode(json_encode($payment->metadata) ?: '{}', true) ?: [],
            email: $this->email($payment),
            country: $this->country($payment),
            cardLast4: $this->cardLast4($payment),
            cardLabel: $this->cardLabel($payment),
            // Auch hier, damit dasselbe Objekt nicht in zwei Wahrheitsgraden
            // existiert. Heute liest nur `fetch()` in die Datenbank; wer das
            // spaeter aendert, soll nicht still ein `null` bekommen.
            mandateId: $this->mandateId($payment),
        );
    }

    public function provider(): string
    {
        return 'mollie';
    }

    public function __construct(protected MollieApiClient $client) {}

    public function createPayment(array $payload): CheckoutSession
    {
        // Same convention as `chargeAgain()`: the key is this package's way of
        // saying "this is one request", and goes out as Mollie's header, not in
        // the body. A double click, or a retry after a lost answer, then gets
        // the first payment back instead of creating a second.
        $key = is_string($payload['idempotencyKey'] ?? null) ? $payload['idempotencyKey'] : null;
        unset($payload['idempotencyKey']);

        if ($key !== null) {
            $this->client->setIdempotencyKey($key);
        }

        try {
            $payment = $this->client->payments->create($payload);
        } finally {
            if ($key !== null) {
                $this->client->resetIdempotencyKey();
            }
        }

        return new CheckoutSession(
            providerId: (string) $payment->id,
            checkoutUrl: (string) $payment->getCheckoutUrl(),
        );
    }

    /**
     * Whether the failure says nothing about the payment: the network, a
     * timeout, a 5xx, a rate limit. A 404 or a 422 is an answer.
     *
     * By exception type where the SDK has one (v3) and by status where it does
     * not (v2 throws `ApiException` for everything; a transport failure there
     * carries no HTTP status, so code 0).
     */
    protected static function couldNotBeAsked(Throwable $e): bool
    {
        if ($e instanceof NetworkRequestException || $e instanceof ServerException || $e instanceof TooManyRequestsException) {
            return true;
        }

        if ($e instanceof ApiException) {
            $status = (int) $e->getCode();

            return $status === 0 || $status === 408 || $status === 429 || $status >= 500;
        }

        return false;
    }

    /**
     * Only some methods can be cancelled while open. The others end by themselves.
     *
     * @see https://docs.mollie.com/reference/cancel-payment
     */
    public function closeCheckout(string $providerId): void
    {
        try {
            $this->client->payments->cancel($providerId);
        } catch (Throwable $e) {
            if (self::couldNotBeAsked($e)) {
                throw new ProviderUnavailable("statamic-payments: Mollie could not be asked to cancel [{$providerId}]: {$e->getMessage()}", 0, $e);
            }

            // Refused: paid, over, or not cancelable. `fetch()` says which, and
            // reports a rejected key.
        }
    }

    /** An adapter for somebody else's account says here that it was not this site's key. */
    protected function keyRejected(string $providerId, int $status): void
    {
        RejectedKey::report('Mollie', 'MOLLIE_KEY', ['provider_id' => $providerId, 'status' => $status]);
    }

    public function fetch(string $providerId): RemotePayment
    {
        try {
            $payment = $this->client->payments->get($providerId);
        } catch (Throwable $e) {
            // "Ask again later" is not an answer. Without this the caller
            // reads a timeout like a 404, the webhook says 200, and Mollie —
            // which redelivers on anything but a 200, ten times over 26 hours
            // (https://docs.mollie.com/reference/webhooks) — is told to stop.
            if (self::couldNotBeAsked($e)) {
                throw new ProviderUnavailable("statamic-payments: Mollie could not be asked for [{$providerId}]: {$e->getMessage()}", 0, $e);
            }

            // Ein abgelehnter Schluessel (401, 403) sagt nichts ueber die
            // Zahlung, sondern ueber diese Seite. Als „unbekannt" gelesen
            // antwortete der Webhook 200, Mollie hoerte auf zu wiederholen,
            // und nach einer Schluesselrotation wuerde niemand mehr erfuellt.
            // Also „spaeter nochmal", laut: bis der Schluessel stimmt, hat
            // Mollie noch 26 Stunden Wiederholungen uebrig.
            if ($e instanceof ApiException && in_array((int) $e->getCode(), [401, 403], true)) {
                $this->keyRejected($providerId, (int) $e->getCode());

                throw new ProviderUnavailable("statamic-payments: Mollie rejected the API key for [{$providerId}] ({$e->getCode()}): {$e->getMessage()}", 0, $e);
            }

            throw $e;
        }

        // Einmal gelesen, zweimal gebraucht.
        $chargedBack = $this->chargedBackCent($payment);

        // A failed request can leave amountRefunded at zero.
        $amount = $payment->amountRefunded ?? null;
        $check = isset($amount->value) && Money::toMinorUnits((string) $amount->value, (string) ($amount->currency ?? '')) > 0;
        $history = [];
        if ($check || Payment::query()->where('provider', $this->provider())->where('provider_id', $payment->id)
            ->where(fn ($q) => $q->where('refunded_cent', '>', 0)
                ->orWhereIn('id', DB::table('payment_refund_requests')->select('payment_id')))->exists()) {
            $history = $this->refundsFor((string) $payment->id, true);
        }

        return new RemotePayment(
            providerId: (string) $payment->id,
            status: $this->normalise((string) $payment->status),
            metadata: json_decode(json_encode($payment->metadata) ?: '{}', true) ?: [],
            email: $this->email($payment),
            country: $this->country($payment),
            cardLast4: $this->cardLast4($payment),
            cardLabel: $this->cardLabel($payment),
            mandateId: $this->mandateId($payment),
            // Present only on a payment Mollie made on its own, on a rhythm.
            subscriptionId: isset($payment->subscriptionId) && $payment->subscriptionId
                ? (string) $payment->subscriptionId
                : null,
            chargedBackCent: $chargedBack,
            // Mollie kuendigt eine Rueckbuchung nicht als eigenes Ereignis an,
            // sondern als Zustandsaenderung an der Zahlung — der Webhook traegt
            // wie immer nur deren Kennung. Die steht deshalb hier als Anspruch.
            //
            // Der Preis dieser Wahl, offen gesagt: eine **zweite** Rueckbuchung
            // auf derselben Zahlung sieht aus wie dieselbe und wird nicht noch
            // einmal gebucht. Die Alternative waere ein zusaetzlicher Aufruf
            // gegen `/payments/{id}/chargebacks` bei jeder gewoehnlichen
            // Zustellung, fuer einen Fall, den Mollie praktisch nicht kennt.
            chargebackReference: ($chargedBack ?? 0) > 0 ? (string) $payment->id : null,
            refunds: array_values(array_filter($history, fn ($row) => ! isset($row['failed']) && ! isset($row['pending']))),
            failedRefunds: array_values(array_filter($history, fn ($row) => isset($row['failed']))),
            pendingRefunds: array_values(array_filter($history, fn ($row) => isset($row['processing']) && ! isset($row['token']))),
        );
    }

    /** @return list<array{id:string,amount:int,token?:string,pending?:bool,processing?:bool,failed?:bool}> */
    public function refundsFor(string $target, bool $includeUnsettled = false): array
    {
        try {
            // Blaettert selbst durch alle Seiten. Gleiche Signatur in v2.79
            // (`Endpoints\PaymentRefundEndpoint`) und v3
            // (`EndpointCollection\PaymentRefundEndpointCollection`).
            $liste = $this->client->paymentRefunds->iteratorForId($target, null, 250);

            $refunds = [];

            foreach ($liste as $refund) {
                $id = $refund->id ?? null;
                $betrag = $refund->amount ?? null;

                if (! is_string($id) || $id === '' || ! is_object($betrag) || ! isset($betrag->value)) {
                    if ($includeUnsettled) {
                        throw new ProviderUnavailable('Invalid Mollie refund.');
                    }

                    continue;
                }

                $cent = Money::toMinorUnits((string) $betrag->value, (string) ($betrag->currency ?? ''));

                if ($cent > 0) {
                    $row = ['id' => $id, 'amount' => $cent];
                    if (($refund->status ?? null) !== 'refunded') {
                        if (! $includeUnsettled) {
                            continue;
                        }
                        $row[in_array($refund->status ?? null, ['failed', 'canceled'], true) ? 'failed' : 'pending'] = true;
                        if (($refund->status ?? null) === 'processing') {
                            $row['processing'] = true;
                        }
                    }
                    $metadata = (array) ($refund->metadata ?? []);
                    if (is_string($token = $metadata['payments_refund'] ?? null)) {
                        $row['token'] = $token;
                    }
                    $refunds[] = $row;
                }
            }

            return $refunds;
        } catch (Throwable $e) {
            if (self::couldNotBeAsked($e)) {
                throw new ProviderUnavailable("statamic-payments: Mollie could not be asked for the refunds of [{$target}]: {$e->getMessage()}", 0, $e);
            }

            throw $e;
        }
    }

    /**
     * Mollie's vocabulary, mapped to ours.
     *
     * Anything unrecognised becomes `open` rather than something decisive: a
     * status this package has not met must never be read as "paid", and reading
     * it as "failed" would cancel an order that is merely pending.
     */
    protected function normalise(string $status): string
    {
        $known = match ($status) {
            'paid' => Payment::STATUS_PAID,
            'failed' => Payment::STATUS_FAILED,
            'expired' => Payment::STATUS_EXPIRED,
            'canceled', 'cancelled' => Payment::STATUS_CANCELED,
            'open', 'pending', 'authorized' => Payment::STATUS_OPEN,
            default => null,
        };

        if ($known === null) {
            // `open` is the safe landing, but it is indistinguishable from a
            // real `open` afterwards. Without this line a provider adding a
            // status would change what this package does and leave no trace.
            Log::warning('statamic-payments: unknown Mollie status, treated as open.', ['status' => $status]);

            return Payment::STATUS_OPEN;
        }

        return $known;
    }

    protected function email(mixed $payment): ?string
    {
        foreach ([
            $payment->details->consumerEmail ?? null,
            $payment->billingEmail ?? null,
            $payment->metadata->email ?? null,
        ] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The buyer's country, wherever Mollie happens to record it.
     *
     * Different payment methods put it in different places: a card carries the
     * issuer's country, a bank transfer the account's, iDEAL implies NL. This
     * reads the ones that exist and returns nothing rather than guessing —
     * a wrong country produces a wrong VAT rate, which looks like an answer.
     */
    protected function country(mixed $payment): ?string
    {
        foreach ([
            $payment->details->cardCountryCode ?? null,
            $payment->details->consumerCountryCode ?? null,
            $payment->details->countryCode ?? null,
            $payment->billingAddress->country ?? null,
        ] as $kandidat) {
            if (is_string($kandidat) && preg_match('/^[A-Za-z]{2}$/', $kandidat) === 1) {
                return strtoupper($kandidat);
            }
        }

        return null;
    }

    /**
     * Die letzten vier Stellen der Karte, wenn es eine Karte war.
     *
     * Mollie liefert unter `details.cardNumber` bereits nur die letzten vier
     * Stellen — hier wird trotzdem gefiltert statt vertraut: was nicht wie vier
     * Ziffern aussieht, wird verworfen, damit auf keiner Seite etwas landet,
     * das nach einer Kartennummer aussehen koennte.
     */
    protected function cardLast4(mixed $payment): ?string
    {
        $kandidat = $payment->details->cardNumber ?? null;

        return is_string($kandidat) && preg_match('/^\d{4}$/', $kandidat) === 1
            ? $kandidat
            : null;
    }

    /**
     * Das Mandat, das diese Zahlung hinterlassen hat.
     *
     * Mollie setzt `mandateId` auf einer Zahlung mit `sequenceType: first` —
     * genau die, die das Einzugsrecht erteilt. Bei einer einmaligen Zahlung
     * steht nichts da, und das ist richtig so: sie hinterlässt kein Mandat.
     *
     * Nur eine Kennung wird übernommen, kein leerer String und nichts, was
     * nicht danach aussieht. Ein `''` in der Spalte sähe belegt aus und sagte
     * nichts — dieselbe Falle, die eine Zeile weiter oben bei `card_last4`
     * schon einmal zugeschnappt ist.
     */
    protected function mandateId(mixed $payment): ?string
    {
        $kandidat = $payment->mandateId ?? null;

        return is_string($kandidat) && trim($kandidat) !== ''
            ? trim($kandidat)
            : null;
    }

    /**
     * Wieviel die Bank von dieser Zahlung zurueckgeholt hat, in kleinsten Einheiten.
     *
     * Mollie fuehrt es als Betrag mit Waehrung an der Zahlung selbst
     * (`amountChargedBack`). Umgerechnet ueber {@see Money}, nicht ueber eine
     * hartcodierte 100 — dieselbe Regel wie auf dem Hinweg.
     *
     * Null heisst „Mollie sagt dazu nichts". Praktisch wird auch eine
     * Rueckbuchung ueber null gar nicht gebucht — sie kommt bei einem echten
     * Anbieter nicht vor, und ein Anspruch ohne Betrag entzoege einen Zugang
     * fuer nichts. Beide Faelle laufen deshalb gleich aus, und das steht hier,
     * damit es niemand fuer ein Versehen haelt.
     */
    protected function chargedBackCent(mixed $payment): ?int
    {
        $betrag = $payment->amountChargedBack ?? null;

        if (! is_object($betrag) || ! isset($betrag->value)) {
            return null;
        }

        return Money::toMinorUnits((string) $betrag->value, (string) ($betrag->currency ?? ''));
    }

    /** Die Marke der Karte („Mastercard"), soweit der Anbieter sie nennt. */
    protected function cardLabel(mixed $payment): ?string
    {
        $kandidat = $payment->details->cardLabel ?? null;

        return is_string($kandidat) && $kandidat !== ''
            ? mb_substr($kandidat, 0, 32)
            : null;
    }

    public function refundTarget(string $providerId): string
    {
        return $providerId;
    }

    public function refund(string $target, int $amountCent, string $currency, string $token): array
    {
        $this->client->setIdempotencyKey($token);

        try {
            $refund = $this->client->paymentRefunds->createForId($target, [
                'amount' => ['currency' => $currency, 'value' => Money::format($amountCent, $currency)],
                'metadata' => ['payments_refund' => $token],
            ]);
        } finally {
            $this->client->resetIdempotencyKey();
        }
        if (empty($refund->id) || ! in_array($refund->status, ['queued', 'pending', 'processing', 'refunded'], true)) {
            throw new ProviderUnavailable('Mollie did not confirm the refund request.');
        }

        return ['reference' => $refund->id, 'completed' => $refund->status === 'refunded'];
    }
}
