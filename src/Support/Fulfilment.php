<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\SubscriptionCycleFailed;
use Goldnead\StatamicPayments\Integrations\EntitlementsBridge;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Decides whether money moved, and makes sure the answer is acted on once.
 *
 * The two properties this class exists for, and both are the kind that only a
 * test which *tries* to break them can demonstrate:
 *
 * 1. **The caller is never believed.** A webhook posts an id and nothing else
 *    worth reading. The status is fetched from the provider, so a forged
 *    "paid" call is simply a request to re-check a payment that is not paid.
 * 2. **Fulfilment happens once.** Providers redeliver; a proxy can duplicate.
 *    The claim is staked with a conditional UPDATE, so two simultaneous
 *    deliveries cannot both win it.
 *
 * On the second: the claim is *released again* if a listener throws, and the
 * webhook then answers non-2xx so the provider redelivers. That is deliberate.
 * Holding the claim would be "at most once", and the failure mode of at-most-once
 * is a customer who paid and got nothing, silently, for ever. The cost is that a
 * listener which throws halfway may see the event twice — said plainly in the
 * README, because a listener author has to know which of the two it is.
 */
class Fulfilment
{
    private bool $onlyFulfil = false;

    public function __construct(protected PaymentGateway $gateway) {}

    /**
     * Fulfil or change nothing.
     *
     * For a payment already known to be paid that a refund held back. An answer
     * other than `paid` is unclear there, not a failed payment: written to the
     * row, the redelivery would no longer recognise it as waiting.
     */
    public function onlyFulfil(): static
    {
        $this->onlyFulfil = true;

        return $this;
    }

    /**
     * @param  bool  $announcedFailure  whether the provider's own event said this charge failed
     */
    public function handle(string $providerId, bool $announcedFailure = false): ?Payment
    {
        $payment = Payment::query()
            ->where('provider', $this->gateway->provider())
            ->where('provider_id', $providerId)
            ->first();

        // Asked once, and asked even for an id we do not know. Fetching only
        // for known ids would answer, in the response time, which ids this site
        // has seen — the very question the flat 200 further down refuses.
        $remote = $this->fetch($providerId);

        $payment ??= $this->recover($providerId, $remote);

        // Eine Abrechnung über null Euro ist kein bezahlter Zyklus.
        //
        // Sie kommt bei jedem Abo mit Probezeit: Stripe legt zum neuen Abo
        // sofort eine Rechnung an (`billing_reason: subscription_create`,
        // `total: 0`), markiert sie als `paid`, weil an null Euro nichts offen
        // bleibt, und meldet `invoice.paid` — im selben Augenblick, in dem die
        // Kasse das Geld genommen hat. Ohne diese Zeile entstand daraus unten
        // eine zweite bezahlte Zahlung über den Betrag des Abos, ein zweiter
        // Zugang und ein Zyklus-Zähler, der der Abbuchung vorauslief. Am
        // 09.09.2026 gegen ein echtes Stripe-Testkonto beobachtet.
        //
        // Geprüft wird es hier und nicht in `openCycle()`, weil der Zyklus-Pfad
        // die einzige Stelle ist, die einen Betrag **erbt** statt ihn zu
        // erfragen: eine Zeile, die es schon gibt, trägt ihren eigenen.
        if (! $payment && $this->nothingToCharge($remote)) {
            return null;
        }

        // The one payment a site legitimately never created: a cycle the
        // provider charged on its own, on an agreement this site *did* create.
        // The row is written here rather than refused, because the alternative
        // is a customer paying every month into a system that has no record of
        // it. The evidence is the agreement, not the caller: the subscription id
        // comes from the provider's own answer.
        $payment ??= DB::transaction(fn () => $this->openCycle($providerId, $remote));

        if (! $payment) {
            // A payment this site never created. Nothing to fulfil, and nothing
            // to create either: an id we did not issue is not evidence of an
            // order, whatever the provider says about it.
            //
            // Logged, though. The one way this happens to a real site is a
            // checkout that died between the provider call and the id being
            // stored — the buyer pays, and without this line nobody ever hears
            // about it.
            Log::warning('statamic-payments: webhook for an unknown payment id.', [
                'provider' => $this->gateway->provider(),
                'provider_id' => $providerId,
            ]);

            return null;
        }

        // Under the row's brand: a webhook arrives with none, and the events
        // below (paid, renewed, cycle failed) are heard by brand-aware
        // listeners. Brand 0 or no sibling: as before.
        return Brands::runFor($payment->brand_id, fn () => $this->act($payment, $remote, $announcedFailure));
    }

    protected function act(Payment $payment, ?RemotePayment $remote, bool $announcedFailure): Payment
    {
        // Vor der Statusfrage, und mit Absicht: eine zurueckgebuchte Zahlung
        // steht beim Anbieter weiter auf `paid`. Wer erst unten einsteigt,
        // erfuellt sie noch einmal und merkt von der Rueckbuchung nichts.
        foreach ($remote->failedRefunds ?? [] as $failure) {
            app(Refunds::class)->releaseFailed($payment, $failure);
        }

        foreach ($remote->pendingRefunds ?? [] as $pending) {
            app(Refunds::class)->noteUnderWay($payment, $pending);
        }

        $this->noteChargeback($payment, $remote);

        // Und danach nicht mehr erfuellen.
        //
        // `isPaid()` kennt nur den Status, und eine zurueckgebuchte
        // Mollie-Zahlung steht weiter auf `paid`. Ohne diese Zeile buchte
        // derselbe Aufruf erst die Rueckbuchung und erfuellte die Bestellung
        // danach trotzdem: Zugang zu einem Produkt, dessen Geld laut eigenem
        // Protokoll schon weg ist. Der Fall tritt ein, wenn die erste
        // erfolgreiche Zustellung fuer diese Kennung erst **nach** der
        // Rueckbuchung ankommt — ein verlorener erster Webhook reicht.
        if (($payment->fresh() ?? $payment)->charged_back_at !== null) {
            Log::warning('statamic-payments: a payment that has been charged back was not fulfilled.', [
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'provider_id' => $payment->provider_id,
            ]);

            // Not fulfilled, but a refund that came with it is still money back.
            if ($remote) {
                $this->noteRefunds($payment, $remote);
            }

            return $payment->fresh() ?? $payment;
        }

        if (! $remote || ! $remote->isPaid()) {
            if ($remote && ! $this->onlyFulfil) {
                $this->recordUnpaid($payment, $remote);
                $this->announceFailedCycle($payment, $remote, $announcedFailure);
            }

            return $payment;
        }

        $payment = $this->fulfilOnce($payment, $remote);

        // Nach der Erfuellung, mit Absicht: eine erstattete Mollie-Zahlung
        // steht weiter auf `paid`. Kommt die erste erfolgreiche Zustellung
        // erst nach einer vollen Erstattung, wird so erst gewaehrt und dann
        // entzogen. Andersherum liefe `WithdrawOnRefund` ins Leere und der
        // Zugang bliebe offen.
        $this->noteRefunds($payment, $remote);

        return $payment->fresh() ?? $payment;
    }

