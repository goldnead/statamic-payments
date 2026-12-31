<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recording that money went back.
 *
 * Dashboard refunds arrive without lines. An originating CP request keeps
 * the allocation until the provider confirms the movement.
 *
 * An amount and a time, never a status. An order half repaid is still a paid
 * order — the money moved and the thing was delivered — and a status forced to
 * choose between "paid" and "refunded" would be wrong about the other half.
 */
class Refunds
{
    /** @param array{id:string,amount:int,token?:string} $refund */
    public function releaseFailed(Payment $payment, array $refund): void
    {
        DB::transaction(function () use ($payment, $refund) {
            $fresh = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            DB::table('payment_refund_requests')->where('payment_id', $payment->id)
                ->where('amount_cent', $refund['amount'])
                ->where(function ($query) use ($refund) {
                    $query->where('reference', $refund['id']);
                    if (isset($refund['token']) && Str::isUuid($refund['token'])) {
                        $query->orWhere(fn ($q) => $q->whereNull('reference')->where('token', $refund['token']));
                    }
                })->delete();

            $booking = DB::table('payment_refunds')->where('payment_id', $fresh->id)
                ->where('reference', $refund['id'])->where('amount_cent', $refund['amount'])
                ->whereNull('reversed_at')->lockForUpdate()->first();
            if (! $booking) {
                // `rollBack()` may have deleted it after its event threw. What
                // it had been covering is then still missing from the books.
                $this->bookHidden($payment);

                return;
            }

            // Keep the unique claim so an older success cannot rebook the failure.
            DB::table('payment_refunds')->where('id', $booking->id)
                ->update(['reversed_at' => now(), 'event_pending' => false]);
            $active = DB::table('payment_refunds')->where('payment_id', $fresh->id)->whereNull('reversed_at');
            $other = (int) $active->sum(DB::raw('COALESCE(booked_cent, amount_cent)'));
            $amount = min($booking->booked_cent ?? $booking->amount_cent, max(0, $fresh->refunded_cent - $other));
            $meta = $this->withReferences($fresh);
            $meta['refunds'] = array_values(array_diff($meta['refunds'], [$refund['id']]));
            $wasFull = $fresh->refunded_cent >= $fresh->amount_cent;
            $remaining = $fresh->refunded_cent - $amount;
            $fresh->forceFill([
                'meta' => $meta,
                'refunded_cent' => $remaining,
                'refunded_at' => $remaining ? ($active->max('created_at') ?? $fresh->refunded_at) : null,
            ])->saveQuietly();

            if ($amount > 0) {
                RefundReversed::dispatch($fresh, $refund['id'], $amount,
                    $booking->lines ? json_decode($booking->lines, true, flags: JSON_THROW_ON_ERROR) : null, $booking->id);
            }

            $this->bookHidden($payment);

            // Restoring access is a human decision, as after a won dispute. Said
            // once, because only this delivery finds the booking.
            if ($amount > 0 && $wasFull && $fresh->isFulfilled() && $fresh->refresh()->refunded_cent < $fresh->amount_cent) {
                Log::warning('statamic-payments: a full refund failed after delivery. The money stayed here, but access withdrawn for it is still withdrawn.', [
                    'payment_id' => $payment->id,
                    'refund' => $refund['id'],
                ]);
            }
        });
    }

    /**
     * Book what the failed refund had been covering.
     *
     * A second refund announced while the first still filled the payment was
     * claimed with less than its amount, down to zero. Its claim turns every
     * later announcement away, so the missing part is booked here or never.
     *
     * Inside the caller's transaction, events included: a listener that throws
     * undoes the reversal too, and the redelivery does both again. Rows without
     * `booked_cent` predate the column and are left alone.
     */
    private function bookHidden(Payment $payment): void
    {
        $hidden = DB::table('payment_refunds')->where('payment_id', $payment->id)->whereNull('reversed_at')
            ->whereColumn('booked_cent', '<', 'amount_cent')->orderBy('id')->lockForUpdate()->get();

        foreach ($hidden as $row) {
            $booked = $this->book($payment, $row->amount_cent - $row->booked_cent);
            if ($booked <= 0) {
                return;
            }

            DB::table('payment_refunds')->where('id', $row->id)->update(['booked_cent' => $row->booked_cent + $booked]);

            // A pending event is still to be sent and will carry the new total.
            if (! $row->event_pending) {
                $fresh = Payment::query()->findOrFail($payment->id);
                PaymentRefunded::dispatch($fresh, $booked, $fresh->refunded_cent >= $fresh->amount_cent, null, $row->id);
            }
        }
    }

