<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Contracts\ClosesCheckout;
use Goldnead\StatamicPayments\Contracts\FollowUpGateway;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Starts a payment and hands back somewhere to send the buyer.
 *
 * The amount is looked up, never accepted. Everything the buyer supplies is
 * treated as a label on the order, not as a term of it — including *which*
 * things they are buying: a handle that is not in the catalogue does not make
 * the payment smaller, it refuses the checkout.
 */
class Checkout
{
    public function __construct(
        protected PaymentGateway $gateway,
        protected Catalogue $catalogue,
    ) {}

    /** Why the last `start()` on this instance was refused, in words. */
    protected ?string $refusal = null;

    /**
     * The sentence for the page after `start()` answered null because the
     * door refused (block list, brake, captcha, country). Null after a
     * checkout that started, and null for a refusal that is the caller's own
     * mistake (an unknown product). Never names which block-list rule caught
     * somebody.
     */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * @param  string|list<string>|array<string, int>  $products  One handle, a
     *                                                            list of handles (the first is what the buyer came for, the rest are
     *                                                            bumps), or a map of handle => quantity.
     * @param  array<string, mixed>  $buyer
     * @param  string|null  $returnUrl  Where the provider sends the buyer back
     *                                  to. Defaults to the configured page. A funnel passes its own, because a
     *                                  buyer who lands outside the flow they were walking has been dropped
     *                                  halfway through a purchase.
     * @param  array<string, mixed>|PaymentDetails  $details  Was die aufrufende
     *                                                        Strecke an *diese* Zahlung heften will: `meta`, `country`. Siehe
     *                                                        {@see PaymentDetails}. Steht in derselben Transaktion wie die Zahlung
     *                                                        selbst und damit fest, bevor der Anbieter etwas davon weiß.
     * @param  string|null  $cancelUrl  Where a buyer lands who turns back at the
     *                                  provider without paying, usually the page the order button is on. Null
     *                                  sends them to the return URL. An address off this site is ignored.
     * @param  iterable<Payment>  $replaces  What this buyer started earlier for
     *                                       the same cart and has not paid. It is closed (see {@see self::close()})
     *                                       before a new payment starts. One that turns out to be paid refuses the
     *                                       start, so nobody pays twice. A repeated order the provider keeps open
     *                                       leads back to its checkout.
     *
     * @throws \InvalidArgumentException wenn $details etwas enthält, das dem Paket gehört
     * @throws ProviderUnavailable when the provider could not be asked about `$replaces`
     */
    public function start(string|array $products, array $buyer = [], ?string $returnUrl = null, ?Discount $discount = null, array|PaymentDetails $details = [], ?Shipping $shipping = null, ?string $cancelUrl = null, iterable $replaces = []): ?CheckoutResult
    {
        return $this->begin($products, $buyer, $returnUrl, $discount, $details, $shipping, cancelUrl: $cancelUrl, replaces: $replaces);
    }