    /**
     * Erstattungen, wenn der Anbieter welche an der Zahlung fuehrt.
     *
     * Mollie meldet sie nicht als eigenes Ereignis, sondern ruft den Webhook
     * der Zahlung auf; die Liste kommt deshalb mit {@see RemotePayment}.
     * Stripe hat eigene Ereignisse und liefert hier nichts. Jede Erstattung
     * unter ihrer eigenen Kennung: {@see Refunds::record()} bucht eine
     * bekannte kein zweites Mal.
     */
    protected function noteRefunds(Payment $payment, RemotePayment $remote): void
    {
        if ($remote->refunds === []) {
            return;
        }

        $refunds = app(Refunds::class);

        foreach ($remote->refunds as $refund) {
            $refunds->fromProvider($payment, $refund);
        }
    }

    /**
     * Eine Rueckbuchung, wenn der Anbieter eine meldet.
     *
     * Mollie kuendigt sie nicht als eigenes Ereignis an, sondern als
     * Zustandsaenderung an der Zahlung — der Webhook traegt wie immer nur deren
     * Kennung, und der Betrag steht in der Antwort. Stripe hat ein eigenes
     * Ereignis und geht deshalb gar nicht hier durch.
     *
     * Ohne Kennung wird nichts gebucht: {@see Chargebacks::record()} ist ueber
     * genau die idempotent, und eine Buchung ohne sie entzieht bei jeder
     * weiteren Zustellung erneut den Zugang.
     */
    protected function noteChargeback(Payment $payment, ?RemotePayment $remote): void
    {
        if (! $remote || ! $remote->chargedBackCent || $remote->chargedBackCent <= 0) {
            return;
        }

        $reference = trim((string) ($remote->chargebackReference ?? ''));

        if ($reference === '') {
            Log::warning('statamic-payments: the provider reported money charged back but named no reference for it; nothing was recorded.', [
                'payment_id' => $payment->getKey(),
                'provider_id' => $payment->provider_id,
            ]);

            return;
        }

        app(Chargebacks::class)->record($payment, $reference, $remote->chargedBackCent);
    }

    /**
     * Ein Zyklus eines laufenden Abos, der nicht bezahlt wurde.
     *
     * `SubscriptionStartFailed` deckt das andere Ende ab — Geld kam an und es
     * entstand keine Vereinbarung. Das hier ist der Fall, der viel oefter
     * eintritt und bisher unsichtbar war: ein Abo laeuft seit Monaten, die
     * Karte laeuft ab, und dieses Paket spiegelte den Anbieterstatus, ohne je
     * etwas dazu zu sagen.
     *
     * Erkannt an der Vereinbarung, die der **Anbieter** nennt, nicht an einer
     * Behauptung des Aufrufers: `subscriptionId` steht auf der Antwort des
     * Anbieters. Ein gefaelschter Aufruf kann damit hoechstens eine Mahnstrecke
     * fuer eine Vereinbarung anstossen, die es wirklich gibt und deren Zahlung
     * der Anbieter wirklich als nicht bezahlt fuehrt.
     */
    protected function announceFailedCycle(Payment $payment, RemotePayment $remote, bool $announcedFailure = false): void
    {
        if (! $remote->subscriptionId) {
            return;
        }

        // `open` ist kein Fehlschlag. Eine Lastschrift unterwegs ist genau das,
        // und wer sie anmahnt, mahnt jemanden, dessen Geld gerade fliesst.
        //
        // **Ausser der Anbieter sagt ausdruecklich, dass sie gescheitert ist.**
        // Und das ist bei Stripe der Normalfall, nicht die Ausnahme: eine
        // Rechnung, deren Abbuchung fehlschlug, bleibt waehrend des ganzen
        // Wiederholungsfensters `open` und wird erst danach `uncollectible` —
        // wenn das Konto so eingestellt ist. Nur auf den Status zu sehen hiess
        // also: auf Stripe beginnt nie eine Mahnstrecke. Gefunden, weil der
        // Test die eine Form gestellt hatte, die funktioniert.
        //
        // Der Behauptung des Aufrufers wird dabei nichts geglaubt, was ihm
        // nuetzt: das Ereignis ist signiert, und es entscheidet nur, ob eine
        // **nicht bezahlte** Zahlung als Fehlschlag gilt. Ein „bezahlt" kann es
        // nicht herbeifuehren — das steht drei Zeilen weiter oben und kommt
        // weiter allein vom Anbieter.
        // `canceled` gehoert **nicht** dazu, anders als bei `recordUnpaid()`.
        // Eine abgebrochene Zahlung ist kein gescheiterter Einzug: bei Stripe
        // ist eine `void` gesetzte Rechnung genau das, ein Handgriff im
        // Dashboard. Wer sie storniert, will keine drei Mahnbriefe ausloesen.
        $failed = in_array($remote->status, [Payment::STATUS_FAILED, Payment::STATUS_EXPIRED], true);

        if (! $failed && ! $announcedFailure) {
            return;
        }

        $subscription = Subscription::forCycle((string) $payment->provider, $remote->subscriptionId, $remote->metadata);

        if (! $subscription || ! $subscription->isLive()) {
            // Eine beendete Vereinbarung wird nicht angemahnt. Ohne diese Zeile
            // bekaeme jemand, der gerade gekuendigt hat, drei Mahnungen.
            //
            // Gesagt wird es trotzdem, und zwar genau fuer den Fall, der teuer
            // ist: die Zeile steht lokal auf gekuendigt, weil `Dunning::end()`
            // sie beendet hat — und der Anbieter bucht weiter ab, weil seine
            // Kuendigung scheiterte. Der einzige Hinweis darauf war bisher eine
            // einzige Zeile im Augenblick des Fehlschlags; jeder weitere Zyklus
            // verschwand danach kommentarlos hier. Ein Anbieter, der zu einem
            // hier beendeten Abo noch Zyklen schickt, ist eine Meldung wert.
            if ($subscription) {
                Log::warning('statamic-payments: a cycle arrived for an agreement this site has already ended; the provider may still be charging it.', [
                    'subscription_id' => $subscription->getKey(),
                    'status' => $subscription->status,
                    'provider_status' => $remote->status,
                ]);
            }

            return;
        }

        SubscriptionCycleFailed::dispatch($subscription, $payment->fresh() ?? $payment, $remote->status);
    }