    /**
     * A refund the provider is still working on and nobody here asked for. Kept
     * as an outstanding request, so it is visible and blocks a second one;
     * settling or failing clears it like any other.
     *
     * @param  array{id:string,amount:int}  $refund
     */
    public function noteUnderWay(Payment $payment, array $refund): void
    {
        DB::transaction(function () use ($payment, $refund) {
            Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if (DB::table('payment_refunds')->where('payment_id', $payment->id)->where('reference', $refund['id'])->exists()) {
                return;
            }

            DB::table('payment_refund_requests')->insertOrIgnore([
                'payment_id' => $payment->id,
                'token' => (string) Str::uuid(),
                'reference' => $refund['id'],
                'amount_cent' => $refund['amount'],
                'lines' => '[]',
                'created_at' => now(),
            ]);
        });
    }

    /** @param array{id:string,amount:int,token?:string} $refund */
    public function fromProvider(Payment $payment, array $refund): bool
    {
        // The webhook may beat the POST response or be the only response after a timeout.
        if (isset($refund['token']) && Str::isUuid($refund['token'])) {
            DB::table('payment_refund_requests')->where('payment_id', $payment->id)
                ->where('token', $refund['token'])->whereNull('reference')
                ->where('amount_cent', $refund['amount'])->update(['reference' => $refund['id']]);
        }

        return $this->record($payment, $refund['amount'], $refund['id']);
    }

