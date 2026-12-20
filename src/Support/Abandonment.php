<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Events\CheckoutAbandoned;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Checkouts that were started and never finished.
 *
 * The whole feature is one question asked on a schedule: is this payment still
 * unpaid, and has it been unpaid for long enough that the person is not simply
 * still typing? Everything difficult about it is in the words "long enough" and
 * "once".
 */
class Abandonment
{
    /**
     * The states a checkout can be abandoned *from*.
     *
     * `initiated` is a row this addon wrote before the provider was asked;
     * `open` is one the provider knows about and nobody paid. Both are somebody
     * halfway through. `failed`, `expired` and `canceled` are **not** abandoned
     * — those already have their own event, and announcing both would mean two
     * mails about one thing.
     */
    public const OFFEN = [Payment::STATUS_INITIATED, Payment::STATUS_OPEN];

    /**
     * Announce every checkout that has been sitting unpaid past the cut-off.
     *
     * @return int how many were announced
     */
    public function sweep(?Carbon $jetzt = null): int
    {
        $jetzt ??= Carbon::now();
        Stock::sweep($jetzt);

        if (! $this->enabled()) {
            return 0;
        }

        $grenze = $jetzt->copy()->subMinutes($this->afterMinutes());

        $gezaehlt = 0;

        // In Stücken, weil diese Tabelle nur wächst und ein erster Lauf auf
        // einer bestehenden Installation jede alte offene Zahlung trifft.
        Payment::query()
            ->whereIn('status', self::OFFEN)
            ->whereNull('abandoned_notified_at')
            ->whereNull('fulfilled_at')
            ->where('created_at', '<=', $grenze)
            ->tap(fn ($abfrage) => $this->ohneAboRaten($abfrage))
            ->orderBy('id')
            ->chunkById(200, function ($stapel) use (&$gezaehlt) {
                foreach ($stapel as $zahlung) {
                    $gezaehlt += $this->announce($zahlung) ? 1 : 0;
                }
            });

        return $gezaehlt;
    }

    /**
     * Die Rate eines laufenden Abos ist kein liegengebliebener Einkauf.
     *
     * Dieselbe Absicht wie in `payments:prune-unpaid`, ein Merkmal mehr: ein
     * gescheiterter Stripe-Zyklus wird als `open` angelegt
     * und bleibt `open`, passt also genau in diese Abfrage. Es gibt aber keinen
     * Warenkorb, den jemand noch abschliessen koennte — es gibt ein Abo, dessen
     * Karte nicht mehr geht, und dafuer schreibt die Mahnstrecke. Ein „Sie haben
     * etwas vergessen" daneben verbrennt den Kanal genau in dem Augenblick, in
     * dem der Kunde einen ernsten Brief bekommen soll.
     *
     * Zwei Merkmale, weil eines nicht reicht: `meta.cycle_of` steht ab dem
     * Anlegen der Zyklus-Zeile da und gilt auch, wenn die Mahnstrecke
     * abgeschaltet ist; der Verweis aus `dunning_payment_id` faengt jede Zeile,
     * an der eine Strecke haengt, egal wie sie entstanden ist.
     *
     * @param  Builder<Payment>  $abfrage
     */
    protected function ohneAboRaten($abfrage): void
    {
        $this->nurMitErfassung($abfrage);

        $abfrage
            // Die Differenz eines Abo-Wechsels ist keine Kasse, die jemand
            // verlassen hat, sondern eine Abbuchung ohne Käufer davor.
            ->whereNull('meta->subscription_change')
            ->whereNull('meta->cycle_of')
            ->whereNotIn('id', Subscription::query()
                ->whereNotNull('dunning_payment_id')
                ->select('dunning_payment_id'));
    }