    /** @param  iterable<Payment>  $replaces */
    private function begin(string|array $products, array $buyer, ?string $returnUrl, ?Discount $discount, array|PaymentDetails $details, ?Shipping $shipping, ?Payment $original = null, ?string $cancelUrl = null, iterable $replaces = []): ?CheckoutResult
    {
        $this->refusal = null;
        $cancelUrl = $cancelUrl === null || trim($cancelUrl) === '' || $this->pointsAwayFromHere($cancelUrl)
            ? null
            : url(trim($cancelUrl));

        if ($shipping?->requiresAddress === false) {
            if (is_array($details)) {
                unset($details['shipping_address']);
            } else {
                $details = $details->withoutShipping();
            }
        }

        // Vor allem anderen, damit ein Aufrufer-Fehler folgenlos bleibt: hier
        // ist noch keine Zeile angelegt und kein Anbieter gerufen.
        $details = PaymentDetails::from($details);

        $lines = $this->lines($products);

        if ($lines === []) {
            return null;
        }

        foreach ($lines as $line) {
            if ($line['requires_shipping'] && $shipping === null) {
                $this->refusal = CheckoutGuard::message('shipping');

                return null;
            }
        }

        if ($shipping?->requiresAddress && $details->shipping() === null) {
            $this->refusal = CheckoutGuard::message('shipping_address');

            return null;
        }

        foreach ($lines as $line) {
            $country = $buyer['country'] ?? null;
            if ($line['requires_shipping']) {
                $country = $details->shipping()['country'] ?? $country;
            }

            if (! self::soldIn([(string) $line['handle']], $country)) {
                $this->refusal = CheckoutGuard::message('country');

                return null;
            }
        }

        // The door (P7): block list, rate limit, captcha. Before the row and
        // before the provider, so a refused attempt costs nothing and leaves
        // nothing behind. Null to the caller, a readable sentence in
        // `refusal()`, the reason to the log.
        if (($reason = app(CheckoutGuard::class)->check($buyer)) !== null) {
            $this->refusal = CheckoutGuard::message($reason);

            return null;
        }

        $primary = $lines[0];
        $gross = 0;
        foreach ($lines as $line) {
            // Even the largest storable discount cannot rescue a larger basket.
            if ($line['amount_cent'] > Shipping::MAX_CENT
                || 2 * Shipping::MAX_CENT - $gross < $line['amount_cent'] * $line['quantity']) {
                throw new \InvalidArgumentException('statamic-payments: Order exceeds storage limits.');
            }
            $gross += $line['amount_cent'] * $line['quantity'];
        }

        // Clamped here rather than trusted, even though a Discount is always
        // built by server-side code. A discount bigger than the basket would
        // otherwise become a negative amount, which providers reject with an
        // error the buyer sees and nobody can explain.
        $discountable = $discount?->trial ? $primary['amount_cent'] : array_sum(array_map(DiscountSplit::eligibleValue(...), $lines));
        $off = $discount?->against($discountable) ?? 0;
        // Split the discount over merchandise only, then add delivery once.
        $total = $gross - $off + ($shipping->amountCent ?? 0);

        if ($total > Shipping::MAX_CENT || $off > Shipping::MAX_CENT) {
            throw new \InvalidArgumentException('statamic-payments: Order exceeds storage limits.');
        }

        if ($this->gateway->provider() === 'stripe' && $total > 99_999_999) {
            throw new \InvalidArgumentException('statamic-payments: Order exceeds Stripe payment limit.');
        }

        // Bind the quote to the same resolved lines that will be charged.
        $basket = null;
        if ($shipping !== null) {
            $basket = hash('sha256', json_encode([$off, array_map(fn (array $line) => [
                $line['handle'], $line['quantity'], $line['amount_cent'], $line['currency'],
                $line['type'] ?? null, $line['setup_fee'] ?? false, $line['physical_handles'], $line['price_bound'],
            ], $lines)], JSON_THROW_ON_ERROR));

            if ($original !== null) {
                $quote = $original->items->firstWhere('kind', PaymentItem::KIND_SHIPPING);
                if (($quote->meta['basket'] ?? null) !== $basket) {
                    $this->refusal = CheckoutGuard::message('shipping_changed');

                    return null;
                }

                if (($existing = $this->openResumeOf($original))
                    && (! Stock::required($lines) || $existing->payment->stock_status === 'held')
                    && ($existing->payment->items->firstWhere('kind', PaymentItem::KIND_SHIPPING)?->meta['basket'] ?? null) === $basket) {
                    return $existing;
                }
            }
        }

        $currency = $primary['currency'];

        $keyFor = function (?string $cancelUrl) use ($lines, $buyer, $total, $discount, $returnUrl, $details, $shipping, $basket): ?string {
            $key = $this->checkoutKey($lines, $buyer, $total, $discount, $returnUrl, $details, $cancelUrl);

            // Different methods can have the same price.
            return $key === null || $shipping === null ? $key : hash('sha256', $key.$basket.json_encode($shipping, JSON_THROW_ON_ERROR));
        };

        // What was ordered, whatever page the button was on. It stays on the
        // row, while `checkout_key` is let go once the checkout is minutes old.
        $orderKey = $keyFor(null);

        // Created before the provider is called, with the id filled in after.
        // The other order — provider first, row second — loses the payment
        // entirely if the process dies in between, and the buyer has by then
        // been charged.
        $build = fn (?string $checkoutKey): Payment => DB::transaction(function () use ($checkoutKey, $orderKey, $lines, $primary, $total, $off, $discount, $currency, $buyer, $details, $shipping, $basket, $original): Payment {
            $columns = $details->onto([
                'checkout_key' => $checkoutKey,
                'provider' => $this->gateway->provider(),
                'provider_id' => Payment::PLACEHOLDER_PROVIDER_PREFIX.Str::uuid(),
                // The primary handle stays on the payment as well as in the
                // lines. It is what a report is grouped by and what the listing
                // shows, and reading it should not mean joining a table.
                'product' => $primary['handle'],
                'amount_cent' => $total,
                'discount_code' => $off > 0 ? $discount->code : null,
                'discount_cent' => $off ?: null,
                'currency' => $currency,
                // Not `open`: until the provider has answered, this is not a
                // payment anybody can make, and every report the host builds
                // over `status = open` would otherwise count it as in flight.
                'status' => Payment::STATUS_INITIATED,
                'email' => $buyer['email'] ?? null,
                'name' => $buyer['name'] ?? null,
                // Eingefroren, nicht verwiesen. Der Steuersatz haengt am Land
                // des Kaeufers zum Zeitpunkt der Leistung, und eine Adresse,
                // die sich spaeter aendert, macht eine alte Rechnung falsch.
                // Fehlt es hier, traegt der Anbieter es spaeter nach.
                'country' => self::country($buyer['country'] ?? null),
                'country_source' => isset($buyer['country']) ? 'checkout' : null,
                // Was der Aufrufer mitgibt, kommt hier dazu und überschreibt
                // nichts von dem, was darüber steht. Das Land des Käufers hat
                // also weiter genau eine Quelle: das Formular, über `$buyer`.
            ]);

            if ($orderKey !== null) {
                $columns['meta'] = ['order_fingerprint' => $orderKey] + (array) ($columns['meta'] ?? []);
            }

            $payment = Payment::create($columns);

            // Der Rabatt, aufgeteilt. Ein Betrag auf der Zahlung reicht nicht:
            // liegen die Zeilen auf verschiedenen Steuersaetzen, ist aus einer
            // Zahl nicht ableitbar, welcher Teil auf welchen Satz faellt, und
            // die Rechnung wird unbestimmt statt erkennbar falsch.
            $anteile = $discount?->trial ? [$off] : DiscountSplit::across($lines, $off);

            foreach ($lines as $index => $line) {
                PaymentItem::create([
                    'payment_id' => $payment->id,
                    'product' => $line['handle'],
                    // Über welches Angebot: was der Aufrufer sagt, sonst was
                    // der Katalog an die Zeile geheftet hat (statamic-offers
                    // liefert `offer` mit), sonst null. Nie geraten.
                    'offer' => $details->offerFor((string) $line['handle'])
                        ?? (is_string($line['offer'] ?? null) && $line['offer'] !== '' ? $line['offer'] : null),
                    // The name as it is today. A product renamed next year must
                    // not change what an old order says was bought.
                    //
                    // Traegt diese Zahlung die Absicht, eine Vereinbarung zu
                    // beginnen, sagt die **erste** Zeile das auch: „Rate 1 von
                    // 3 (Gesamt 1.560,00 €)". Nur die erste — ein Bump daneben
                    // ist einmal gekauft und wird nie wieder abgebucht.
                    'name' => $index === 0
                        ? self::planLabel($payment, $line)
                        : $line['name'],
                    'amount_cent' => $line['amount_cent'],
                    'quantity' => $line['quantity'],
                    'discount_cent' => $anteile[$index] ?? 0,
                    'kind' => $index === 0 ? PaymentItem::KIND_PRIMARY : PaymentItem::KIND_BUMP,
                    // Was diese Zeile freischaltet, eingefroren wie Name und
                    // Preis. Ein Angebot mit Stückzahl löst nach dem letzten
                    // bezahlten Stück im Katalog nicht mehr auf; der Webhook
                    // dieser Zahlung kommt danach. Siehe EntitlementsBridge.
                    'meta' => array_filter([
                        'trial' => $index === 0 && $discount?->trial ? true : null,
                        'price_bound' => ($line['price_bound'] ?? false) === true ? true : null,
                        'digital' => ($line['digital'] ?? false) === true,
                        'grants' => $line['grants'] ?? null,
                    ], static fn ($value) => $value !== null),
                ]);
            }

            if ($shipping !== null) {
                PaymentItem::create([
                    'payment_id' => $payment->id,
                    'product' => $shipping->product(),
                    'name' => $shipping->label,
                    'amount_cent' => $shipping->amountCent,
                    'quantity' => 1,
                    'discount_cent' => 0,
                    'kind' => PaymentItem::KIND_SHIPPING,
                    'meta' => ['method' => $shipping->method, 'requires_address' => $shipping->requiresAddress, 'basket' => $basket],
                ]);
            }

            Stock::hold($payment, $lines, $original);

            return $payment;
        });

        // Ein Klick, eine Zahlung. Der Fingerabdruck des Warenkorbs ist eindeutig
        // in der Datenbank: von zwei gleichzeitigen Anfragen legt genau eine die
        // Zeile an, die andere findet sie. Ein eindeutiger Index statt einer
        // Sperre, weil `lockForUpdate()` unter SQLite nichts tut.
        $checkoutKey = $keyFor($cancelUrl);

        // Address and basket can be guessed. Without the session, two browsers
        // naming the same ones would share a payment, and with it the follow-up
        // offers on its card (OfferLink). Not part of `$orderKey`: a login gives
        // the session a new id, and the same cart must still find its payment.
        if ($checkoutKey !== null && request()->hasSession()) {
            $checkoutKey = hash('sha256', $checkoutKey.request()->session()->getId());
        }

        $payment = $checkoutKey !== null ? $this->reusableCheckout($checkoutKey, Stock::required($lines)) : null;
        $reused = $payment !== null;

        // One order, one payment: what this buyer left open ends before a new
        // one starts. Behind the door, so a refused attempt ends nothing.
        $kept = false;
        $fromCart = false;
        foreach ($reused ? [] : $replaces as $earlier) {
            // Never answered by the provider, so nobody has an address to pay
            // at. A request it refuses would be refused again: ask anew.
            if ($earlier->status === Payment::STATUS_INITIATED && $this->checkoutUrlOf($earlier) === null
                && $earlier->created_at?->lt(Carbon::now()->subMinutes(self::REUSE_MINUTES))
                && app(Fulfilment::class)->expireUnanswered($earlier)) {
                continue;
            }

            if ($this->close($earlier)) {
                continue;
            }

            // Stripe closes whatever can still be paid. What it keeps open was
            // submitted and is settling, a direct debit for example. That takes
            // days, so only the goods count here: a new spelling of the name or
            // a reservation that ran out does not make it another order.
            $settling = $earlier->status === Payment::STATUS_OPEN && $earlier->provider === 'stripe'
                && self::sameGoods($earlier, $lines);

            if ($settling || $earlier->isPaid()) {
                $this->refusal = CheckoutGuard::message($settling ? 'still_open' : 'already_paid');

                return null;
            }

            $kept = true;

            // Still payable, or the provider's answer got lost a moment ago: the
            // same order goes back there instead of becoming a second payment.
            if ($orderKey !== null && ($earlier->meta['order_fingerprint'] ?? null) === $orderKey
                && (! Stock::required($lines) || $earlier->stock_status === 'held')) {
                $payment = $earlier;
                $reused = $fromCart = true;
            }
        }

        if ($payment === null) {
            try {
                try {
                    $payment = $build($checkoutKey);
                } catch (UniqueConstraintViolationException $e) {
                    // Die andere Anfrage war schneller. Ihre Zeile ist die Zahlung;
                    // ist sie inzwischen keine mehr, entsteht eine eigene ohne Schluessel.
                    $payment = $this->reusableCheckout((string) $checkoutKey, Stock::required($lines));
                    $reused = $payment !== null;
                    $payment ??= $build(null);
                }
            } catch (InsufficientStock) {
                $this->refusal = CheckoutGuard::message($kept ? 'still_open' : 'stock');

                return null;
            }
        }

        // Diese Sitzung hat diese Kasse begonnen. Auch eine ueber den Schluessel
        // wiedergefundene Zahlung: er enthaelt die Sitzung. Was der Aufrufer in
        // `$replaces` nennt, belegt das nicht; war es dieser Browser, steht die
        // Zahlung schon in seiner Sitzung.
        if (! $fromCart) {
            OfferLink::remember($payment);
        }

        // Die erste Anfrage ist noch beim Anbieter. Kurz auf ihre Adresse
        // warten, statt dem Anbieter dieselbe Anfrage gleichzeitig zu stellen:
        // Mollie antwortet darauf mit 409.
        if ($reused && $this->checkoutUrlOf($payment) === null) {
            $payment = $this->awaitCheckout($payment);
        }

        // Dieselbe Zahlung noch einmal gewollt, und der Anbieter hat sie schon
        // angelegt: dieselbe Kasse zurueck. Steht noch keine Adresse, ist die
        // erste Anfrage mitten im Anbieter-Aufruf; dann geht die zweite mit
        // demselben Schluessel dorthin und bekommt dieselbe Zahlung zurueck.
        if (is_string($url = $this->checkoutUrlOf($payment))) {
            return new CheckoutResult($payment, $url);
        }

        // Nothing to charge, so nobody is charged.
        //
        // A provider will not take a payment of zero, and a free offer that
        // failed at the checkout would be the most confusing possible outcome:
        // the buyer was told it costs nothing and then told it did not work.
        // The payment is marked paid on the spot and fulfilment runs, which is
        // the same thing the webhook would have done.
        if ($total <= 0) {
            return $this->free($payment, $returnUrl);
        }

        $payload = [
            'amount' => [
                'currency' => $payment->currency,
                'value' => $payment->amount(),
            ],
            'description' => $this->description($lines),
            'redirectUrl' => $this->safeReturnUrl($returnUrl, $payment),
            'metadata' => [
                'payment_id' => $payment->id,
                'product' => $primary['handle'],
                'email' => $payment->email,
            ],
        ];

        if ($cancelUrl !== null) {
            $payload['cancelUrl'] = $cancelUrl;
        }

        if ($address = $details->shipping()) {
            [$first, $last] = array_pad(explode(' ', $address['name'] ?? '', 2), 2, null);
            $payload['shippingAddress'] = array_filter([
                'givenName' => $first ?: null,
                'familyName' => $last,
                'organizationName' => $address['company'] ?? null,
                'streetAndNumber' => $address['line1'],
                'streetAdditional' => $address['line2'] ?? null,
                'postalCode' => $address['postal_code'],
                'city' => $address['city'],
                'country' => $address['country'],
            ], 'is_string');
        }

        if ($webhook = $this->webhookUrl()) {
            $payload['webhookUrl'] = $webhook;
        }

        // Which methods the hosted checkout offers. Nothing configured means no
        // key at all, and Mollie shows what the account has switched on. One
        // method goes as a string, several as a list — both shapes are the
        // API's own.
        $methods = PaymentMethods::configured();

        // Only if the site asked for it. Asking the provider to remember
        // somebody's payment method is a thing that buyer has to be told about
        // on the checkout page; doing it by default would decide that for every
        // site that installed this addon.
        //
        // And only where the offered methods can leave a mandate behind: a
        // `sequenceType: first` on Klarna or a bank transfer is refused by the
        // provider, and the buyer would see an error instead of a checkout.
        if (PaymentMethods::canHoldMandate($methods) && ($reference = $this->rememberBuyer($buyer))) {
            $payload['customerId'] = $reference;
            $payload['sequenceType'] = 'first';

            // **Von den konfigurierten bleiben nur die, die ein Mandat
            // hinterlassen.** `canHoldMandate()` oben fragt „ist wenigstens
            // eine dabei" — das reicht, um den Weg zu gehen, aber nicht, um
            // die Liste unverändert weiterzureichen. Stünde Klarna neben der
            // Karte in der Konfiguration, sähe der Käufer beide, wählte
            // Klarna, und der Anbieter lehnte die `sequenceType: first` ab:
            // ein Abbruch mitten in der Kasse, an einer Stelle, an der schon
            // alles ausgefüllt war.
            //
            // Eine **leere** Konfiguration bleibt leer. Sie heißt „Mollie
            // entscheidet", und Mollie zeigt bei einer ersten Zahlung von
            // selbst nur, was ein Mandat kann. Hier eine Liste zu erfinden
            // würde eine Zahlungsart abschalten, die der Anbieter morgen
            // freischaltet.
            $methods = array_values(array_intersect($methods, PaymentMethods::MANDATE_FIRST));
        }

        if ($methods !== []) {
            $payload['method'] = count($methods) === 1 ? $methods[0] : $methods;
        }

        // Eine Kennung je Zeile. Der Anbieter beantwortet dieselbe Kennung mit
        // derselben Zahlung statt mit einer zweiten (Mollie: `Idempotency-Key`),
        // auch wenn die Antwort auf dem Rueckweg verloren ging und neu gefragt wird.
        $payload['idempotencyKey'] = hash('sha256', 'statamic-payments|checkout|'.$payment->getKey());

        if ($this->gateway->provider() === 'stripe') {
            $payload = $this->freeze($payment, $payload);

            if ($payload === null) {
                return new CheckoutResult($payment, (string) $this->checkoutUrlOf($payment));
            }
        }

        if (isset($payload['customerId'])) {
            $payment->forceFill(['customer_reference' => $payload['customerId']])->save();
        }

        try {
            $session = $this->gateway->createPayment($payload);
        } catch (Throwable $e) {
            // Eine wiederverwendete Zeile, deren erste Anfrage inzwischen fertig
            // ist (der Anbieter kann die doppelte Kennung mit 409 abweisen):
            // deren Adresse ist die Antwort, kein Fehler.
            if ($reused && is_string($url = $this->checkoutUrlOf($payment = $this->awaitCheckout($payment)))) {
                return new CheckoutResult($payment, $url);
            }

            throw $e;
        }

        // A webhook may already have recovered and fulfilled this payment.
        $payment = DB::transaction(function () use ($payment, $session) {
            $current = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());
            $current->forceFill([
                'provider_id' => $session->providerId,
                'status' => $current->status === Payment::STATUS_INITIATED ? Payment::STATUS_OPEN : $current->status,
                'meta' => ['checkout_url' => $session->checkoutUrl] + Arr::except((array) $current->meta, 'provider_request'),
            ])->save();

            return $current;
        });