    /**
     * Note a refund against a payment.
     *
     * Idempotent per external reference: a provider re-announcing the same
     * refund must not book it twice, and "the customer was refunded three
     * times" is the kind of number that ends up in an annual return.
     *
     * @param  list<array{payment_item_id:int,quantity:int,amount_cent:int}>|null  $lines
     * @param  string|null  $reference  the provider's own id for this refund
     */
    public function record(Payment $payment, int $amountCent, ?string $reference = null, ?array $lines = null): bool
    {
        if ($amountCent <= 0) {
            return false;
        }

        // Der Anspruch wird eingetragen, nicht erfragt.
        //
        // Vorher stand die Duplikatpruefung auf `meta['refunds']` und lief als
        // Lesen-dann-Schreiben auf dem Objekt, das der Aufrufer in der Hand
        // hielt. Solange nur Mollie erstattete, kam nie mehr als eine Meldung
        // gleichzeitig an. Stripe schickt zwei Teilerstattungen als zwei
        // Ereignisse, die parallel in zwei Prozessen landen koennen — und dann
        // gewinnt der zweite Schreibvorgang ueber den ersten hinweg: dessen
        // Betrag ist aus `refunded_cent` verschwunden, seine Referenz aus
        // `meta`, und weil ein Stripe-Ereignis die GANZE Erstattungsliste der
        // Belastung mitbringt, bucht die naechste Meldung ihn ein zweites Mal.
        //
        // Eine Zeilensperre reicht dafuer nicht: `lockForUpdate()` erzeugt auf
        // SQLite gar keine Sperrklausel. Ein Unique-Index ist kein Hinweis,
        // sondern eine Bedingung, und die setzt jede Datenbank gleich durch.
        //
        // Anspruch und Buchung in EINER Transaktion: stirbt die Buchung, faellt
        // der Anspruch mit, und die erneute Zustellung bucht. Getrennt stand
        // nach einem Absturz dazwischen der Anspruch fest, die Buchung fehlte,
        // und jede weitere Meldung derselben Erstattung prallte am Anspruch ab.
        $reserved = false;
        $betrag = DB::transaction(function () use ($payment, $amountCent, $reference, $lines, &$reserved): ?int {
            $fresh = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($reference !== null) {
                $request = DB::table('payment_refund_requests')->where('payment_id', $payment->id)
                    ->where('reference', $reference)->lockForUpdate()->first();
                if ($request) {
                    $reserved = true;
                    // A refund noted from the dashboard names no lines.
                    $lines = json_decode($request->lines, true, flags: JSON_THROW_ON_ERROR) ?: $lines;
                    DB::table('payment_refund_requests')->where('token', $request->token)->delete();
                }
                if (! $this->claim($payment, $amountCent, $reference)) {
                    return null;
                }
            }

            if ($lines !== null) {
                $allocation = app(RefundLines::class);
                if (! $reference || (! $reserved && $allocation->quote($fresh, $lines) != $lines)
                    || array_sum(array_column($lines, 'amount_cent')) !== $amountCent) {
                    $allocation->invalid();
                }
            }

            $booked = $this->book($payment, $amountCent);
            if ($lines !== null && $booked !== $amountCent) {
                app(RefundLines::class)->invalid();
            }
            if ($reference !== null) {
                DB::table('payment_refunds')->where('payment_id', $payment->id)
                    ->where('reference', mb_substr($reference, 0, 191))
                    ->update([
                        'lines' => $lines === null ? null : json_encode($lines, JSON_THROW_ON_ERROR),
                        'booked_cent' => $booked,
                        'event_pending' => ! $reserved && $booked > 0,
                    ]);
            }

            if ($reserved || $reference === null) {
                $updated = $fresh->refresh();
                if ($booked > 0) {
                    PaymentRefunded::dispatch($updated, $booked, $updated->refunded_cent >= $updated->amount_cent, $lines,
                        $reference === null ? null : DB::table('payment_refunds')->where('payment_id', $payment->id)
                            ->where('reference', mb_substr($reference, 0, 191))->value('id'));
                }
            }

            return $booked;
        });

        if (! $reserved && $reference !== null) {
            $this->deliverPending($payment, $reference);
        }

        return $betrag > 0;
    }

    private function deliverPending(Payment $payment, string $reference): void
    {
        $amount = 0;
        try {
            DB::transaction(function () use ($payment, $reference, &$amount) {
                $fresh = Payment::query()->lockForUpdate()->findOrFail($payment->id);
                $query = DB::table('payment_refunds')->where('payment_id', $fresh->id)
                    ->where('reference', mb_substr($reference, 0, 191))->where('event_pending', true);
                $row = $query->lockForUpdate()->first();
                if (! $row || ! $query->update(['event_pending' => false])) {
                    return;
                }
                $amount = (int) ($row->booked_cent ?? $row->amount_cent);
                PaymentRefunded::dispatch($fresh, $amount, $fresh->refunded_cent >= $fresh->amount_cent,
                    $row->lines ? json_decode($row->lines, true, flags: JSON_THROW_ON_ERROR) : null, $row->id);
            });
        } catch (Throwable $e) {
            if ($amount > 0) {
                $this->rollBack($payment, $amount, $reference, $e);
            }
            throw $e;
        }
    }

