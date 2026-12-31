<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Models\Payment;

/**
 * A payment as the provider currently sees it.
 *
 * The only source of truth about whether money moved. Everything else in this
 * package treats a caller's claim as a hint that a status *may* have changed,
 * never as the status itself.
 */
final readonly class RemotePayment
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $providerId,
        public string $status,
        public array $metadata = [],
        public ?string $email = null,
        /**
         * The agreement this payment is a cycle of, if it is one.
         *
         * Read from the provider, never from the caller: it is what decides
         * whether a payment extends somebody's access or is a one-off, and a
         * webhook that could assert it would be a way to extend a subscription
         * nobody is paying for.
         */
        public ?string $subscriptionId = null,
        /**
         * The buyer's country, as the provider recorded it.
         *
         * Worth more than what somebody typed in a form: it comes from the
         * card issuer or the bank, which is one of the two non-contradictory
         * pieces of evidence the EU asks for on a digital sale to a consumer.
         * Only ever used to fill a gap — a country already frozen at checkout
         * is not overwritten, because an invoice must not change after the fact.
         */
        public ?string $country = null,
        /**
         * Die letzten vier Stellen der Karte, mit der bezahlt wurde.
         *
         * Nur ein Wiedererkennungszeichen fuer den Kaeufer, kein Zahlungsmittel:
         * eine Seite, die gleich ohne erneute Karteneingabe abbucht, muss sagen
         * koennen, welche Karte sie meint. Fehlt bei jeder Zahlungsart, die
         * keine Karte ist — dann sagt die Seite eben nichts Genaueres.
         */
        public ?string $cardLast4 = null,
        /** Die Marke der Karte, wie der Anbieter sie nennt („Mastercard"). */
        public ?string $cardLabel = null,
        /**
         * Das Mandat, das diese Zahlung hinterlassen hat.
         *
         * Die zweite Hälfte der Auskunft, deren erste `customer_reference` ist:
         * wer, und womit. Gebraucht wird sie bei einer Folgeabbuchung, denn die
         * Seite davor kündigt eine bestimmte Karte an — dieselbe, deren vier
         * Ziffern eine Zeile weiter oben stehen. Ohne die Kennung sucht der
         * Anbieter sich selbst ein gültiges Mandat des Kunden aus, und bei
         * jemandem mit zwei Karten sind Ankündigung und Abbuchung dann zwei
         * verschiedene Dinge.
         *
         * Vom Anbieter gelesen, nie vom Aufrufer: wer sie behaupten dürfte,
         * dürfte fremde Einzugsrechte belasten.
         *
         * Fehlt bei jeder Zahlung, die kein Mandat hinterlässt — eine einmalige
         * Zahlung ohne `sequenceType: first` tut das nicht. Dann bleibt es beim
         * bisherigen Verhalten, und der Anbieter wählt selbst.
         */
        public ?string $mandateId = null,
        /**
         * Wieviel von dieser Zahlung die Bank zurueckgeholt hat, in kleinsten
         * Einheiten.
         *
         * Null heisst „der Anbieter sagt dazu nichts", nicht „null Euro". Der
         * Unterschied entscheidet, ob ueberhaupt etwas gebucht wird.
         *
         * Getrennt von der Erstattung gefuehrt, weil es etwas anderes ist: eine
         * Erstattung hat jemand hier entschieden, eine Rueckbuchung jemand
         * dagegen. Sie kostet eine Gebuehr, hat eine Widerspruchsfrist und kann
         * noch gewonnen werden. In `refunded_cent` mitgezaehlt waere jede
         * Auswertung ueber beides falsch.
         *
         * Vom Anbieter gelesen, nie vom Aufrufer — wer sie behaupten duerfte,
         * duerfte fremden Zugang entziehen.
         */
        public ?int $chargedBackCent = null,
        /**
         * Die Kennung des Anbieters fuer diesen Widerspruch.
         *
         * Sie ist der Anspruch: `Chargebacks::record()` traegt sie in einen
         * Unique-Index ein, und eine zweite Zustellung derselben Rueckbuchung
         * faellt daran ab, statt den Zugang ein zweites Mal zu entziehen.
         */
        public ?string $chargebackReference = null,
        /**
         * Was diese Zahlung beim Anbieter wert ist, in kleinsten Einheiten.
         *
         * Wie bei `chargedBackCent` heisst `null` „der Anbieter sagt dazu
         * nichts" und nicht „null Euro". Der Unterschied ist hier die ganze
         * Auskunft: eine Rechnung ueber null Euro ist kein bezahlter Zyklus,
         * eine Rechnung ohne Betragsangabe dagegen ein ganz gewoehnlicher.
         *
         * Gebraucht wird das Feld von der einzigen Stelle, die einen Betrag
         * bisher erfinden musste: {@see Fulfilment::openCycle()} erbt ihn vom
         * Abo, weil ein vom Anbieter getriebener Zyklus keine aufrufende
         * Strecke hat, die ihn mitgeben koennte. Geerbt heisst geraten, und
         * geraten wird nur, solange der Anbieter selbst nichts sagt.
         *
         * Nicht dazu da, den Betrag einer bestehenden Zeile nachtraeglich zu
         * korrigieren: was an der Kasse feststand, steht fest.
         */
        public ?int $amountCent = null,
        /**
         * Der Name des Kaeufers, wie er an der Kasse des Anbieters eingegeben
         * wurde (Stripe: `customer_details.name`).
         *
         * Nur zum Auffuellen: ein vom Funnel gesetzter Name hat Vorrang, ein
         * leerer Name des Anbieters ueberschreibt nichts. Bei Funnel-Modus
         * `billing=minimal` ist er oft die einzige Namensquelle.
         */
        public ?string $name = null,
        /**
         * Die Erstattungen dieser Zahlung, die der Anbieter als unterwegs oder
         * erledigt fuehrt, je mit seiner eigenen Kennung und dem Betrag in
         * kleinsten Einheiten.
         *
         * Nur fuer einen Anbieter, der Erstattungen nicht als eigenes Ereignis
         * meldet (Mollie: eine Zustandsaenderung an der Zahlung). Stripe hat
         * eigene Ereignisse und geht nicht hier durch. Jede Kennung ist ein
         * Anspruch in {@see Refunds::record()}, eine zweite Zustellung bucht
         * deshalb nichts doppelt.
         *
         * Vom Anbieter gelesen, nie vom Aufrufer: wer sie behaupten duerfte,
         * duerfte fremden Zugang entziehen.
         *
         * @var list<array{id: string, amount: int, token?: string}>
         */
        public array $refunds = [],
        /** @var list<array{id:string,amount:int,token?:string}> */
        public array $failedRefunds = [],
        /**
         * Refunds under way that this site did not ask for (provider's dashboard).
         *
         * @var list<array{id:string,amount:int,pending?:bool,processing?:bool}>
         */
        public array $pendingRefunds = [],
    ) {}

    public function isPaid(): bool
    {
        return $this->status === Payment::STATUS_PAID;
    }
}