    /** The provider's own answer, or null if it would not give one. */
    protected function fetch(string $providerId): ?RemotePayment
    {
        try {
            return $this->gateway->fetch($providerId);
        } catch (ProviderUnavailable $e) {
            // Not swallowed, and this is the one exception to the rule below.
            //
            // "The provider would not answer" covers two very different things:
            // an id this account never issued, and an outage. For both
            // providers the difference decides everything. Mollie redelivers
            // only on a non-2xx (10 calls over 26 hours,
            // https://docs.mollie.com/reference/webhooks), so a 200 during an
            // outage ends the retries. For Stripe, too: the event id is
            // claimed before this runs, so a
            // delivery that returns quietly during an outage never comes back —
            // not on a retry, not from the Resend button. A buyer paid, and the
            // only trace is a warning nobody reads.
            //
            // So a gateway that says "ask again later" is allowed to say it,
            // and the caller decides what to do about it.
            throw $e;
        } catch (PDOException $e) {
            // This site's own database, asked on the way by an adapter. It says
            // nothing about the payment either, and a 200 would end the retries.
            throw $e;
        } catch (Throwable $e) {
            // Most often a 404 for an id this account never issued, which is
            // the ordinary shape of a stray or forged call. A real outage looks
            // the same from here; the provider redelivers, so nothing is lost.
            Log::warning('statamic-payments: the provider would not answer for this id.', [
                'provider_id' => $providerId,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The row the provider is carrying our own id for.
     *
     * The rescue for a checkout that died mid-flight: `metadata.payment_id` is
     * sent to the provider precisely so a payment can still be recognised when
     * the provider id never made it back into the row.
     */
    protected function recover(string $providerId, ?RemotePayment $remote): ?Payment
    {
        $id = $remote?->metadata['payment_id'] ?? null;

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        $payment = Payment::query()
            ->where('provider', $this->gateway->provider())
            ->whereKey((int) $id)
            ->first();

        if (! $payment) {
            return null;
        }

        Log::warning('statamic-payments: recovered a payment by metadata; the provider id was never stored.', [
            'payment_id' => $payment->getKey(),
            'provider_id' => $providerId,
        ]);

        $payment->forceFill(['provider_id' => $providerId])->save();

        return $payment->fresh() ?? $payment;
    }

    /**
     * Ein Zyklus, für den der Anbieter ausdrücklich null Cent oder weniger nennt.
     *
     * `null` ist nicht `0`. Sagt der Anbieter über den Betrag nichts — ein Feld,
     * das seine API-Fassung nicht führt, eine gekürzte Antwort, Mollie, das
     * dieses Feld gar nicht setzt —, bleibt es beim geerbten Betrag und damit
     * beim bisherigen Verhalten. Nur eine Zahl, die wirklich dasteht, entscheidet.
     *
     * **Und weniger als null ist erst recht nichts.** Eine Rechnung über einen
     * negativen `total` ist die anteilige Gutschrift, die Stripe bei einem
     * Downgrade mitten im Zeitraum schreibt. Sie steht auf `paid` — an einer
     * Rechnung, die Geld zurückgibt, bleibt nichts offen —, sie nennt das Abo,
     * und `!== 0` ließ sie bis v1.23.1 durch. Dahinter entstand genau der
     * Schaden, gegen den diese Prüfung überhaupt existiert, nur mit umgekehrtem
     * Vorzeichen: eine bezahlte Zeile über den vollen Abo-Betrag für einen
     * Zeitraum, in dem Geld **heraus**ging.
     *
     * Der Grund der Rechnung wird bewusst **nicht** gelesen. Auch ein
     * `subscription_cycle` über null Euro geht denselben Weg — ein Gutschein
     * über 100 %, ein ausgesetzter Monat —, und das ist gewollt: eine Zeile
     * über den vollen Abo-Betrag für einen Zeitraum, in dem kein Geld floss,
     * wäre in jeder Auswertung eine Erfindung, und der Betrag ist hier geerbt,
     * nicht belegt.
     *
     * Der Preis dafür, vollständig: ohne Zahlung verlängert dieser Zeitraum
     * keinen Zugang, denn verlängert wird nur gegen eine bezahlte Zahlung. Und
     * es läuft auch `Subscriptions::recordCycle()` nicht, damit kein
     * `refresh()`, damit bleibt `next_payment_at` auf dem alten Datum stehen —
     * der Kunde **verliert Zugang**, und die Vereinbarung sieht auf dem Schirm
     * überfällig aus, obwohl der Anbieter zufrieden ist. Deshalb ist der
     * Abbruch nicht still.
     *
     * **Nur der Erstzyklus ist leise.** Er ist der Probezeitfall, er kommt bei
     * jeder Anmeldung, und eine Warnung, die immer klingelt, wird nicht
     * gelesen. Unterschieden wird an `times_charged`: die Spalte startet auf 0
     * ({@see Subscriptions::startFromPayment()}) und wird ausschließlich von
     * `recordCycle()` hochgezählt, ist an dieser Stelle also genau dann 0, wenn
     * noch kein Zyklus gezählt wurde. `next_payment_at` taugt dafür nicht: es
     * wird bei der Anlage auf `nextPaymentAt ?? startsAt` gesetzt und liegt
     * damit schon beim allerersten Webhook in der Vergangenheit, wenn der
     * Anbieter kein Datum mitgeschickt hat.
     *
     * Die Abfrage kostet nichts auf dem heißen Pfad: sie steht **hinter** dem
     * Veto, und ein gewöhnlicher Zyklus mit Betrag — oder einer ohne
     * Betragsangabe — kommt hier nie an. Ein Abo, das diese Zeile nicht kennt,
     * gilt als kein Erstzyklus und warnt: ein bezahlter Zyklus für eine
     * Vereinbarung ohne Zeile ist nie der harmlose Fall.
     */
    protected function nothingToCharge(?RemotePayment $remote): bool
    {
        if (! $remote?->subscriptionId || $remote->amountCent === null || $remote->amountCent > 0) {
            return false;
        }

        $timesCharged = Subscription::forCycle($this->gateway->provider(), $remote->subscriptionId, $remote->metadata)?->times_charged;

        $erstzyklus = $timesCharged !== null && (int) $timesCharged === 0;

        $message = 'statamic-payments: the provider says this cycle is worth nothing; no payment was booked, no access was extended and the next payment date was not moved.';

        $context = [
            'provider' => $this->gateway->provider(),
            'provider_id' => $remote->providerId,
            'provider_subscription_id' => $remote->subscriptionId,
            'amount_cent' => $remote->amountCent,
            'times_charged' => $timesCharged === null ? null : (int) $timesCharged,
            'first_cycle' => $erstzyklus,
        ];

        if ($erstzyklus) {
            Log::info($message, $context);
        } else {
            Log::warning($message, $context);
        }

        return true;
    }

    /**
     * A row for a cycle the provider charged without being asked.
     *
     * Everything about it is taken from the agreement, never from the webhook:
     * the product, the amount, the currency and who it is for. A forged call
     * naming a real subscription id therefore cannot invent an amount — the
     * worst it can do is create a row for a payment the provider will not
     * confirm, and `isPaid()` is checked afterwards.
     *
     * **Hier gibt es keine aufrufende Strecke und deshalb keine Naht.** Der
     * Anbieter treibt, niemand kann dieser Zahlung etwas mitgeben. Was sie
     * trotzdem braucht, wird geerbt: was der Aufrufer der ersten Zahlung dieses
     * Abos an `meta` mitgab, gilt auch für ihre Zyklen. Sonst hätte eine
     * Abo-Rechnung ab dem zweiten Monat keine Anschrift, und das ist genau der
     * Beleg, der über 250 EUR eine Pflichtangabe vermissen lässt — bei der
     * Umsatzart, die diese Grenze am ehesten reißt.
     *
     * Das Land wird **nicht** geerbt. Es trägt der Anbieter nach, noch vor
     * `PaymentPaid`, und was der Kartenherausgeber sagt, ist der bessere
     * Nachweis. Ein geerbtes Land stünde ihm im Weg.
     */
    protected function openCycle(string $providerId, ?RemotePayment $remote): ?Payment
    {
        if (! $remote?->subscriptionId) {
            return null;
        }

        // Earlier ids of the row count too, see Subscription::forProviderId().
        $subscription = Subscription::forCycle($this->gateway->provider(), $remote->subscriptionId, $remote->metadata);

        if (! $subscription) {
            // Its own alarm, not the generic "unknown payment id" further up.
            // This is the shape a phantom agreement takes: the provider charging
            // on a rhythm for something this site has no row for. Told apart
            // from a stray webhook by the fact that it names an agreement.
            Log::error('statamic-payments: a cycle arrived for an agreement this site has no record of. Someone may be being charged for nothing.', [
                'provider_subscription_id' => $remote->subscriptionId,
                'provider_id' => $providerId,
            ]);

            return null;
        }

        $abzug = (int) $subscription->amount_cent - $subscription->chargedCent();

        $payment = Payment::create([
            'provider' => $this->gateway->provider(),
            'provider_id' => $providerId,
            // Geerbt, nicht erfragt. Dieser Zyklus entsteht im Webhook des
            // Anbieters, wo keine Marke gesetzt ist; `Brands::stampId()` gäbe
            // hier 0 zurück und die Zahlung wäre im Kundenbereich für niemanden
            // sichtbar. Sie gehört der Marke, die das Abo verkauft hat.
            'brand_id' => $subscription->brand_id,
            'product' => $subscription->product,
            // What the provider charged this cycle: the price minus a running
            // coupon (statamic-offers O6). The coupon is named on the row the
            // same way a checkout names one.
            'amount_cent' => $subscription->chargedCent(),
            'discount_code' => $abzug > 0 ? (string) data_get($subscription->meta, 'coupon.code') : null,
            'discount_cent' => $abzug > 0 ? $abzug : null,
            'currency' => $subscription->currency,
            'status' => Payment::STATUS_OPEN,
            'email' => $remote->email ?: $subscription->email,
            'name' => $subscription->name,
            'customer_reference' => $subscription->customer_reference,
            // Leer, und das mit Absicht: `Subscriptions::recordCycle()` füllt
            // die Spalte mit einem bedingten UPDATE auf `whereNull`, und das
            // ist der Anspruch, an dem eine zweite Zustellung desselben Zyklus
            // scheitert. Sie hier zu setzen hiesse, jeden Zyklus ungezählt zu
            // lassen. Der Zeiger für einen Listener steht deshalb in `meta`.
            'subscription_id' => null,
            'meta' => $this->fromTheFirstPayment($subscription),
        ]);

        // A line, like every other payment has. Without one
        // `Payment::itemsTotalCent()` reads zero for a cycle, and any report
        // built over lines silently leaves out all recurring revenue.
        //
        // **Der Name stand bis 07.09.2026 als roher Handle darin.** Auf der
        // Rechnung eines Zyklus las der Käufer damit `offer:choiraccelerator-raten`
        // statt „ChoirAccelerator" — die Erstzahlung nimmt den Namen aus dem
        // Katalog, und ab der zweiten Rate wechselte die Beschriftung stumm.
        // `InvoiceWriter` druckt `item.name` unverändert, holt für eine
        // vorhandene Position also nichts nach.
        //
        // Dazu die Zuordnung: die wievielte Rate von wie vielen. `times` am Abo
        // ist die Zahl der **verbleibenden** Einzüge nach der ersten (siehe
        // `Subscriptions::startFromPayment()`), das Ganze also `times + 1`. Und
        // `times_charged` zählt die bereits verbuchten Zyklen; die erste Rate
        // war die Erstzahlung, diese hier ist somit `times_charged + 2`.
        // Gezählt wird vor `recordCycle()`, das gleich danach hochzählt.
        $catalogue = app(Catalogue::class);
        $katalog = $catalogue->find($subscription->product);
        $name = is_string($katalog['name'] ?? null) && $katalog['name'] !== ''
            ? $katalog['name']
            : $subscription->product;

        PaymentItem::create([
            'payment_id' => $payment->getKey(),
            'product' => $subscription->product,
            'name' => Subscriptions::lineLabel(
                $name,
                (string) $subscription->interval,
                $subscription->times === null ? null : ((int) $subscription->times) + 1,
                ((int) $subscription->times_charged) + 2,
                (int) $subscription->amount_cent,
                $subscription->currency,
            ),
            'amount_cent' => $subscription->amount_cent,
            'quantity' => 1,
            'discount_cent' => $abzug,
            'kind' => PaymentItem::KIND_PRIMARY,
        ]);

        if ($katalog !== null && app()->bound(HoldsStock::class)) {
            Stock::holdCycle($payment, $catalogue->physicalHandles($katalog));
        }

        return $payment;
    }

    /**
     * Was ein Zyklus von der ersten Zahlung seines Abos mitbekommt.
     *
     * Zwei Dinge, und beide stehen da, bevor `PaymentPaid` feuert:
     *
     * 1. Die Angaben, die die aufrufende Strecke der ersten Zahlung mitgab.
     *    Die Anschrift ändert sich nicht dadurch, dass ein Monat vergeht.
     * 2. Ein Zeiger auf das Abo. Die Spalte `subscription_id` steht zu diesem
     *    Zeitpunkt noch nicht (siehe oben), ein Listener hätte sonst nichts in
     *    der Hand als die Kundenkennung und eine Rückwärtssuche.
     *
     * Nicht mitgeerbt wird, was das Paket in `meta` selbst führt. Ein
     * `subscription_intent` gehört der Zahlung, die das Abo begonnen hat, und
     * ein `refunds` der Zahlung, die erstattet wurde.
     *
     * @return array<string, mixed>
     */
    protected function fromTheFirstPayment(Subscription $subscription): array
    {
        $first = Payment::query()
            ->where('subscription_id', $subscription->getKey())
            ->orderBy('id')
            ->first();

        $inherited = $first === null ? [] : array_diff_key(
            $first->meta ?? [],
            array_flip(PaymentDetails::RESERVED_META),
        );

        // Gesperrt für Aufrufer, aber vom Paket selbst gesetzt und geprüft: für
        // wen gekauft wurde, gilt für jeden Zyklus wie für die erste Zahlung.
        if ($first !== null && ($subject = PurchaseSubject::fromMeta($first->meta)) !== null) {
            $inherited[PurchaseSubject::META_KEY] = $subject;
        }

        return $inherited + [
            'cycle_of' => array_filter([
                'subscription_id' => $subscription->getKey(),
                'first_payment_id' => $first?->getKey(),
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * End a payment the provider never answered.
     *
     * Nobody got an address to pay at, so it ends like a checkout that expired
     * and frees what it holds: the stock here, a coupon through `PaymentFailed`.
     * False if it moved on meanwhile; the model then carries its current state.
     */
    public function expireUnanswered(Payment $payment): bool
    {
        $ended = Payment::query()->whereKey($payment->getKey())->where('status', Payment::STATUS_INITIATED)
            ->update(['status' => Payment::STATUS_EXPIRED]) === 1;
        $payment->refresh();

        if ($ended) {
            $this->recordUnpaid($payment, new RemotePayment((string) $payment->provider_id, Payment::STATUS_EXPIRED));
        }

        return $ended;
    }

    protected function recordUnpaid(Payment $payment, RemotePayment $remote): void
    {
        if ($payment->isFulfilled()) {
            // A fulfilled payment is not downgraded. `normalise()` turns every
            // status this package has not met into `open`, so without this line
            // one unfamiliar provider status would reopen a finished order —
            // and a listener on PaymentFailed would revoke access from someone
            // who paid.
            return;
        }

        if ($payment->status !== $remote->status) {
            if (! Payment::query()->whereKey($payment->id)->whereNull('fulfilled_at')
                ->update(['status' => $remote->status])) {
                return;
            }
            $payment = $payment->fresh() ?? $payment;
        }

        if (! in_array($remote->status, [Payment::STATUS_FAILED, Payment::STATUS_EXPIRED, Payment::STATUS_CANCELED], true)) {
            return;
        }

        Stock::release($payment);

        // Same conditional-update claim as fulfilment, for the same reason: two
        // deliveries arriving together both read `open` and would both announce
        // the failure. A "your payment failed" mail twice is a support ticket.
        $claimed = Payment::query()
            ->whereKey($payment->getKey())
            ->whereNull('fulfilled_at')->whereNull('failed_notified_at')
            ->update(['failed_notified_at' => now(), 'updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        PaymentFailed::dispatch($payment->fresh() ?? $payment);
    }

    /**
     * Fulfil a payment there was never anything to charge for.
     *
     * There is no provider to ask, so the usual "never believe the caller" rule
     * has nothing to check against. That is safe here for one reason and it is
     * worth stating: this is only reachable from `Checkout::start()`, after the
     * **catalogue** priced the basket at zero. Nothing a browser sent decided
     * that. It goes through the same claim as every other fulfilment, so a
     * double submit still delivers once.
     */
    public function fulfilFree(Payment $payment): Payment
    {
        return $this->fulfilOnce($payment, new RemotePayment(
            providerId: (string) $payment->provider_id,
            status: Payment::STATUS_PAID,
            metadata: ['free' => true],
            email: $payment->email,
        ));
    }

    protected function fulfilOnce(Payment $payment, RemotePayment $remote, bool $retry = true): Payment
    {
        // The claim is staked in the database, not in PHP. A read-then-write
        // ("is it fulfilled? no, then fulfil") loses to a second request that
        // reads before the first writes — which is exactly what a redelivery
        // arriving twice within milliseconds looks like.
        [$claimed, $payment] = DB::transaction(function () use ($payment) {
            $now = now();
            $claimed = Payment::query()
                ->whereKey($payment->getKey())
                ->where(fn ($q) => $q->where('amount_cent', 0)->orWhereColumn('refunded_cent', '<', 'amount_cent'))
                ->whereNull('charged_back_at')->whereNull('fulfilled_at')
                ->update([
                    'status' => Payment::STATUS_PAID,
                    'paid_at' => $now,
                    'fulfilled_at' => $now,
                    'updated_at' => $now,
                ]);

            $payment = $payment->fresh() ?? $payment;

            if ($claimed) {
                Stock::commit($payment);
            }

            return [$claimed, $payment];
        });

        // A Stripe refund may have arrived first. Keep the payment history
        // without granting access or triggering the invoice listeners.
        if ($claimed === 0 && ! $payment->fulfilled_at && $payment->amount_cent > 0
            && $payment->refunded_cent >= $payment->amount_cent) {
            Payment::query()->whereKey($payment->id)->whereNull('fulfilled_at')
                ->whereColumn('refunded_cent', '>=', 'amount_cent')
                ->update(['status' => Payment::STATUS_PAID, 'paid_at' => $payment->paid_at ?? now()]);

            $payment = $payment->fresh() ?? $payment;

            if ($payment->fulfilled_at || $payment->refunded_cent >= $payment->amount_cent) {
                return $payment;
            }
        }

        // The refund that blocked the claim failed in the meantime. Its own
        // event saw a payment that was not paid yet and left it alone, so this
        // delivery tries once more. Decided on the row, not on the number of
        // changed rows: MySQL can report 0 for a match that changes nothing.
        if ($claimed === 0 && $retry && ! $payment->fulfilled_at && $payment->charged_back_at === null
            && $payment->refunded_cent < $payment->amount_cent) {
            return $this->fulfilOnce($payment, $remote, false);
        }

        if ($claimed === 0) {
            // Someone else already has it. Not an error — the ordinary result
            // of a provider doing its job — so it is silent.
            //
            // Nur den Namen noch nachtragen, wenn keiner da ist. Bei einem
            // Stripe-Abo kann `invoice.paid` den Claim vor der Checkout-Session
            // gewinnen; die Rechnung nennt keinen Namen, die Session schon.
            // Ohne diese Zeile ginge er fuer immer verloren. Als bedingtes
            // UPDATE, damit ein gleichzeitiger Gewinner nichts verliert.
            if ($remote->name !== null && trim($remote->name) !== '' && trim((string) $payment->name) === '') {
                Payment::query()
                    ->whereKey($payment->getKey())
                    ->where(fn ($q) => $q->whereNull('name')->orWhereRaw('trim(name) = ?', ['']))
                    ->update(['name' => mb_substr(trim($remote->name), 0, 255), 'updated_at' => now()]);

                $payment = $payment->fresh() ?? $payment;
            }

            return $payment;
        }

        // Alles zwischen Claim und Ereignis steht unter derselben Freigabe wie
        // der Dispatch. Wirft ein Schreibzugriff oder die Abbruch-Bereinigung,
        // bliebe der Claim sonst stehen: jede Wiederholung saehe
        // `claimed === 0` und schwiege, bezahlt und nie ausgeliefert.
        try {
            $payment = $this->recordWhatTheProviderSaid($payment, $remote);

            // Wer doch noch bezahlt, ist nicht mehr abgesprungen. Vor dem Ereignis,
            // damit ein Listener, der `abandoned_notified_at` liest, die Wahrheit
            // sieht und nicht die Geschichte.
            app(Abandonment::class)->settled($payment);

            Stock::announceUnavailable($payment);
            PaymentPaid::dispatch($payment);
        } catch (Throwable $e) {
            // Give the claim back and let the provider try again. The
            // alternative — keeping it — books the order as fulfilled while
            // nothing was delivered, and no retry ever comes.
            try {
                $this->releaseClaim($payment);

                Log::error('statamic-payments: fulfilment failed after the claim; the claim was released for redelivery.', [
                    'payment_id' => $payment->getKey(),
                    'exception' => $e->getMessage(),
                ]);
            } catch (Throwable $freigabe) {
                // Oft dieselbe verlorene Verbindung, an der eben schon etwas
                // starb. Ohne diesen Fang ginge der urspruengliche Fehler
                // verloren, und der Claim steht noch: ein Mensch muss ran.
                Log::critical('statamic-payments: fulfilment failed after the claim and releasing the claim failed too; the payment is marked fulfilled but nothing was delivered. Check it by hand.', [
                    'payment_id' => $payment->getKey(),
                    'original' => $e->getMessage(),
                    'release' => $freigabe->getMessage(),
                ]);
            }

            // Immer der urspruengliche Fehler, nie der Ersatz.
            throw $e;
        }

        $this->followTheAgreement($payment, $remote);

        return $payment->fresh() ?? $payment;
    }

    /**
     * Was der Anbieter zu dieser Zahlung belegt, in die freien Spalten.
     *
     * Laeuft nach dem Claim und vor `PaymentPaid`, innerhalb der Freigabe in
     * `fulfilOnce()`: wirft hier etwas, wird der Claim zurueckgegeben.
     */
    protected function releaseClaim(Payment $payment): void
    {
        Payment::query()
            ->whereKey($payment->getKey())
            ->update([
                'fulfilled_at' => null,
                'updated_at' => now(),
            ]);
    }

    protected function recordWhatTheProviderSaid(Payment $payment, RemotePayment $remote): Payment
    {
        if ($remote->email && ! $payment->email) {
            $payment->forceFill(['email' => $remote->email])->save();
            $payment = $payment->fresh() ?? $payment;
        }

        // Der Name, aber nur wenn keiner da ist: ein vom Funnel gesetzter hat
        // Vorrang, ein leerer des Anbieters ueberschreibt nichts.
        if ($remote->name !== null && trim($remote->name) !== '' && trim((string) $payment->name) === '') {
            // Die Spalte ist varchar(255); ein ueberlanger Fremdwert darf die
            // Auslieferung nach dem Claim nicht werfen lassen.
            $payment->forceFill(['name' => mb_substr(trim($remote->name), 0, 255)])->save();
            $payment = $payment->fresh() ?? $payment;
        }

        // Das Land, aber nur wenn keines da ist.
        //
        // Was der Anbieter sagt, ist der bessere Beleg — es kommt vom
        // Kartenherausgeber oder der Bank und ist damit einer der zwei
        // Nachweise, die die EU bei einer digitalen Leistung an Verbraucher
        // verlangt. Ein bereits eingefrorenes Land wird trotzdem nicht
        // ueberschrieben: eine Rechnung, die sich nachtraeglich aendert, ist
        // keine.
        if ($remote->country && ! $payment->country) {
            $payment->forceFill([
                'country' => $remote->country,
                'country_source' => $payment->provider,
            ])->save();
            $payment = $payment->fresh() ?? $payment;
        }

        // Woran der Kaeufer seine Karte wiedererkennt, aber nur wenn noch
        // nichts da ist.
        //
        // Gebraucht wird es erst spaeter, auf der Seite eines
        // Nachfassangebots: die darf nicht abbuchen, ohne vorher zu sagen,
        // womit. Zu holen ist es aber nur jetzt, waehrend der Anbieter die
        // Zahlung noch beschreibt.
        //
        // **Jedes Feld für sich, und nur was der Anbieter für genau diese
        // Zahlung belegt.** Vorher hingen beide an den vier Ziffern: nennt der
        // Anbieter die Kartenmarke ohne Nummer — bei Wallet-Zahlungen der
        // Normalfall —, ging die Marke verloren; und nannte er die Nummer ohne
        // Marke, wurde eine bereits eingetragene Marke mit `null`
        // überschrieben. Auf der Seite eines Nachfassangebots steht dann
        // entweder nichts oder etwas, das aus zwei Antworten
        // zusammengesetzt ist. Beides ist eine Behauptung, keine Auskunft.
        //
        // Eingefroren bleibt eingefroren: was einmal steht, wird von einer
        // späteren Antwort nicht mehr geändert. Der Anbieter beschreibt bei
        // einer Folgeabbuchung die Karte des Mandats, nicht die der
        // Erstzahlung — die beiden dürfen sich nicht gegenseitig überschreiben.
        // Leer zählt wie nicht gesetzt. Eine Spalte, in der ein `''` steht — aus
        // einer älteren Fassung, aus einem Import —, wäre sonst für immer
        // gesperrt: sie sieht belegt aus und sagt nichts.
        $frei = static fn (?string $wert): bool => $wert === null || trim($wert) === '';

        $karte = array_filter([
            'card_last4' => $frei($payment->card_last4) ? $remote->cardLast4 : null,
            'card_label' => $frei($payment->card_label) ? $remote->cardLabel : null,
            // Womit abgebucht werden darf, nach genau derselben Regel wie die
            // beiden Zeilen darueber: nur von der Zahlung, die das Mandat
            // erteilt hat, und einmal eingefroren nicht mehr geaendert.
            //
            // Das Einfrieren ist hier nicht Kosmetik, sondern der Punkt. Eine
            // Folgeabbuchung bekommt von Mollie ihr eigenes `mandateId`
            // zurueck; duerfte die Antwort zurueckschreiben, wanderte die
            // Kennung der Erstzahlung weg — und die naechste Abbuchung ginge
            // wieder gegen ein Mandat, das die Seite nie angekuendigt hat.
            //
            // Bewusst hier und nicht als Waechter im Model: der `updating`-
            // Waechter dort traegt eine Fehlermeldung nach § 356 Abs. 6 BGB und
            // gehoert der Zustimmung. Das Einfrieren haelt hier, weil diese
            // Methode die einzige Stelle ist, die die Spalte schreibt —
            // `PaymentDetails::ALLOWED` sperrt jeden Aufrufer aus, und
            // `Checkout::resume()` kopiert sie nicht mit. Wer das aendert,
            // braucht dann doch einen Waechter.
            'mandate_id' => $frei($payment->mandate_id) ? $remote->mandateId : null,
        ], static fn (?string $wert): bool => $wert !== null && trim($wert) !== '');

        if ($karte !== []) {
            $payment->forceFill($karte)->save();
            $payment = $payment->fresh() ?? $payment;
        }

        if (! $payment->email) {
            // Paid, and nowhere to deliver to. Not a reason to refuse the
            // money, but a listener that delivers by mail is about to have
            // nothing to work with, and that must not pass in silence.
            Log::warning('statamic-payments: paid without an address; delivery by email is not possible.', [
                'payment_id' => $payment->getKey(),
                'provider_id' => $payment->provider_id,
            ]);
        }

        return $payment;
    }

    /**
     * Keep the subscription row in step with the money.
     *
     * **After** fulfilment, deliberately. A cycle is first and foremost a
     * payment: it grants what it grants through `PaymentPaid`, exactly like a
     * one-off, so a listener needs to know nothing about subscriptions. What
     * happens here is bookkeeping on the agreement, and bookkeeping must never
     * stand between a customer and the thing they paid for.
     *
     * Nothing here throws. A subscription that could not be recorded is a row
     * to repair; a fulfilment claim released over it would make the provider
     * redeliver and the customer receive everything twice.
     */
    protected function followTheAgreement(Payment $payment, RemotePayment $remote): void
    {
        try {
            $this->bringTheAgreementUpToDate($payment, $remote);
        } catch (Throwable $e) {
            // Die Ausnahme selbst, nicht nur ihr Text: unter `exception`
            // schreibt Laravel den Stacktrace mit. Und ein Marker an der Zeile,
            // denn eine Logzeile allein sagt niemandem, welches Abo nie
            // nachgezaehlt wurde. `payments:agreement-catch-up` zieht nach.
            Log::error('statamic-payments: the agreement could not be brought up to date; the payment stands and is marked agreement_pending.', [
                'payment_id' => $payment->getKey(),
                'exception' => $e,
            ]);

            $this->markAgreementPending($payment, $e);
        }
    }

    /**
     * Alles nachholen, was an dieser Zahlung als offen vermerkt ist: den
     * Abo-Schritt (`agreement_pending`), dann die Verlaengerung des Zugangs
     * (`renewal_pending`). Eines haelt das andere nicht auf.
     *
     * @return bool true, wenn danach nichts mehr offen ist
     */
    public function catchUp(Payment $payment): bool
    {
        $agreement = ! isset($payment->meta['agreement_pending']) || $this->catchUpAgreement($payment);

        try {
            $renewal = Brands::runFor($payment->brand_id, fn () => app(EntitlementsBridge::class)->catchUpRenewal($payment));
        } catch (Throwable $e) {
            Log::error('statamic-payments: catching up a renewal failed again; the marker stays.', [
                'payment_id' => $payment->getKey(),
                'exception' => $e,
            ]);

            $renewal = false;
        }

        return $agreement && $renewal;
    }

    /**
     * Den Abo-Schritt einer Zahlung nachholen, die `agreement_pending` traegt.
     *
     * Fragt den Anbieter erneut, statt sich auf irgendetwas Gespeichertes zu
     * verlassen: ob die Zahlung ein Zyklus ist, sagt nur er. Liefert nichts aus
     * und loest kein `PaymentPaid` aus, die Zahlung ist laengst erfuellt. Was
     * hier laeuft, ist genau der Schritt, der damals gescheitert ist, und der
     * ist auf beiden Wegen wiederholbar: `recordCycle()` zaehlt per bedingtem
     * Update hoechstens einmal, `startFromPayment()` gibt ein schon angelegtes
     * Abo zurueck.
     *
     * @return bool true, wenn der Schritt durchlief und der Marker weg ist
     */
    public function catchUpAgreement(Payment $payment): bool
    {
        try {
            $remote = app(Gateways::class)->for($payment)->fetch((string) $payment->provider_id);

            // Under the row's brand, as on the webhook path (`fulfilOnce()`): this
            // runs from a console command with no brand current, and the events
            // the agreement step fires are heard by brand-aware listeners.
            Brands::runFor($payment->brand_id, fn () => $this->bringTheAgreementUpToDate($payment, $remote));
        } catch (Throwable $e) {
            Log::error('statamic-payments: catching up the agreement failed again; the marker stays.', [
                'payment_id' => $payment->getKey(),
                'exception' => $e,
            ]);

            $this->markAgreementPending($payment, $e);

            return false;
        }

        try {
            $zeile = Payment::query()->whereKey($payment->getKey())->first();

            if ($zeile) {
                $meta = $zeile->meta ?? [];
                unset($meta['agreement_pending']);
                $zeile->forceFill(['meta' => $meta])->saveQuietly();
            }
        } catch (Throwable $e) {
            // Der Schritt ist durch, nur der Marker steht noch. Der naechste
            // Lauf wiederholt den Schritt (wiederholbar, siehe oben) und
            // raeumt dann auf; dieser Lauf darf daran nicht abbrechen.
            Log::error('statamic-payments: the agreement was caught up but its marker could not be removed.', [
                'payment_id' => $payment->getKey(),
                'exception' => $e,
            ]);

            return false;
        }

        return true;
    }

    /** Der Abo-Schritt selbst. Wirft; die Aufrufer entscheiden, was das heisst. */
    protected function bringTheAgreementUpToDate(Payment $payment, RemotePayment $remote): void
    {
        $subscriptions = app(Subscriptions::class);

        // A payment the provider made on its own: a cycle of a running
        // agreement. The id comes from the provider, never from the caller.
        if ($remote->subscriptionId) {
            $subscriptions->recordCycle($payment, $remote->subscriptionId, $remote->metadata);

            return;
        }

        if ($payment->stock_status === 'unavailable') {
            return;
        }

        // A first payment that carried the intention to start one. Only now
        // is there a mandate to build it on.
        // A product may end another agreement of the same buyer
        // (`replaces`). What is left of the old period moves the new
        // agreement's first charge back, so it is worked out first.
        $replacements = app(SubscriptionReplacements::class);
        $new = $subscriptions->startFromPayment($payment, $replacements->creditDays($payment));
        $replacements->apply($payment, $new);
    }

    /**
     * Den Reparatur-Marker setzen oder fortschreiben.
     *
     * `since` bleibt beim ersten Scheitern stehen, `attempts` zaehlt mit. Wirft
     * selbst nie: wer hier scheitert, scheitert an derselben Datenbank, an der
     * der Abo-Schritt gerade gestorben ist, und das darf die stehende Zahlung
     * nicht mitreissen. Dann bleibt es bei der Logzeile oben, laut.
     */
    protected function markAgreementPending(Payment $payment, Throwable $e): void
    {
        try {
            $zeile = Payment::query()->whereKey($payment->getKey())->first();

            if (! $zeile) {
                return;
            }

            $meta = $zeile->meta ?? [];
            $vorher = is_array($meta['agreement_pending'] ?? null) ? $meta['agreement_pending'] : [];

            $meta['agreement_pending'] = [
                'since' => $vorher['since'] ?? now()->toIso8601String(),
                'last_attempt_at' => now()->toIso8601String(),
                'attempts' => (int) ($vorher['attempts'] ?? 0) + 1,
                'error' => mb_substr($e->getMessage(), 0, 500),
                'exception' => $e::class,
            ];

            $zeile->forceFill(['meta' => $meta])->saveQuietly();
        } catch (Throwable $markerFehler) {
            Log::critical('statamic-payments: the agreement_pending marker could not be written; this payment needs a manual look.', [
                'payment_id' => $payment->getKey(),
                'exception' => $markerFehler,
            ]);
        }
    }
}