    /**
     * Eine Buchung zuruecknehmen, deren Ereignis gestorben ist.
     *
     * Nur den eigenen Betrag und den eigenen Anspruch: eine fruehere Erstattung
     * derselben Zahlung bleibt stehen. `refunded_at` wird nur geleert, wenn
     * danach nichts mehr erstattet ist; sonst bleibt der Zeitstempel, die
     * erneute Zustellung setzt ihn ohnehin neu.
     */
    protected function rollBack(Payment $payment, int $betrag, ?string $reference, Throwable $e): void
    {
        try {
            DB::transaction(function () use ($payment, $betrag, $reference): void {
                Payment::query()->lockForUpdate()->findOrFail($payment->id);
                $row = DB::table('payment_refunds')->where('payment_id', $payment->id)
                    ->where('reference', mb_substr((string) $reference, 0, 191))->where('event_pending', true)
                    ->lockForUpdate()->first();
                if (! $row) {
                    return;
                }
                // What is booked now, not what was booked when the event went
                // out: `bookHidden()` may have added to it since.
                $betrag = (int) ($row->booked_cent ?? $betrag);
                Payment::query()
                    ->whereKey($payment->getKey())
                    ->where('refunded_cent', '>=', $betrag)
                    ->update([
                        'refunded_cent' => DB::raw('refunded_cent - '.$betrag),
                        'updated_at' => Carbon::now(),
                    ]);

                Payment::query()
                    ->whereKey($payment->getKey())
                    ->where('refunded_cent', 0)
                    ->update(['refunded_at' => null]);

                if ($reference !== null) {
                    DB::table('payment_refunds')
                        ->where('payment_id', $payment->getKey())
                        ->where('reference', mb_substr($reference, 0, 191))
                        ->delete();

                    $zeile = Payment::query()->whereKey($payment->getKey())->first();

                    if ($zeile) {
                        $meta = $this->withReferences($zeile);
                        $meta['refunds'] = array_values(array_filter(
                            $meta['refunds'],
                            static fn ($ref): bool => $ref !== $reference,
                        ));
                        $zeile->forceFill(['meta' => $meta])->saveQuietly();
                    }
                }
            });

            Log::error('statamic-payments: a refund was recorded but its event threw; the booking was rolled back so a later delivery books it again.', [
                'payment_id' => $payment->getKey(),
                'reference' => $reference,
                'exception' => $e->getMessage(),
            ]);
        } catch (Throwable $rueckname) {
            // Oft dieselbe verlorene Verbindung, an der der Listener starb.
            // Ohne diesen Fang ginge der urspruengliche Fehler verloren.
            Log::critical('statamic-payments: a refund event threw and rolling the booking back failed too; the access may still be open. Check this payment by hand.', [
                'payment_id' => $payment->getKey(),
                'reference' => $reference,
                'original' => $e->getMessage(),
                'rollback' => $rueckname->getMessage(),
            ]);
        }
    }

