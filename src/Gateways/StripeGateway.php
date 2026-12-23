<?php

namespace Goldnead\StatamicPayments\Gateways;

use Goldnead\StatamicPayments\Contracts\ClosesCheckout;
use Goldnead\StatamicPayments\Contracts\ListsSubscriptions;
use Goldnead\StatamicPayments\Contracts\PausesSubscriptions;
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
use Goldnead\StatamicPayments\Support\RefundRejected;
use Goldnead\StatamicPayments\Support\RejectedKey;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\StatamicPayments\Support\RemoteSubscription;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Stripe, behind the same seam as Mollie.
 *
 * `SubscriptionGateway` extends `FollowUpGateway` extends `PaymentGateway`, so
 * declaring the one satisfies all three — no fourth contract was added for this
 * provider, which was the point of cutting them the way they are cut.
 *
 * **No SDK.** `stripe/stripe-php` would be a second HTTP client, a second
 * retry policy and a dependency on every site that only ever wanted Mollie, in
 * exchange for form-encoding a handful of requests. Laravel's client is already
 * here, its `asForm()` encoding is exactly the bracket syntax Stripe's API
 * reads, and `Http::fake()` plus `stripe/stripe-mock` give a better test than a
 * mocked SDK would: the wire format is checked, not a method call.
 *
 * **Amounts never touch a hard-coded 100.** Stripe bills in the smallest unit
 * of the currency and, like this package since 1.11.0, knows that not every
 * currency has two decimal places. {@see Money} owns that table; this class
 * only converts through it, in one place, without floats.
 *
 * **Tax is not Stripe's here.** No Stripe Tax, no `automatic_tax`. The rates
 * live in `statamic-invoices` and stay there — two systems with an opinion
 * about the same VAT rate is two invoices that disagree.
 *
 * **Which payment methods appear is the Stripe account's business**, exactly as
 * it is Mollie's. No method picker, no wallet buttons, nothing set here.
 */
class StripeGateway implements ClosesCheckout, ListsSubscriptions, PausesSubscriptions, ReadsCardExpiry, RefundGateway, RefundHistory, SubscriptionGateway, UpdatesSubscriptions
{
    /**
     * Pinned, so Stripe changing its default shape is a decision and not a Tuesday.
     *
     * **Two reads are load-bearing on this number**, and both moved in
     * `2025-03-31.basil`: `invoice.subscription` (which tells a cycle payment
     * which agreement it belongs to) and `charge.invoice` (which finds the row
     * for a dispute on a renewal). Both were relocated under
     * `invoice.parent.subscription_details.subscription`.
     *
     * A missing key is not an error — it reads as null — so raising this
     * constant without following those two would make Stripe renewals quietly
     * stop being recognised. {@see fetchInvoice()} and {@see invoiceForCharge()}.
     */
    public const API_VERSION = '2024-06-20';

    public function __construct(
        protected string $key = '',
        protected string $base = 'https://api.stripe.com',
    ) {}

    public function provider(): string
    {
        return 'stripe';
    }

    public function supportsFollowUp(): bool
    {
        return true;
    }

    public function supportsSubscriptions(): bool
    {
        return true;
    }

    // ---------------------------------------------------------------- payments