    /**
     * Claim one payment and announce it.
     *
     * The claim is a conditional update, not a read-then-write: two overlapping
     * sweeps both read `open` and would both dispatch. A reminder arriving
     * twice is the kind of bug a customer reports and nobody can reproduce.
     */
    public function announce(Payment $zahlung): bool
    {
        $beansprucht = Payment::query()
            ->whereKey($zahlung->getKey())
            ->whereNull('abandoned_notified_at')
            ->whereNull('fulfilled_at')
            ->whereIn('status', self::OFFEN)
            // Auch hier, nicht nur im Sweep: `announce()` ist oeffentlich, und
            // eine Wache, die nur auf dem einen Weg steht, ist keine.
            ->tap(fn ($abfrage) => $this->ohneAboRaten($abfrage))
            ->update(['abandoned_notified_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        if ($beansprucht === 0) {
            return false;
        }

        CheckoutAbandoned::dispatch($zahlung->fresh() ?? $zahlung);

        return true;
    }

    /**
     * A payment that arrives after the reminder went out.
     *
     * The sequence still running somewhere has to be able to stop, and the only
     * honest signal for "stop, they bought it" is the fulfilment itself. So the
     * stamp is cleared: the row stops looking abandoned, and anything asking
     * `abandoned()` gets the truth rather than history.
     *
     * Deliberately not an event of its own. `PaymentPaid` already says what
     * happened, and a sequence that cannot listen for a purchase is not one
     * this addon can fix.
     */
    public function settled(Payment $zahlung): void
    {
        $jetzt = Carbon::now();

        // Die eigene Zeile: erinnert und doch bezahlt. `recovered_at` bleibt
        // stehen, wenn der Stempel geht — das ist der zurückgeholte Umsatz.
        if ($zahlung->abandoned_notified_at !== null) {
            Payment::query()
                ->whereKey($zahlung->getKey())
                ->update(['abandoned_notified_at' => null, 'recovered_at' => $jetzt, 'updated_at' => $jetzt]);
        }

        // Ein neu gestarteter Checkout (`Checkout::resume()`) bezahlt eine
        // andere Zeile als die erinnerte. Zurückgeholt ist trotzdem die
        // erinnerte; sie bekommt den Stempel, bleibt aber, was sie ist — ein
        // offener Checkout, den die Bereinigung später wegräumt.
        $original = data_get($zahlung->meta, 'resumed_from');

        if (is_int($original) || (is_string($original) && ctype_digit($original))) {
            Payment::query()
                ->whereKey((int) $original)
                ->whereNotNull('abandoned_notified_at')
                ->whereNull('recovered_at')
                ->update(['recovered_at' => $jetzt, 'updated_at' => $jetzt]);
        }
    }

    /**
     * Ob die Adresse eines unfertigen Kaufs überhaupt verwendet werden darf (P8).
     *
     * Getrennt davon, ob Abbrüche gemeldet werden: `abandoned.capture` sagt, ob
     * eine vor dem Kauf eingegebene Adresse für Abbruch-Mails und Abbruch-
     * Ereignisse in Frage kommt.
     *
     * - `consent` (Vorgabe): nur, wo der Käufer dem zugestimmt hat. Die Kasse
     *   gibt das als `meta.reminder_consent = true` mit (ein eigener Haken,
     *   nicht die Kaufzustimmung).
     * - `always`: jede Adresse, wie bis 1.24.
     * - `never`: keine.
     *
     * Die Vorgabe ist die zurückhaltende, weil eine Adresse, die für einen Kauf
     * eingegeben wurde, nicht für Werbung eingegeben wurde. Keine Rechtsberatung.
     *
     * @param  Builder<Payment>  $abfrage
     */
    protected function nurMitErfassung($abfrage): void
    {
        match ($this->capture()) {
            'always' => null,
            'never' => $abfrage->whereRaw('1 = 0'),
            default => $abfrage->where('meta->reminder_consent', true),
        };
    }

    /** @return 'consent'|'always'|'never' */
    public function capture(): string
    {
        $wert = (string) config('statamic-payments.abandoned.capture', 'consent');

        return in_array($wert, ['consent', 'always', 'never'], true) ? $wert : 'consent';
    }

    public function enabled(): bool
    {
        return (bool) config('statamic-payments.abandoned.enabled', false);
    }

    /**
     * How long to wait. Minutes rather than hours because the difference
     * between "still typing" and "gone" is not the same on a €9 download as on
     * a €2.400 course, and a site should be able to say so.
     */
    public function afterMinutes(): int
    {
        return max(1, (int) config('statamic-payments.abandoned.after_minutes', 60));
    }
}