    /**
     * Take this refund, or find it is already taken.
     *
     * The insert is the claim. Bestandszeilen aus der Zeit vor dieser Tabelle
     * fuehren ihre Referenzen noch in `meta['refunds']`; die werden weiter
     * beachtet, damit eine alte Erstattung nach dem Update nicht als neu
     * durchgeht.
     */
    protected function claim(Payment $payment, int $amountCent, string $reference): bool
    {
        if ($this->alreadyRecorded($payment->fresh() ?? $payment, $reference)) {
            return false;
        }

        try {
            // Eigener Savepoint: der Aufrufer haelt eine Transaktion offen, und
            // auf Postgres macht eine verletzte Unique-Bedingung sonst die ganze
            // Transaktion unbrauchbar. So wird nur dieser Versuch zurueckgerollt.
            DB::transaction(function () use ($payment, $amountCent, $reference): void {
                DB::table('payment_refunds')->insert([
                    'payment_id' => $payment->getKey(),
                    'reference' => mb_substr($reference, 0, 191),
                    'amount_cent' => $amountCent,
                    'created_at' => Carbon::now(),
                ]);
            });

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Den Betrag gutschreiben, ohne ihn vorher zu lesen.
     *
     * Ein bedingtes UPDATE statt Lesen-Rechnen-Schreiben: die Bedingung haelt
     * die Regel „nie mehr zurueck als vorne rein" auch dann ein, wenn zwei
     * Erstattungen gleichzeitig gutgeschrieben werden. Passt der volle Betrag
     * nicht mehr, wird der Rest gebucht — und wo gar nichts mehr offen ist,
     * bleibt es bei null.
     */
    protected function book(Payment $payment, int $amountCent): int
    {
        return (int) DB::transaction(function () use ($payment, $amountCent): int {
            $betrag = min($amountCent, max(0, $this->outstanding($payment)));

            if ($betrag <= 0) {
                return 0;
            }

            $gebucht = Payment::query()
                ->whereKey($payment->getKey())
                ->whereRaw('refunded_cent + ? <= amount_cent', [$betrag])
                ->update([
                    'refunded_cent' => DB::raw('refunded_cent + '.$betrag),
                    'refunded_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);

            if ($gebucht === 0) {
                // Zwischen Lesen und Schreiben hat jemand anders gebucht, und
                // der volle Betrag passt nicht mehr. Die Bedingung hat das
                // abgefangen, statt die Bestellung mit einem negativen Erloes
                // zurueckzulassen — aber der Rest, der noch passt, gehoert
                // gebucht. Ihn hier fallen zu lassen hiesse: der Anspruch steht
                // in `payment_refunds`, verhindert damit jede erneute Meldung,
                // und das Geld taucht nirgends auf.
                return $this->bookRemainder($payment, $amountCent);
            }

            // Nur noch eine Anzeige: die Wahrheit ueber Doppelmeldungen steht
            // jetzt in `payment_refunds`. Deshalb darf ein verlorener Eintrag
            // hier auch nichts mehr doppelt buchen.
            $zeile = Payment::query()->whereKey($payment->getKey())->first();

            if ($zeile) {
                $zeile->forceFill(['meta' => $this->withReferences($zeile)])->saveQuietly();
            }

            return $betrag;
        });
    }

    /**
     * Was noch hineinpasst, nachdem jemand anders dazwischenkam.
     *
     * Ein einziger zweiter Versuch, mit dem Rest, den die Zeile jetzt hergibt.
     * Keine Schleife: wer hier ein drittes Mal verliert, verliert gegen einen
     * Andrang, den ein Wiederholen nicht besser macht, und dann ist gar nichts
     * zu buchen die richtige Antwort.
     */
    protected function bookRemainder(Payment $payment, int $amountCent): int
    {
        $rest = min($amountCent, max(0, $this->outstanding($payment)));

        if ($rest <= 0) {
            return 0;
        }

        $gebucht = Payment::query()
            ->whereKey($payment->getKey())
            ->whereRaw('refunded_cent + ? <= amount_cent', [$rest])
            ->update([
                'refunded_cent' => DB::raw('refunded_cent + '.$rest),
                'refunded_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

        return $gebucht === 0 ? 0 : $rest;
    }

    /** Wieviel von dieser Zahlung noch nicht zurueckgegeben ist. */
    protected function outstanding(Payment $payment): int
    {
        $zeile = Payment::query()
            ->whereKey($payment->getKey())
            ->first(['amount_cent', 'refunded_cent']);

        return $zeile === null ? 0 : (int) $zeile->amount_cent - (int) $zeile->refunded_cent;
    }

    /** Was this exact refund already noted, by an older version of this class? */
    protected function alreadyRecorded(Payment $payment, string $reference): bool
    {
        $meta = $payment->meta ?? [];

        return in_array($reference, (array) ($meta['refunds'] ?? []), true);
    }

    /**
     * Die Referenzen, wie sie in der Anspruchstabelle stehen, plus was eine
     * aeltere Fassung schon in `meta` hinterlassen hat.
     *
     * Abgeleitet und nicht angehaengt: ein Anhaengen an ein JSON-Feld ist
     * Lesen-dann-Schreiben und verliert bei zwei gleichzeitigen Erstattungen
     * einen Eintrag. Aus der Tabelle gelesen kommt immer die vollstaendige
     * Liste heraus, egal wer zuerst fertig war.
     *
     * @return array<string, mixed>
     */
    protected function withReferences(Payment $payment): array
    {
        $meta = $payment->meta ?? [];

        $referenzen = DB::table('payment_refunds')
            ->where('payment_id', $payment->getKey())
            ->whereNull('reversed_at')->orderBy('id')
            ->pluck('reference')
            ->all();

        $meta['refunds'] = array_values(array_unique(array_merge(
            array_values(array_filter((array) ($meta['refunds'] ?? []), 'is_string')),
            $referenzen,
        )));

        return $meta;
    }
}