    /**
     * A hosted Checkout Session — Stripe's equivalent of Mollie's hosted page.
     *
     * The payload arrives in this package's own shape, the one `Checkout` built
     * for Mollie: an amount as currency plus decimal string, a description, a
     * return URL, metadata. Translating it here rather than reshaping the
     * caller is the whole reason the seam exists.
     *
     * `webhookUrl` is accepted and ignored, and that is worth saying out loud:
     * Stripe has no per-payment webhook. The endpoint is registered once in the
     * Stripe dashboard, which is why the signing secret is configuration.
     */
    public function createPayment(array $payload): CheckoutSession
    {
        $currency = $this->currency($payload);

        $form = [
            'mode' => 'payment',
            'success_url' => (string) ($payload['redirectUrl'] ?? ''),
            'cancel_url' => (string) ($payload['cancelUrl'] ?? $payload['redirectUrl'] ?? ''),
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $this->minorUnits($payload['amount']['value'] ?? '0', $currency),
                    'product_data' => ['name' => $this->description($payload)],
                ],
            ]],
        ];

        if ($metadata = $this->metadata($payload)) {
            $form['metadata'] = $metadata;
        }

        if (is_string($payload['customerId'] ?? null) && $payload['customerId'] !== '') {
            $form['customer'] = $payload['customerId'];
        } elseif (filter_var($email = $payload['metadata']['email'] ?? null, FILTER_VALIDATE_EMAIL)) {
            // Typed once at our checkout already. Validated, because Stripe
            // refuses the whole session over an address it does not like.
            $form['customer_email'] = $email;
        }

        if (is_array($shipping = $payload['shippingAddress'] ?? null)) {
            $form['payment_intent_data']['shipping'] = [
                'name' => implode(', ', array_filter([
                    $shipping['organizationName'] ?? null,
                    trim(($shipping['givenName'] ?? '').' '.($shipping['familyName'] ?? '')),
                ])),
                'address' => array_filter([
                    'line1' => $shipping['streetAndNumber'],
                    'line2' => $shipping['streetAdditional'] ?? null,
                    'postal_code' => $shipping['postalCode'],
                    'city' => $shipping['city'],
                    'country' => $shipping['country'],
                ], 'is_string'),
            ];
        }

        // The mandate, in Stripe's vocabulary. `sequenceType: first` is what
        // this package says when the buyer agreed to be charged again; Stripe
        // calls it keeping the payment method for later use off-session.
        if (($payload['sequenceType'] ?? null) === 'first') {
            $form['payment_intent_data']['setup_future_usage'] = 'off_session';
        }

        // The same request gets the same session back. The form is part of the
        // key because Stripe answers 400 when a key returns with a different
        // body, and a signed return URL differs from one attempt to the next.
        $key = is_string($payload['idempotencyKey'] ?? null)
            ? hash('sha256', $payload['idempotencyKey'].json_encode($form))
            : null;

        $session = $this->post('/v1/checkout/sessions', $form, $key);

        $url = (string) ($session['url'] ?? '');

        if ($url === '') {
            // Stripe returns no URL for a session it will not host — an amount
            // below the minimum, a currency the account cannot take. Sending
            // the buyer to an empty string would be a blank page instead of an
            // error, which is the shape of failure this package refuses.
            throw new RuntimeException('statamic-payments: Stripe created a checkout session without a URL to send the buyer to.');
        }

        return new CheckoutSession(
            providerId: (string) ($session['id'] ?? ''),
            checkoutUrl: $url,
        );
    }

    /** @see https://docs.stripe.com/api/checkout/sessions/expire */
    public function closeCheckout(string $providerId): void
    {
        if (! str_starts_with($providerId, 'cs_')) {
            return;
        }

        try {
            $this->post('/v1/checkout/sessions/'.rawurlencode($providerId).'/expire', []);
        } catch (ProviderUnavailable $e) {
            throw $e;
        } catch (RuntimeException) {
            // Not open any more: paid, or expired by itself. The session says which.
        }
    }

    /**
     * What Stripe says this payment really is.
     *
     * Three kinds of id reach this method, and each is a different object:
     * `cs_` a Checkout Session (a first payment), `in_` an invoice (a
     * subscription cycle Stripe charged on its own), `pi_` a PaymentIntent (a
     * follow-up charged off-session). Anything else is refused rather than
     * guessed at — a wrong guess here would ask Stripe about somebody else's
     * object.
     */
    public function fetch(string $providerId): RemotePayment
    {
        return match (true) {
            str_starts_with($providerId, 'cs_') => $this->fetchSession($providerId),
            str_starts_with($providerId, 'in_') => $this->fetchInvoice($providerId),
            str_starts_with($providerId, 'pi_') => $this->fetchIntent($providerId),
            default => throw new RuntimeException("statamic-payments: [{$providerId}] is not an id Stripe would know."),
        };
    }

    protected function fetchSession(string $id): RemotePayment
    {
        $session = $this->get("/v1/checkout/sessions/{$id}", [
            'expand' => ['payment_intent', 'payment_intent.payment_method'],
        ]);

        $intent = is_array($session['payment_intent'] ?? null) ? $session['payment_intent'] : [];
        $method = is_array($intent['payment_method'] ?? null) ? $intent['payment_method'] : [];
        $card = is_array($method['card'] ?? null) ? $method['card'] : [];

        return new RemotePayment(
            providerId: $id,
            status: $this->normaliseSession($session),
            metadata: $this->readMetadata($session),
            email: $this->firstString([
                $session['customer_details']['email'] ?? null,
                $session['customer_email'] ?? null,
            ]),
            // Only ever set where Stripe itself says this session opened an
            // agreement. A caller cannot assert it: this is Stripe's answer.
            subscriptionId: $this->firstString([$session['subscription'] ?? null]),
            country: $this->country([
                $session['customer_details']['address']['country'] ?? null,
                $card['country'] ?? null,
            ]),
            cardLast4: $this->last4($card['last4'] ?? null),
            cardLabel: $this->cardLabel($card['brand'] ?? null),
            // Stripe's mandate is the PaymentMethod. It is what a later
            // off-session charge names, and the four digits above are its own.
            mandateId: $this->firstString([$method['id'] ?? null]),
            name: $this->firstString([$session['customer_details']['name'] ?? null]),
        );
    }

    protected function fetchInvoice(string $id): RemotePayment
    {
        $invoice = $this->get("/v1/invoices/{$id}");

        // `total` und nicht `amount_paid`.
        //
        // `total` ist, was die Rechnung wert ist: Positionen minus Rabatte plus
        // Steuer. `amount_paid` ist, was davon per Karte kam — eine Rechnung,
        // die aus dem Guthaben des Kunden beglichen wurde, steht dort auf null
        // und ist trotzdem ein voller Zyklus. Ueber den Betrag entscheidet die
        // Rechnung, nicht der Weg des Geldes.
        //
        // Fehlt das Feld, bleibt es `null`: das heisst „Stripe hat nichts
        // gesagt", und geerbt wird dann weiter wie bisher. Nur eine Zahl, die
        // wirklich dasteht, zaehlt — sonst waere jede unvollstaendige Antwort
        // eine Rechnung ueber null Euro.
        $total = $invoice['total'] ?? null;

        return new RemotePayment(
            providerId: $id,
            status: $this->normaliseInvoice((string) ($invoice['status'] ?? '')),
            metadata: $this->readMetadata($invoice),
            email: $this->firstString([$invoice['customer_email'] ?? null]),
            subscriptionId: $this->firstString([$invoice['subscription'] ?? null]),
            amountCent: is_int($total) ? $total : null,
        );
    }

    protected function fetchIntent(string $id): RemotePayment
    {
        $intent = $this->get("/v1/payment_intents/{$id}", ['expand' => ['payment_method']]);

        $method = is_array($intent['payment_method'] ?? null) ? $intent['payment_method'] : [];
        $card = is_array($method['card'] ?? null) ? $method['card'] : [];

        return new RemotePayment(
            providerId: $id,
            status: $this->normaliseIntent(
                (string) ($intent['status'] ?? ''),
                // The same discriminator as on a Checkout Session, and for the
                // same reason: a follow-up charge that Stripe refused sits at
                // `requires_payment_method` exactly like one nobody has paid
                // yet. Without the error, an off-session charge that was
                // declined would stay `open` for ever — no `PaymentFailed`, and
                // an upsell that looks like it is still going through.
                ($intent['last_payment_error'] ?? null) !== null,
            ),
            metadata: $this->readMetadata($intent),
            email: $this->firstString([$intent['receipt_email'] ?? null]),
            country: $this->country([$card['country'] ?? null]),
            cardLast4: $this->last4($card['last4'] ?? null),
            cardLabel: $this->cardLabel($card['brand'] ?? null),
            mandateId: $this->firstString([$method['id'] ?? null]),
        );
    }

    /**
     * The Checkout Session that paid for a given PaymentIntent.
     *
     * Used by the webhook when Stripe announces a refund: a refund names a
     * charge and a charge names an intent, but the row here was stamped with
     * the session id. Asked of Stripe rather than reconstructed locally, for
     * the usual reason — the caller is not an authority on which order this is.
     */
    public function sessionIdForIntent(string $intentId): ?string
    {
        $list = $this->get('/v1/checkout/sessions', ['payment_intent' => $intentId, 'limit' => 1]);

        $first = $list['data'][0]['id'] ?? null;

        return is_string($first) && $first !== '' ? $first : null;
    }

    /**
     * Every refund on a charge, as amount and provider reference.
     *
     * Asked of Stripe rather than read out of the webhook body. A charge in an
     * event carries at most its first ten refunds, and `amount_refunded` is a
     * running total — booking that would count the first refund a second time
     * when the second one arrives.
     *
     * @return list<array{id:string,amount:int,token?:string,pending?:bool,failed?:bool}>
     */
    public function refundsFor(string $chargeId, bool $includeUnsettled = false): array
    {
        $query = [str_starts_with($chargeId, 'pi_') ? 'payment_intent' : 'charge' => $chargeId, 'limit' => 100];
        $refunds = [];
        $seen = [];
        do {
            $list = $this->get('/v1/refunds', $query);
            if (! is_array($list['data'] ?? null)) {
                throw new ProviderUnavailable('Missing Stripe refund list.');
            }
            $cursor = null;
            foreach ($list['data'] as $refund) {
                $id = $refund['id'] ?? null;
                $amount = $refund['amount'] ?? null;
                $status = $refund['status'] ?? null;
                if (! is_string($id) || $id === '' || ! is_int($amount) || $amount <= 0) {
                    if ($includeUnsettled) {
                        throw new ProviderUnavailable('Invalid Stripe refund.');
                    }

                    continue;
                }
                $cursor = $id;
                $row = ['id' => $id, 'amount' => $amount];
                if ($status !== 'succeeded') {
                    if (! $includeUnsettled) {
                        continue;
                    }
                    $row[in_array($status, ['failed', 'canceled'], true) ? 'failed' : 'pending'] = true;
                }
                if (is_string($token = $refund['metadata']['payments_refund'] ?? null)) {
                    $row['token'] = $token;
                }
                $refunds[] = $row;
            }
            if (empty($list['has_more'])) {
                break;
            }
            if (! $cursor || isset($seen[$cursor])) {
                throw new ProviderUnavailable('Incomplete Stripe refund list.');
            }
            $seen[$cursor] = true;
            $query['starting_after'] = $cursor;
        } while (true);

        return $refunds;
    }

    /**
     * The invoice a charge paid, if it paid one.
     *
     * A subscription cycle's row is stamped with the invoice id (`in_…`), not
     * with a Checkout Session and not with the PaymentIntent. Without this a
     * dispute on a renewal charge matches no row at all — and renewals are
     * exactly the population a dunning release is about.
     */
    public function invoiceForCharge(string $chargeId): ?string
    {
        $charge = $this->get("/v1/charges/{$chargeId}");

        $invoice = $charge['invoice'] ?? null;
        $invoice = is_array($invoice) ? ($invoice['id'] ?? null) : $invoice;

        return is_string($invoice) && $invoice !== '' ? $invoice : null;
    }

    // ----------------------------------------------------------- follow-up

    public function rememberBuyer(array $buyer): string
    {
        $customer = $this->post('/v1/customers', array_filter([
            'name' => $this->firstString([$buyer['name'] ?? null]),
            'email' => $this->firstString([$buyer['email'] ?? null]),
        ], fn ($value) => $value !== null));

        return (string) ($customer['id'] ?? '');
    }

    /**
     * Charge a buyer who is not on the page any more.
     *
     * `off_session` plus `confirm` is Stripe's own name for exactly what
     * `chargeAgain()` describes. A `mandateId` in the payload pins the payment
     * method — the offer page named one card, and Stripe must not reach for
     * another. Absent, Stripe picks the customer's default, which is the
     * documented behaviour of leaving the key out.
     */
    public function chargeAgain(string $customerReference, array $payload): RemotePayment
    {
        $currency = $this->currency($payload);

        $form = [
            'amount' => $this->minorUnits($payload['amount']['value'] ?? '0', $currency),
            'currency' => $currency,
            'customer' => $customerReference,
            'description' => $this->description($payload),
            'off_session' => 'true',
            'confirm' => 'true',
        ];

        if ($metadata = $this->metadata($payload)) {
            $form['metadata'] = $metadata;
        }

        // Present means present. A blank or whitespace-only value is a caller
        // mistake, not an instruction, and sending it on would have Stripe
        // reject the charge with a message about an empty payment method.
        if ($mandate = $this->firstString([$payload['mandateId'] ?? null])) {
            $form['payment_method'] = $mandate;
        }

        $key = is_string($payload['idempotencyKey'] ?? null) ? $payload['idempotencyKey'] : null;
        $intent = $this->post('/v1/payment_intents', $form, $key);

        return $this->fetchIntent((string) ($intent['id'] ?? ''));
    }

    // -------------------------------------------------------- subscriptions

    /**
     * An agreement on a rhythm.
     *
     * The first instalment has already been taken by `Checkout`, so the
     * agreement starts one interval later: `trial_end` is Stripe's way of
     * saying "do not bill until then", and `proration_behavior=none` keeps it
     * from inventing a part-period charge on the way. `cancel_at` ends a plan
     * with a fixed number of instalments — Stripe has no `times`.
     */
    public function createSubscription(string $customerReference, array $payload): RemoteSubscription
    {
        $currency = $this->currency($payload);
        [$unit, $count] = $this->interval((string) ($payload['interval'] ?? ''));

        $start = isset($payload['startDate']) && is_string($payload['startDate']) && $payload['startDate'] !== ''
            ? Carbon::parse($payload['startDate'])
            : Carbon::now();

        $form = [
            'customer' => $customerReference,
            'items' => [[
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $this->minorUnits($payload['amount']['value'] ?? '0', $currency),
                    'recurring' => ['interval' => $unit, 'interval_count' => $count],
                    // An id, not an inline `product_data`. A Checkout Session
                    // accepts the latter; a subscription item does not, and
                    // Stripe answers 400 for it. Found against stripe-mock, not
                    // by reading — see StripeMockTest.
                    'product' => $this->productFor($this->description($payload)),
                ],
            ]],
            'off_session' => 'true',
            'proration_behavior' => 'none',
            // Stripe may need a further action on the first invoice. Refusing
            // to create the agreement in that case would lose the row that was
            // already written; `Subscriptions` reads the state back afterwards.
            'payment_behavior' => 'allow_incomplete',
        ];

        if ($start->isFuture()) {
            $form['trial_end'] = $start->getTimestamp();
        }

        $times = $payload['times'] ?? null;

        if (is_int($times) && $times > 0) {
            $form['cancel_at'] = $this->after($start, $unit, $count * $times)->getTimestamp();
        }

        if ($mandate = $this->firstString([$payload['mandateId'] ?? null])) {
            $form['default_payment_method'] = $mandate;
        }

        if ($metadata = $this->metadata($payload)) {
            $form['metadata'] = $metadata;
        }

        // `idempotencyKey` is this package's word for "one request"; Stripe
        // reads it as a header and never as a form field.
        $key = is_string($payload['idempotencyKey'] ?? null) ? $payload['idempotencyKey'] : null;

        return $this->asRemoteSubscription($this->post('/v1/subscriptions', $form, $key));
    }

    /**
     * The Stripe product a subscription's price hangs off.
     *
     * ponytail: one product per agreement, created as it is needed. Stripe has
     * no upsert by name, so reusing one would mean a lookup, a cache and a
     * decision about what to do when two agreements race — for a row in a
     * dashboard nobody bills against. Give it a catalogue-keyed lookup if the
     * Stripe product list ever needs to stay tidy.
     */
    protected function productFor(string $name): string
    {
        $product = $this->post('/v1/products', ['name' => $name]);

        $id = $product['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw new RuntimeException('statamic-payments: Stripe created a product without an id to price against.');
        }

        return $id;
    }

    /**
     * Stop one.
     *
     * Stripe refuses to cancel an agreement that is already cancelled. That is
     * the outcome the caller wanted, so the state is read back and returned
     * instead of thrown — a second cancel click must not look like a failure.
     * Only a refusal that leaves the thing *running* is an error.
     */
    public function cancelSubscription(string $customerReference, string $subscriptionId): RemoteSubscription
    {
        $this->guardOwnership($customerReference, $subscriptionId);

        try {
            return $this->asRemoteSubscription($this->delete("/v1/subscriptions/{$subscriptionId}"));
        } catch (RuntimeException $e) {
            $remote = $this->fetchSubscription($customerReference, $subscriptionId);

            if ($remote->isLive()) {
                throw $e;
            }

            return $remote;
        }
    }

    public function fetchSubscription(string $customerReference, string $subscriptionId): RemoteSubscription
    {
        $subscription = $this->get("/v1/subscriptions/{$subscriptionId}");

        $this->assertBelongsTo($subscription, $customerReference, $subscriptionId);

        return $this->asRemoteSubscription($subscription);
    }

    /** Every agreement of this customer (one page of 100 is plenty for one buyer). */
    public function subscriptionsFor(string $customerReference): array
    {
        $list = $this->get('/v1/subscriptions', ['customer' => $customerReference, 'status' => 'all', 'limit' => 100]);

        return array_values(array_map(
            fn (array $subscription) => $this->asRemoteSubscription($subscription),
            array_filter((array) ($list['data'] ?? []), 'is_array'),
        ));
    }

    // ------------------------------------------------ pause, change, card

    /**
     * Pause the charges, keeping the agreement.
     *
     * `pause_collection[behavior]=void`: Stripe keeps the billing rhythm and
     * voids every invoice of the pause, so nothing is owed for it afterwards and
     * the next real charge falls on the old billing day. `resumes_at` lets
     * Stripe end the pause by itself; this package also resumes on that date
     * from its own schedule, and resuming twice is harmless.
     */
    public function pauseSubscription(string $customerReference, string $subscriptionId, ?Carbon $resumesAt = null): RemoteSubscription
    {
        $this->guardOwnership($customerReference, $subscriptionId);

        $form = ['pause_collection' => ['behavior' => 'void']];

        if ($resumesAt !== null) {
            $form['pause_collection']['resumes_at'] = $resumesAt->getTimestamp();
        }

        return $this->asRemoteSubscription($this->post("/v1/subscriptions/{$subscriptionId}", $form));
    }

    /** An empty `pause_collection` is Stripe's way of removing it. */
    public function resumeSubscription(string $customerReference, string $subscriptionId): RemoteSubscription
    {
        $this->guardOwnership($customerReference, $subscriptionId);

        return $this->asRemoteSubscription($this->post("/v1/subscriptions/{$subscriptionId}", ['pause_collection' => '']));
    }

    /**
     * A new price on the agreement's one item, from the next invoice on.
     *
     * `proration_behavior=none`, as at creation: the difference for the current
     * period is this package's to charge (see `Contracts\UpdatesSubscriptions`),
     * and Stripe inventing a second one would bill the buyer twice.
     */
    public function updateSubscription(string $customerReference, string $subscriptionId, array $payload): RemoteSubscription
    {
        $current = $this->get("/v1/subscriptions/{$subscriptionId}");
        $this->assertBelongsTo($current, $customerReference, $subscriptionId);

        $item = $current['items']['data'][0] ?? null;
        $itemId = is_array($item) ? ($item['id'] ?? null) : null;
        $recurring = is_array($item) ? ($item['price']['recurring'] ?? null) : null;

        if (! is_string($itemId) || $itemId === '' || ! is_array($recurring)) {
            throw new RuntimeException("statamic-payments: the Stripe agreement [{$subscriptionId}] has no item to put a new price on.");
        }

        $currency = $this->currency($payload);

        return $this->asRemoteSubscription($this->post("/v1/subscriptions/{$subscriptionId}", [
            'items' => [[
                'id' => $itemId,
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $this->minorUnits($payload['amount']['value'] ?? '0', $currency),
                    'recurring' => [
                        'interval' => (string) ($recurring['interval'] ?? 'month'),
                        'interval_count' => (int) ($recurring['interval_count'] ?? 1),
                    ],
                    'product' => $this->productFor($this->description($payload)),
                ],
            ]],
            'proration_behavior' => 'none',
        ]));
    }

    /**
     * The expiry of the newest card on file for this customer.
     *
     * The newest, because a buyer who replaced the card in the portal has two
     * and the old one is the one about to expire. Stripe lists newest first.
     */
    public function cardExpiry(string $customerReference): ?Carbon
    {
        $list = $this->get("/v1/customers/{$customerReference}/payment_methods", ['type' => 'card', 'limit' => 1]);
        $card = $list['data'][0]['card'] ?? null;

        if (! is_array($card) || ! is_numeric($card['exp_month'] ?? null) || ! is_numeric($card['exp_year'] ?? null)) {
            return null;
        }

        return Carbon::create((int) $card['exp_year'], (int) $card['exp_month'], 1)?->endOfMonth()->startOfDay();
    }

    /**
     * That this agreement is this customer's.
     *
     * The contract passes the customer with every subscription call and says
     * why: an id on its own would let a mixed-up value reach into somebody
     * else's account. Mollie enforces it by routing the call through the
     * customer; Stripe's subscription endpoints do not, so it is enforced here.
     */
    protected function guardOwnership(string $customerReference, string $subscriptionId): void
    {
        $this->assertBelongsTo($this->get("/v1/subscriptions/{$subscriptionId}"), $customerReference, $subscriptionId);
    }

    /** @param  array<string, mixed>  $subscription */
    protected function assertBelongsTo(array $subscription, string $customerReference, string $subscriptionId): void
    {
        $owner = $subscription['customer'] ?? null;
        $owner = is_array($owner) ? ($owner['id'] ?? null) : $owner;

        if (is_string($owner) && $owner !== '' && $owner !== $customerReference) {
            throw new RuntimeException("statamic-payments: the agreement [{$subscriptionId}] does not belong to [{$customerReference}].");
        }
    }

    /** @param  array<string, mixed>  $subscription */
    protected function asRemoteSubscription(array $subscription): RemoteSubscription
    {
        $next = $subscription['current_period_end'] ?? null;
        $status = $this->normaliseSubscription((string) ($subscription['status'] ?? ''));

        // A paused collection leaves Stripe's status on `active`. Read as
        // running, a paused agreement would look charged on every screen.
        if ($status === Subscription::STATUS_ACTIVE && ! empty($subscription['pause_collection'])) {
            $status = Subscription::STATUS_PAUSED;
        }

        return new RemoteSubscription(
            providerId: (string) ($subscription['id'] ?? ''),
            status: $status,
            nextPaymentAt: is_int($next) || (is_string($next) && $next !== '')
                ? Carbon::createFromTimestampUTC((int) $next)->toIso8601String()
                : null,
            // Stripe does not count instalments on the agreement, and this
            // package only ever reads the count for display. A guess would be
            // worse than nothing.
            timesCharged: null,
            meta: $this->readMetadata($subscription),
        );
    }

    // ------------------------------------------------------------ vocabulary

    /**
     * Stripe's subscription words, mapped to ours.
     *
     * Same rule as Mollie's: anything unknown lands on `suspended`, never on
     * `active`. Treating an agreement nobody recognises as running is how
     * access stays open after a card stopped working.
     *
     * `completed` has no Stripe equivalent and is not invented: a fixed-length
     * plan reaches its `cancel_at` and Stripe calls the result `canceled`.
     * Both are non-live here, so nothing downstream reads it differently.
     */
    protected function normaliseSubscription(string $status): string
    {
        $known = match ($status) {
            'active', 'trialing' => Subscription::STATUS_ACTIVE,
            'incomplete' => Subscription::STATUS_PENDING,
            'canceled', 'cancelled', 'incomplete_expired' => Subscription::STATUS_CANCELLED,
            'past_due', 'unpaid', 'paused' => Subscription::STATUS_SUSPENDED,
            default => null,
        };

        if ($known === null) {
            Log::warning('statamic-payments: unknown Stripe subscription status, treated as suspended.', ['status' => $status]);

            return Subscription::STATUS_SUSPENDED;
        }

        return $known;
    }

    /**
     * A Checkout Session's three words, read together.
     *
     * `payment_status` is the one that says whether money moved; `status` says
     * whether the buyer is still on the page. Read separately, either one alone
     * gets an order wrong: a `complete` session can be unpaid, and an `open`
     * one is simply somebody still typing.
     *
     * **The third word is the PaymentIntent's**, and it is what tells a failure
     * apart from a wait. SEPA, Sofort and the other delayed methods leave the
     * page complete and the payment unpaid for days, and then either settle or
     * do not. Both outcomes look identical at the session level — Stripe
     * announces the difference as an event type
     * (`checkout.session.async_payment_failed`), and a webhook's own claim about
     * what happened is exactly what this package refuses to believe.
     *
     * So the intent is asked instead, on the object that was fetched anyway:
     * `requires_payment_method` **with a `last_payment_error`** on a completed
     * session is a payment that was attempted and refused. Without the error it
     * is a session nobody has paid yet, which is an ordinary `open`.
     *
     * Left as `open`, a failed direct debit sat in the till for ever: no
     * fulfilment, no failure, no `PaymentFailed` for anything downstream to
     * react to, and an order that looks like it is still coming.
     *
     * @param  array<string, mixed>  $session
     */
    protected function normaliseSession(array $session): string
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $status = (string) ($session['status'] ?? '');

        if ($payment === 'paid' || $payment === 'no_payment_required') {
            return Payment::STATUS_PAID;
        }

        if ($status === 'complete' && ($settled = $this->settledLate($session))) {
            return $settled;
        }

        return match ($status) {
            'expired' => Payment::STATUS_EXPIRED,
            'open', 'complete' => Payment::STATUS_OPEN,
            default => $this->unknown('checkout session status', $status.'/'.$payment),
        };
    }

    /**
     * What became of a delayed payment, read off the intent.
     *
     * Null where the intent says nothing decisive — then the session's own
     * words stand and the answer is `open`. Never `paid`: a session that got
     * here is one `payment_status` already said was not paid, and an intent
     * cannot overrule that.
     *
     * @param  array<string, mixed>  $session
     */
    protected function settledLate(array $session): ?string
    {
        $intent = is_array($session['payment_intent'] ?? null) ? $session['payment_intent'] : [];

        if ($intent === []) {
            // Not expanded, or a session without one. `fetchSession()` always
            // expands it; another caller might not, and guessing from an id
            // string would be worse than saying nothing.
            return null;
        }

        $status = (string) ($intent['status'] ?? '');
        $failed = ($intent['last_payment_error'] ?? null) !== null;

        if ($status === 'requires_payment_method') {
            // Attempted and refused. Without the error this is simply a session
            // whose buyer has not paid yet.
            return $failed ? Payment::STATUS_FAILED : null;
        }

        if ($status === 'canceled') {
            return Payment::STATUS_CANCELED;
        }

        // Words that mean "wait", and are supposed to land on `open`.
        if (in_array($status, ['processing', 'requires_confirmation', 'requires_action', 'requires_capture', 'succeeded'], true)) {
            return null;
        }

        // Anything else on a completed session is a word this package has not
        // met, on the one object that decides whether a delayed payment worked.
        // It still lands on `open`, which is the safe answer — but silently
        // would mean Stripe could add a status and change what happens here
        // with nothing to find afterwards.
        Log::warning('statamic-payments: unknown Stripe payment intent status on a completed session, treated as open.', [
            'status' => $status,
            'intent' => $intent['id'] ?? null,
        ]);

        return null;
    }

    protected function normaliseInvoice(string $status): string
    {
        return match ($status) {
            'paid' => Payment::STATUS_PAID,
            'open', 'draft' => Payment::STATUS_OPEN,
            'void' => Payment::STATUS_CANCELED,
            'uncollectible' => Payment::STATUS_FAILED,
            default => $this->unknown('invoice status', $status),
        };
    }

    /**
     * A PaymentIntent's word, with the same failure discriminator as a session.
     *
     * `$refused` is whether Stripe left a `last_payment_error` on it. That is
     * the only thing separating "this charge was declined" from "nobody has
     * paid yet" — both sit at `requires_payment_method`, and on an off-session
     * follow-up charge the first is the only one that can happen.
     */
    protected function normaliseIntent(string $status, bool $refused = false): string
    {
        if ($status === 'requires_payment_method' && $refused) {
            return Payment::STATUS_FAILED;
        }

        return match ($status) {
            'succeeded' => Payment::STATUS_PAID,
            'canceled', 'cancelled' => Payment::STATUS_CANCELED,
            'requires_payment_method', 'requires_confirmation', 'requires_action', 'requires_capture', 'processing' => Payment::STATUS_OPEN,
            default => $this->unknown('payment intent status', $status),
        };
    }

    /**
     * A word this package has not met.
     *
     * `open` is the safe landing — never `paid`, which would deliver an order
     * nobody paid for, and never `failed`, which would cancel one that is
     * merely pending. Logged, because otherwise Stripe adding a status would
     * change what this package does and leave no trace.
     */
    protected function unknown(string $kind, string $status): string
    {
        Log::warning("statamic-payments: unknown Stripe {$kind}, treated as open.", ['status' => $status]);

        return Payment::STATUS_OPEN;
    }

    // ---------------------------------------------------------------- webhook

    /**
     * That a webhook body really came from Stripe.
     *
     * Mollie is not signed and does not need to be — its webhook carries an id
     * and nothing else, and the status is fetched afterwards. Stripe's carries
     * the whole object, so an unsigned endpoint would be a way to hand this
     * package a forged event. Verified before anything else is read.
     *
     * Stripe's scheme, in full: the header is `t=<unix>,v1=<hex>[,v1=<hex>]`,
     * the signed payload is `t` and the raw body joined by a dot, and the
     * comparison is HMAC-SHA256 under the endpoint's signing secret. Compared
     * with `hash_equals`, because a `===` on a MAC leaks its own answer through
     * how long it takes to say no.
     *
     * The timestamp is checked too. Without it a body captured once could be
     * replayed for ever, and a signature that never expires is a signature that
     * only has to leak once.
     */
    public static function verifySignature(string $payload, ?string $header, string $secret, int $toleranceSeconds = 300): bool
    {
        if ($header === null || $header === '' || $secret === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            [$name, $value] = $pair;

            if ($name === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            }

            if ($name === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        if (abs(Carbon::now()->getTimestamp() - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ money

    /**
     * A decimal string as Stripe wants it: an integer of minor units.
     *
     * Parsed as text, not through a float. `(int) round(19.99 * 100)` is 1999
     * on most inputs and 1998 on the one that matters, and the difference is a
     * cent that disappears from somebody's takings without a trace.
     *
     * How many places a currency has comes from {@see Money} — the same table
     * that formats the amount on the way out — so the yen keeps its zero and
     * the dinar its three.
     */
    protected function minorUnits(string|int|float $value, string $currency): int
    {
        try {
            return Money::toMinorUnits($value, $currency);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException("statamic-payments: [{$value}] is not an amount Stripe could be given.", 0, $e);
        }
    }

    /** @param  array<string, mixed>  $payload */
    protected function currency(array $payload): string
    {
        $currency = $payload['amount']['currency'] ?? $payload['currency'] ?? '';

        return strtolower(trim((string) $currency));
    }

    /** @param  array<string, mixed>  $payload */
    protected function description(array $payload): string
    {
        $description = trim((string) ($payload['description'] ?? ''));

        // Stripe rejects an empty product name outright, and a checkout that
        // died on a missing label would be an error on the buyer's screen for
        // something nobody can see.
        return $description === '' ? __('statamic-payments::messages.order') : mb_substr($description, 0, 250);
    }

    /**
     * Metadata Stripe will accept.
     *
     * Strings only, and short ones: Stripe takes at most 50 keys, 40 characters
     * per key and 500 per value, and rejects the whole request over one that is
     * too long. A nested array — which this package does put in metadata — would
     * be rejected as well, so it is dropped rather than flattened into
     * something a reader would have to guess at.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    protected function metadata(array $payload): array
    {
        $metadata = $payload['metadata'] ?? null;

        if (! is_array($metadata)) {
            return [];
        }

        $clean = [];

        foreach ($metadata as $key => $value) {
            if (! is_scalar($value) || $value === '') {
                continue;
            }

            $clean[mb_substr((string) $key, 0, 40)] = mb_substr((string) $value, 0, 500);

            if (count($clean) >= 50) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    protected function readMetadata(array $object): array
    {
        $metadata = $object['metadata'] ?? null;

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * Stripe's `month` plus a count, out of this package's `3 months`.
     *
     * @return array{0: string, 1: int}
     */
    protected function interval(string $interval): array
    {
        if (preg_match('/^(\d+)\s*(day|week|month|year)s?$/i', trim($interval), $m) !== 1) {
            throw new RuntimeException("statamic-payments: [{$interval}] is not a rhythm Stripe could be given.");
        }

        return [strtolower($m[2]), max(1, (int) $m[1])];
    }

    protected function after(Carbon $start, string $unit, int $count): Carbon
    {
        // `addMonthsNoOverflow`, for the reason `Subscriptions` gives: adding a
        // month to the 31st of January otherwise lands in March and every
        // later billing date is wrong by the same jump.
        return match ($unit) {
            'day' => $start->copy()->addDays($count),
            'week' => $start->copy()->addWeeks($count),
            'year' => $start->copy()->addYearsNoOverflow($count),
            default => $start->copy()->addMonthsNoOverflow($count),
        };
    }

    // ------------------------------------------------------------------ shape

    /** @param  array<int, mixed>  $candidates */
    protected function firstString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /** @param  array<int, mixed>  $candidates */
    protected function country(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match('/^[A-Za-z]{2}$/', $candidate) === 1) {
                return strtoupper($candidate);
            }
        }

        return null;
    }

    /** Four digits or nothing, so nothing that could pass for a card number is stored. */
    protected function last4(mixed $candidate): ?string
    {
        return is_string($candidate) && preg_match('/^\d{4}$/', $candidate) === 1 ? $candidate : null;
    }

    /** Stripe says `mastercard`; a buyer reads „Mastercard". */
    protected function cardLabel(mixed $candidate): ?string
    {
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }

        return mb_substr(ucwords(str_replace('_', ' ', $candidate)), 0, 32);
    }

    // ------------------------------------------------------------------- wire

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function get(string $path, array $query = []): array
    {
        return $this->send(fn () => $this->client()->get($path, $query), 'GET '.$path);
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    protected function post(string $path, array $form, ?string $idempotencyKey = null): array
    {
        return $this->send(
            fn () => $this->client()
                ->when($idempotencyKey !== null, fn ($client) => $client->withHeaders(['Idempotency-Key' => $idempotencyKey]))
                ->asForm()
                ->post($path, $form),
            'POST '.$path,
        );
    }

    /** @return array<string, mixed> */
    protected function delete(string $path): array
    {
        return $this->send(fn () => $this->client()->delete($path), 'DELETE '.$path);
    }

    /**
     * The call, with a connection that never came up told apart from a refusal.
     *
     * A timeout or a refused connection throws before there is any response to
     * read, so `read()` never sees it. Left as a plain exception it would be
     * indistinguishable from "no such payment" one layer up — and that is the
     * distinction the whole retry behaviour hangs on.
     *
     * @param  callable(): Response  $call
     * @return array<string, mixed>
     */
    protected function send(callable $call, string $label): array
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("statamic-payments: Stripe could not be reached for [{$label}]: {$e->getMessage()}", 0, $e);
        }

        return $this->read($response, $label);
    }

    protected function client(): PendingRequest
    {
        if (trim($this->key) === '') {
            throw new RuntimeException('statamic-payments: no Stripe key is configured. Set STRIPE_KEY.');
        }

        return Http::baseUrl(rtrim($this->base, '/'))
            ->withToken($this->key)
            ->acceptJson()
            ->withHeaders(['Stripe-Version' => self::API_VERSION])
            // A provider that stops answering must fail, not hang: without
            // these the whole request sits on an open socket until PHP's own
            // limit, and the buyer sees a white page for thirty seconds.
            ->connectTimeout(10)
            ->timeout(20);
    }

    /**
     * Stripe's answer, or a refusal that says which call failed.
     *
     * A non-2xx is never read as an empty result. That is the failure this
     * package hunts: a gateway returning "nothing happened" for "the provider
     * refused" would let an unpaid order look like a pending one.
     *
     * @return array<string, mixed>
     */
    protected function read(Response $response, string $call): array
    {
        if ($response->failed()) {
            $message = (string) ($response->json('error.message') ?? $response->body());
            $status = $response->status();

            // Told apart on purpose. A 404 is an answer — this account does not
            // know that id — and there is nothing to gain by asking again. A
            // 5xx or a rate limit is not an answer at all, and a webhook that
            // treated it as one would burn its only delivery during an outage.
            if ($call === 'POST /v1/refunds' && $status >= 400 && $status < 500) {
                throw new RefundRejected('Stripe refused the refund.', $status);
            }

            if ($status >= 500 || $status === 429) {
                throw new ProviderUnavailable("statamic-payments: Stripe could not answer [{$call}] ({$status}): {$message}");
            }

            // Ein abgelehnter Schluessel (401, 403) ist ebenfalls keine Antwort
            // ueber die Sache, sondern ueber diese Seite. Als Ablehnung gelesen
            // macht `Fulfilment::fetch()` daraus „unbekannt", der Webhook sagt
            // 200, und nach einer Schluesselrotation wird niemand mehr
            // erfuellt. Fuer `Transport::isTransient()` heisst das: die Zeile
            // bleibt beansprucht und der naechste Durchlauf fragt nach, was
            // laut dort nur Warten kostet.
            if ($status === 401 || $status === 403) {
                RejectedKey::report('Stripe', 'STRIPE_KEY', [
                    'call' => $call,
                    'status' => $status,
                ]);

                throw new ProviderUnavailable("statamic-payments: Stripe rejected the API key for [{$call}] ({$status}): {$message}");
            }

            throw new RuntimeException("statamic-payments: Stripe refused [{$call}] with {$status}: {$message}");
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new RuntimeException("statamic-payments: Stripe answered [{$call}] with something that is not an object.");
        }

        return $body;
    }

    /** @return array<string,mixed> */
    public function fetchRefund(string $id): array
    {
        return $this->get('/v1/refunds/'.rawurlencode($id));
    }

    public function refundTarget(string $providerId): string
    {
        if (str_starts_with($providerId, 'in_')) {
            $invoice = $this->get('/v1/invoices/'.rawurlencode($providerId));
            $providerId = (string) ($invoice['payment_intent'] ?? $invoice['charge'] ?? '');
        }
        if (str_starts_with($providerId, 'cs_')) {
            $session = $this->get('/v1/checkout/sessions/'.rawurlencode($providerId));
            $providerId = (string) ($session['payment_intent'] ?? '');
        }
        if (! str_starts_with($providerId, 'pi_') && ! str_starts_with($providerId, 'ch_')) {
            throw new ProviderUnavailable('Missing Stripe refund target.');
        }

        return $providerId;
    }

    public function refund(string $target, int $amountCent, string $currency, string $token): array
    {
        $refund = $this->post('/v1/refunds', [
            str_starts_with($target, 'pi_') ? 'payment_intent' : 'charge' => $target,
            'amount' => $amountCent,
            'metadata' => ['payments_refund' => $token],
        ], $token);

        if (empty($refund['id']) || ! in_array($refund['status'] ?? null, ['succeeded', 'pending'], true)) {
            throw new ProviderUnavailable('Stripe did not confirm the refund request.');
        }

        return ['reference' => $refund['id'], 'completed' => $refund['status'] === 'succeeded'];
    }
}