        return new CheckoutResult($payment, $session->checkoutUrl);
    }

    /**
     * The first request for this payment, whoever asks again.
     *
     * Mollie answers a repeated key with the first payment, whatever else the
     * request says. Stripe refuses a key whose request changed, and a second
     * attempt has a new customer and a newly signed return URL. Under a new key
     * it would open a second checkout, and a buyer with both could pay twice.
     * So the first request stays on the row until Stripe has answered it.
     *
     * Stored as text: MySQL reorders the keys of a JSON object, and Stripe's
     * key is made from the request as sent.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null null when the checkout is open by now;
     *                                   its URL is on `$payment` then
     */
    private function freeze(Payment $payment, array $payload): ?array
    {
        // Two readers on SQLite, which has no row lock, cannot both write: one
        // fails as locked and runs again. Hence the attempts.
        return DB::transaction(function () use ($payment, $payload): ?array {
            $current = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());
            $meta = (array) $current->meta;

            // Answered since we last looked, and the frozen request is gone
            // with the answer. Freezing ours now would open a second checkout.
            if ($this->checkoutUrlOf($current) !== null) {
                $payment->setRawAttributes($current->getAttributes(), true);

                return null;
            }

            if (! isset($meta['provider_request'])) {
                // The gateway would fill in a name in the language of whoever asks.
                $payload['description'] = trim($payload['description']) ?: __('statamic-payments::messages.order');
                // Kept with the request, so it need not be derived from the row.
                // Payment numbers come back (a new database on the same Stripe
                // account), and Stripe would hand out the old, paid checkout.
                $payload['idempotencyKey'] = Str::random(40);
                $meta['provider_request'] = json_encode($payload, JSON_THROW_ON_ERROR);
                $current->forceFill(['meta' => $meta])->save();
            }

            $payment->setRawAttributes($current->getAttributes(), true);

            return json_decode($meta['provider_request'], true, flags: JSON_THROW_ON_ERROR);
        }, 3);
    }

    /** How long an open checkout answers a repeated start with itself. */
    public const REUSE_MINUTES = 5;

    /**
     * Der Fingerabdruck dieses Kaufs, oder null, wenn keiner moeglich ist.
     *
     * Ohne Adresse gibt es keinen Kaeufer, dem eine zweite Anfrage gleichen
     * koennte; dann bleibt es bei einer Zahlung je Aufruf wie bisher.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    protected function checkoutKey(array $lines, array $buyer, int $total, ?Discount $discount, ?string $returnUrl, PaymentDetails $details, ?string $cancelUrl = null): ?string
    {
        $email = mb_strtolower(trim((string) ($buyer['email'] ?? '')));

        if ($email === '') {
            return null;
        }

        return hash('sha256', json_encode([
            $this->gateway->provider(),
            $email,
            array_map(fn (array $line) => [
                (string) $line['handle'], (int) $line['quantity'], (int) $line['amount_cent'],
                ...($line['physical_handles'] ? [$line['physical_handles']] : []),
                ...(($line['price_bound'] ?? false) === true ? [true] : []),
            ], $lines),
            $discount?->code,
            ...($discount?->trial ? ['trial'] : []),
            $total,
            $returnUrl,
            ...($cancelUrl !== null ? ['cancel' => $cancelUrl] : []),
            // What the hosted checkout offers is part of what is being bought.
            PaymentMethods::configured(),
            // Frozen on the row at creation: a corrected country or name is a
            // new purchase, not the old row with the old tax rate. And the
            // brand, so two brands never share a payment.
            $buyer['name'] ?? null,
            self::country($buyer['country'] ?? null),
            Brands::stampId(),
            Arr::except($details->onto([]), ['consent_at']),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $email);
    }

    /**
     * Whether an earlier payment was for the same goods, in the same number.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function sameGoods(Payment $earlier, array $lines): bool
    {
        $goods = fn ($rows, string $handle): array => collect($rows)
            ->groupBy($handle)->map(fn ($same): int => (int) $same->sum('quantity'))->sortKeys()->all();

        return $goods($earlier->items->reject(fn (PaymentItem $item): bool => $item->isShipping()), 'product')
            === $goods($lines, 'handle');
    }

    private function reusableCheckout(string $checkoutKey, bool $requiresHold): ?Payment
    {
        $existing = $this->liveCheckout($checkoutKey);

        if ($requiresHold && $existing !== null && $existing->stock_status !== 'held') {
            Payment::query()->whereKey($existing->getKey())->where('checkout_key', $checkoutKey)->update(['checkout_key' => null]);

            return null;
        }

        return $existing;
    }

    /**
     * The payment this key already stands for, if it is still a live one.
     *
     * Live: not yet fulfilled, not yet paid or failed, and young enough that the
     * hosted checkout is still open. Anything else lets go of the key so the
     * same basket can be bought again.
     */
    protected function liveCheckout(string $checkoutKey): ?Payment
    {
        $existing = Payment::query()->where('checkout_key', $checkoutKey)->first();

        if ($existing === null) {
            return null;
        }

        $live = in_array($existing->status, [Payment::STATUS_INITIATED, Payment::STATUS_OPEN], true)
            && $existing->fulfilled_at === null
            && $existing->created_at !== null
            && $existing->created_at->gte(Carbon::now()->subMinutes(self::REUSE_MINUTES));

        if ($live) {
            return $existing;
        }

        Payment::query()->whereKey($existing->getKey())->where('checkout_key', $checkoutKey)->update(['checkout_key' => null]);

        return null;
    }

    /**
     * Gives the request that is still at the provider a moment to finish.
     *
     * Polls the row, not the provider. Whatever is not there when the time is
     * up goes on to the provider with the same key, which answers with the first
     * payment (or, for a request still in progress, with a conflict the caller
     * turns into the row's address).
     */
    protected function awaitCheckout(Payment $payment): Payment
    {
        $until = microtime(true) + max(0, (int) config('statamic-payments.checkout.wait_ms', 3000)) / 1000;

        do {
            $fresh = $payment->fresh() ?? $payment;

            if ($this->checkoutUrlOf($fresh) !== null || microtime(true) >= $until) {
                return $fresh;
            }

            usleep(100_000);
        } while (true);
    }

    /** Where the buyer pays this payment, if the provider has been asked already. */
    protected function checkoutUrlOf(Payment $payment): ?string
    {
        $url = is_array($payment->meta) ? ($payment->meta['checkout_url'] ?? null) : null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** Die Klasse, die statamic-offers für seine Regeln anbietet. Nur als Name. */
    public const OFFERS = '\Goldnead\StatamicOffers\Offers';

    /**
     * Ob jedes dieser Produkte in diesem Land verkauft werden darf.
     *
     * Fragt statamic-offers, wo es installiert ist (`Offers::availableIn()`),
     * und sagt sonst ja: ohne das Geschwister gibt es keine Länderregel. Ein
     * Nein wird geloggt, mit Produkt und Land, und nicht erklärt; die Seite
     * des Angebots sagt es dem Käufer selbst.
     *
     * @param  list<string>  $handles
     */
    public static function soldIn(array $handles, mixed $country): bool
    {
        $offers = self::OFFERS;

        if (! class_exists($offers) || ! is_callable([$offers, 'availableIn'])) {
            return true;
        }

        $land = is_string($country) && trim($country) !== '' ? strtoupper(trim($country)) : null;

        foreach ($handles as $handle) {
            if (! $offers::availableIn($handle, $land)) {
                Log::info('statamic-payments: an offer was refused at the checkout because it is not sold in this country.', [
                    'product' => $handle,
                    'country' => $land,
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * End an open checkout its buyer came back from, and free what it reserved.
     *
     * The provider decides, not the caller: it is asked to close the checkout
     * and then asked what became of it. A buyer who paid in the other tab gets
     * the order fulfilled here instead of a second payment.
     *
     * True when nobody can pay this any more. False when it was paid, or when
     * the provider does not close it (Mollie only cancels some methods). Then
     * the stock stays reserved.
     *
     * @throws ProviderUnavailable when the provider could not be asked
     */
    public function close(Payment $payment): bool
    {
        if ($payment->status === Payment::STATUS_OPEN && ! Payment::isPlaceholderProviderId($payment->provider_id)) {
            $gateway = app(Gateways::class)->for($payment);

            if ($gateway instanceof ClosesCheckout) {
                $gateway->closeCheckout((string) $payment->provider_id);
            }

            // Asked either way: what nobody can close may have lapsed by itself.
            app()->makeWith(Fulfilment::class, ['gateway' => $gateway])->handle((string) $payment->provider_id);
            $payment->refresh();
        }

        return in_array($payment->status, [Payment::STATUS_FAILED, Payment::STATUS_EXPIRED, Payment::STATUS_CANCELED], true);
    }

    /**
     * How long a checkout started from a reminder is reused before a fresh one
     * is created. Mollie's hosted page for cards expires in about that time.
     */
    public const RESUME_REUSE_MINUTES = 60;

    /**
     * Start an abandoned checkout again, as a new payment.
     *
     * The provider's checkout URL of the original expires — cards within
     * minutes — so a reminder cannot point back at it. What it can do is start
     * over with the same lines, the same buyer and the same facts, and remember
     * where it came from (`meta.resumed_from`) so that the original is counted
     * as recovered when this one is paid.
     *
     * **The consent under § 356 (6) BGB is not carried over.** A restart is a
     * new order: the button rule of § 312j (3) wants a button pressed for
     * *this* payment, and a consent is a declaration made on a screen, not a
     * column to copy. The page behind the reminder link shows the lines, the
     * price, the instruction and the box; what the person ticked there arrives
     * here as `$consentText`, stamped with now. Null means the box was not
     * ticked and the right of withdrawal stands.
     *
     * Idempotent within {@see self::RESUME_REUSE_MINUTES}: a second press on
     * the button — a reload, a second tab — gets the checkout that already
     * exists rather than a third open payment. The brand is the original's:
     * this runs on a public route with no brand in context.
     *
     * Null when there is nothing to resume: a paid or fulfilled payment, one
     * without lines, or one whose lines no longer resolve in the catalogue.
     */
    public function resume(Payment $original, ?string $consentText = null, ?string $returnUrl = null): ?CheckoutResult
    {
        $this->refusal = null;

        if ($original->isPaid() || $original->isFulfilled() || $original->items->isEmpty()) {
            return null;
        }

        $intent = $original->meta['subscription_intent'] ?? null;
        if ($intent !== null) {
            $subscriptions = app(Subscriptions::class);
            $plan = $subscriptions->planFor($original->product);
            if (! $subscriptions->canStart() || ! $plan || ($intent['product'] ?? null) !== $original->product
                || Arr::only($plan, ['interval', 'times', 'trial_days']) != Arr::except((array) $intent, ['product'])) {
                return null;
            }
        }

        if (! $original->items->contains('kind', PaymentItem::KIND_SHIPPING) && ($existing = $this->openResumeOf($original))) {
            return $existing;
        }

        $products = [];
        $offers = [];
        $shipping = null;

        // Das Hauptprodukt zuerst: `lines()` macht aus der ersten Position das,
        // was der Käufer kam zu kaufen, und die Relation sortiert von sich aus
        // nicht. Ein Zusatz an erster Stelle würde zur Hauptzeile der neuen
        // Zahlung — und zu ihrem `product`, nach dem Berichte gruppieren.
        $items = $original->items->sortBy(fn (PaymentItem $item) => [$item->kind === PaymentItem::KIND_PRIMARY ? 0 : 1, $item->id]);

        foreach ($items as $item) {
            if ($item->isShipping()) {
                $shipping = new Shipping(
                    $item->meta['method'], $item->name, $item->amount_cent,
                    $item->meta['requires_address'] ?? true,
                );

                continue;
            }

            $products[$item->product] = ($products[$item->product] ?? 0) + max(1, (int) $item->quantity);

            if (is_string($item->getAttribute('offer')) && $item->getAttribute('offer') !== '') {
                $offers[$item->product] = $item->getAttribute('offer');
            }
        }

        $buyer = array_filter([
            'email' => $original->email,
            'name' => $original->name,
            'country' => $original->country_source === 'checkout' ? $original->country : null,
        ], fn ($v) => $v !== null);

        $meta = array_diff_key((array) ($original->meta ?? []), array_flip(PaymentDetails::RESERVED_META));

        $details = array_filter([
            'meta' => $meta,
            'shipping_address' => $original->meta['shipping_address'] ?? null,
            'country' => $original->country_source !== 'checkout' ? $original->country : null,
            'country_source' => $original->country_source !== 'checkout' && $original->country !== null ? $original->country_source : null,
            'utm_source' => $original->utm_source,
            'utm_medium' => $original->utm_medium,
            'utm_campaign' => $original->utm_campaign,
            'utm_term' => $original->utm_term,
            'utm_content' => $original->utm_content,
            'referrer' => $original->referrer,
            'landing_page' => $original->landing_page,
            'offer_handles' => $offers,
        ], fn ($v) => $v !== null && $v !== []);

        // Frisch, nie kopiert: der Haken wurde eben auf der Seite gesetzt.
        if (is_string($consentText) && trim($consentText) !== '') {
            $details['consent_at'] = Carbon::now();
            $details['consent_text'] = trim($consentText);
        }

        $discount = $original->discount_code !== null && (int) $original->discount_cent > 0
            ? new Discount($original->discount_code, (int) $original->discount_cent,
                trial: $original->items->firstWhere('kind', PaymentItem::KIND_PRIMARY)?->meta['trial'] ?? false)
            : null;

        $own = ['resumed_from' => (int) $original->getKey()];
        if ($intent !== null) {
            $own['subscription_intent'] = $intent;
        }

        $result = $this->begin(
            $products,
            $buyer,
            $returnUrl,
            $discount,
            PaymentDetails::from($details)->withSubjectOf($original)->plus($own),
            $shipping,
            $original,
        );

        if ($result === null) {
            return null;
        }

        // Die Marke des Originals, und die Adresse des Anbieters, damit ein
        // zweiter Klick dieselbe Kasse wiederfindet — der Anbieter gibt sie
        // nur beim Anlegen heraus.
        $meta = (array) ($result->payment->meta ?? []);
        $meta['resume_checkout_url'] = $result->checkoutUrl;

        $result->payment->forceFill([
            'brand_id' => (int) $original->brand_id,
            'meta' => $meta,
        ])->save();

        return new CheckoutResult($result->payment->fresh() ?? $result->payment, $result->checkoutUrl);
    }

    /**
     * A checkout already started from this reminder and still open.
     */
    protected function openResumeOf(Payment $original): ?CheckoutResult
    {
        $existing = Payment::query()
            ->where('meta->resumed_from', (int) $original->getKey())
            ->whereIn('status', [Payment::STATUS_INITIATED, Payment::STATUS_OPEN])
            ->whereNull('fulfilled_at')
            ->where('created_at', '>=', Carbon::now()->subMinutes(self::RESUME_REUSE_MINUTES))
            ->orderByDesc('id')
            ->first();

        $url = is_array($existing?->meta) ? ($existing->meta['resume_checkout_url'] ?? null) : null;

        if ($existing === null
            || ($original->meta['subscription_intent'] ?? null) !== ($existing->meta['subscription_intent'] ?? null)
            || ! is_string($url) || $url === '') {
            return null;
        }

        return new CheckoutResult($existing, $url);
    }

    /**
     * Where the provider should tell us what happened, or null to not be told.
     *
     * Configurable, and that is not a convenience: a provider checks that the
     * URL is reachable from its own side, so a developer on `localhost` cannot
     * create a payment at all. Refusing every checkout during development is a
     * bad enough experience to be worth a config key.
     *
     * `false` omits it. Then nothing is pushed and the status has to be pulled
     * — which is fine for a demo and wrong for production, so the config comment
     * says so.
     */

    /**
     * Where the provider sends the buyer back to.
     *
     * Checked against this application rather than trusted. No shipped code
     * path feeds this from a request today — funnels builds it from its own
     * graph — so this is not a hole in the addons but a trapdoor for hosts: an
     * application that passes `$request->input('return')` through would build an
     * open redirect, and one with unusually good cover, because it sits behind a
     * real and successful payment.
     *
     * An external URL is dropped rather than refused. The buyer has paid by the
     * time this is read; failing the checkout over a bad return address would
     * take their money and show them an error.
     *
     * The check is `URL::isExternalToApplication()`, the same one Laravel uses
     * for its own redirect safety. The approach is the one
     * `thomasvantuycom/statamic-mollie` takes in `Payments::getRedirectUrl()`
     * (MIT, checked at the repository on 25.08.2026).
     */
    protected function safeReturnUrl(?string $returnUrl, Payment $payment): string
    {
        $fallback = $this->url('return_url', ['payment' => $payment->id]);

        if (! is_string($returnUrl) || trim($returnUrl) === '') {
            return $this->expiring($fallback, $payment);
        }

        if ($this->pointsAwayFromHere($returnUrl)) {
            Log::warning('statamic-payments: a return URL pointing away from this site was dropped.', [
                'payment_id' => $payment->getKey(),
            ]);

            return $this->expiring($fallback, $payment);
        }

        return $this->expiring($returnUrl, $payment);
    }

    /**
     * The same address, behind a link that expires, where the site wants that.
     * See {@see ThanksLink}. Checked for "this site" first, wrapped second: the
     * signature protects the target, it does not vouch for it.
     */
    protected function expiring(string $target, Payment $payment): string
    {
        $thanks = app(ThanksLink::class);

        return $thanks->enabled() ? $thanks->wrap($target, $payment) : $target;
    }

    /**
     * Does this URL leave the application?
     *
     * A relative path never does. An absolute one has to match the host this
     * site runs on — scheme included, because `//evil.example` is a URL a
     * browser follows and a naive prefix check waves through.
     */
    protected function pointsAwayFromHere(string $url): bool
    {
        $url = trim($url);

        // Protocol-relative: the browser reads `//host/x` as another site.
        if (str_starts_with($url, '//')) {
            return true;
        }

        // Relative path, query or fragment — always this application.
        if (! preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*:~', $url)) {
            return ! str_starts_with($url, '/') ? true : false;
        }

        // `javascript://this-host/` carries our host and is still no page.
        if (! preg_match('~^https?://~i', $url)) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return true;
        }

        // Zwei zulaessige Quellen fuer "hier": die konfigurierte Adresse und
        // die der laufenden Anfrage. Die zweite, weil eine Installation hinter
        // mehreren Domains liegen kann und ein Kaeufer, der bezahlt hat, nicht
        // auf der falschen Seite landen soll, nur weil app.url eine davon nennt.
        $eigene = array_filter([
            parse_url((string) config('app.url', ''), PHP_URL_HOST),
            request()->getHost(),
        ], fn ($h) => is_string($h) && $h !== '');

        foreach ($eigene as $kandidat) {
            if (strcasecmp($host, $kandidat) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is this quantity one the catalogue allows?
     *
     * Bounds are opt-in: a product that says nothing keeps the behaviour it
     * always had, capped by a generous global limit that exists only so a
     * mistyped or hostile number cannot become a five-figure charge. A product
     * that offers a *variable* quantity — a donation, a pay-what-you-want —
     * declares `min_quantity` and `max_quantity` and gets them enforced.
     *
     * @param  array<string, mixed>  $product
     */
    protected function quantityAllowed(array $product, int $quantity): bool
    {
        $min = isset($product['min_quantity']) ? max(1, (int) $product['min_quantity']) : 1;

        $max = isset($product['max_quantity'])
            ? (int) $product['max_quantity']
            : (int) config('statamic-payments.max_quantity', 1000);

        if ($max < $min) {
            $max = $min;
        }

        return $quantity >= $min && $quantity <= min($max, 65_535);
    }

    /**
     * A country code, or nothing.
     *
     * Two letters, upper case, ISO 3166-1 alpha-2 — the shape every tax rule
     * and every provider speaks. Anything else is dropped rather than stored:
     * a column that sometimes holds "Deutschland", sometimes "DE" and sometimes
     * "de" is a column nobody can compute a rate from, and the wrong rate is
     * worse than a missing one because it looks like an answer.
     */
    private static function country(mixed $wert): ?string
    {
        if (! is_string($wert)) {
            return null;
        }

        $wert = strtoupper(trim($wert));

        return preg_match('/^[A-Z]{2}$/', $wert) === 1 ? $wert : null;
    }

    protected function webhookUrl(): ?string
    {
        $konfiguriert = config('statamic-payments.webhook_url');

        if ($konfiguriert === false) {
            return null;
        }

        if (is_string($konfiguriert) && $konfiguriert !== '') {
            return $konfiguriert;
        }

        return route('statamic-payments.webhook');
    }

    /**
     * A payment of nothing.
     *
     * Deliberately not a shortcut around fulfilment: the same `PaymentPaid`
     * event fires, the same claim is staked, and a listener cannot tell the
     * difference. A free product that skipped the entitlement would be a
     * customer with an empty account and a receipt.
     */
    protected function free(Payment $payment, ?string $returnUrl): CheckoutResult
    {
        $payment->forceFill([
            // Its own provider marker, so a report can tell a free order from a
            // real one without guessing from the amount.
            'provider' => 'free',
            'provider_id' => 'free-'.$payment->id,
        ])->save();

        $payment = app(Fulfilment::class)->fulfilFree($payment->fresh() ?? $payment);

        return new CheckoutResult(
            $payment,
            $this->safeReturnUrl($returnUrl, $payment),
        );
    }

    /**
     * Die Beschriftung der Hauptzeile, wenn diese Zahlung eine Vereinbarung
     * beginnt — sonst schlicht der Name des Produkts.
     *
     * Gelesen wird die Absicht von der Zahlung, nicht vom Katalog. Der Katalog
     * sagt, was ein Handle **heute** für einen Rhythmus hat; die Zahlung sagt,
     * was der Käufer **gewählt** hat. Sobald es Preis-Optionen gibt (ein
     * Angebot, mehrere Zahlweisen), sind das zwei verschiedene Antworten, und
     * die Rechnung schuldet die zweite.
     *
     * Fehlt die Absicht oder ist sie unvollständig, bleibt es beim Namen. Ein
     * halber Zusatz („Rate 1 von") wäre schlimmer als keiner.
     *
     * @param  array<string, mixed>  $line
     */
    protected static function planLabel(Payment $payment, array $line): ?string
    {
        $name = $line['name'] ?? null;
        $meta = is_array($payment->meta) ? $payment->meta : [];
        $intent = $meta['subscription_intent'] ?? null;

        if (! is_string($name) || $name === '' || ! is_array($intent)) {
            return is_string($name) ? $name : null;
        }

        $interval = $intent['interval'] ?? null;

        if (! is_string($interval) || trim($interval) === '') {
            return $name;
        }

        $times = $intent['times'] ?? null;

        return Subscriptions::lineLabel(
            $name,
            $interval,
            is_int($times) ? $times : null,
            1,
            (int) ($line['amount_cent'] ?? 0),
            $payment->currency,
        );
    }

    /**
     * The provider's handle for this buyer, if the site collects mandates.
     *
     * A failure here does not fail the checkout: the buyer is trying to pay for
     * something, and losing that sale because a *later, optional* offer could
     * not be prepared would be the wrong trade.
     *
     * @param  array<string, mixed>  $buyer
     */
    protected function rememberBuyer(array $buyer): ?string
    {
        if (! config('statamic-payments.follow_up.collect_mandate', false)) {
            return null;
        }

        if (! $this->gateway instanceof FollowUpGateway || ! $this->gateway->supportsFollowUp()) {
            return null;
        }

        try {
            $reference = $this->gateway->rememberBuyer($buyer);
        } catch (Throwable $e) {
            Log::warning('statamic-payments: could not remember the buyer; the checkout continues without a mandate.', [
                'exception' => $e->getMessage(),
            ]);

            return null;
        }

        return $reference === '' ? null : $reference;
    }

    /**
     * Turn what the caller asked for into priced lines, or nothing.
     *
     * **All or none.** A bump handle that is not in the catalogue refuses the
     * whole checkout rather than quietly dropping the line: dropping it would
     * charge the buyer for less than the page offered them, and the first
     * anyone hears of it is a customer who paid for two things and got one.
     *
     * @param  string|list<string>|array<string, int>  $products
     * @return list<array<string, mixed>>
     */
    protected function lines(string|array $products): array
    {
        $wanted = [];

        foreach ((array) $products as $key => $value) {
            if (is_int($key)) {
                $handle = (string) $value;
                $quantity = 1;
            } else {
                $handle = (string) $key;
                $quantity = (int) $value;
            }

            if ($handle === '' || $quantity < 1) {
                return [];
            }

            // A handle listed twice is a quantity, not a second line.
            $wanted[$handle] = ($wanted[$handle] ?? 0) + $quantity;
        }

        $lines = [];

        foreach ($wanted as $handle => $quantity) {
            $product = $this->catalogue->find($handle);

            if (! $product) {
                return [];
            }

            // Die Menge ist die einzige Zahl, die aus einem Request stammen
            // darf — und auch nur, weil der Stueckpreis es nicht tut. Damit das
            // traegt, sagt der Katalog, was zulaessig ist: eine Spende ueber 0
            // ist keine, und eine ueber 999999 ist ein Tippfehler oder ein
            // Angriff. Die Grenzen stehen am Produkt und nicht als Parameter an
            // start(), denn ein Parameter waere wieder eine Zahl aus dem
            // Request, nur mit mehr Schritten dazwischen.
            //
            // Ohne Angabe gilt weiter, was immer galt: eine Menge ist erlaubt
            // (drei Hefte sind drei Hefte), gedeckelt durch ein grosszuegiges
            // Netz gegen Unsinn. Ein Produkt, das eine *variable* Menge
            // anbietet, deklariert seine Grenzen und bekommt sie geprueft.
            if (! $this->quantityAllowed($product, $quantity)) {
                return [];
            }

            $physical = $this->catalogue->physicalHandles($product);
            $lines[] = [
                'quantity' => $quantity,
                'requires_shipping' => $physical !== [],
                'physical_handles' => $physical,
                'price_bound' => $this->catalogue->priceBound($product),
            ] + $product;
        }

        // One currency per payment. A provider is handed a single amount and a
        // single currency; two currencies in one order is not a rounding
        // problem, it is a wrong charge.
        $currencies = array_unique(array_column($lines, 'currency'));

        return count($currencies) === 1 ? $lines : [];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function description(array $lines): string
    {
        $names = array_map(fn (array $l) => $l['name'], $lines);

        // What the buyer will read on their bank statement.
        return count($names) === 1
            ? $names[0]
            : $names[0].' + '.(count($names) - 1);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function url(string $key, array $query = []): string
    {
        $configured = (string) config('statamic-payments.'.$key, '/');

        return url($configured).($query === [] ? '' : '?'.http_build_query($query));
    }
}
