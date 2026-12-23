<?php

namespace Goldnead\StatamicPayments\Models;

use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\StatamicPayments\Support\PaymentLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One payment, as the provider reports it.
 *
 * @property int $id
 * @property int $brand_id
 * @property string $provider
 * @property string $provider_id
 * @property string $product
 * @property int $amount_cent
 * @property string $currency
 * @property string $status
 * @property string|null $stock_status
 * @property string|null $checkout_key
 * @property string|null $email
 * @property string|null $name
 * @property Carbon|null $consent_at
 * @property string|null $consent_text
 * @property string|null $country
 * @property string|null $country_source
 * @property string|null $card_last4
 * @property string|null $card_label
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $utm_term
 * @property string|null $utm_content
 * @property string|null $referrer
 * @property string|null $landing_page
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $fulfilled_at
 * @property Carbon|null $failed_notified_at
 * @property int $refunded_cent
 * @property Carbon|null $refunded_at
 * @property Carbon|null $charged_back_at
 * @property Carbon|null $abandoned_notified_at
 * @property Carbon|null $recovered_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property string|null $customer_reference
 * @property string|null $mandate_id
 * @property int|null $parent_payment_id
 * @property int|null $subscription_id
 * @property string|null $discount_code
 * @property int|null $discount_cent
 */
class Payment extends Model
{
    /** Created here, not yet acknowledged by the provider. Not an order in flight. */
    public const STATUS_INITIATED = 'initiated';

    public const STATUS_OPEN = 'open';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELED = 'canceled';

    /**
     * Der Platzhalter in `provider_id`, solange der Anbieter die Zahlung noch
     * nicht kennt.
     *
     * Die Zeile entsteht vor dem Anbieter-Aufruf — sonst geht bei einem Abbruch
     * dazwischen die Zahlung verloren, für die der Käufer schon belastet wurde.
     * In dem Fenster steht hier keine Kennung des Anbieters, sondern diese.
     *
     * Als Konstante, weil Nachbarpakete die Frage „kennt der Anbieter diese
     * Zahlung schon?" stellen müssen. Buchstabieren sie das Präfix selbst,
     * hängt ihr Verhalten an einem Namensdetail dieses Pakets, das sich
     * jederzeit ändern darf. {@see self::hasProviderId()} ist die Frage.
     */
    public const PLACEHOLDER_PROVIDER_PREFIX = 'pending-';

    protected $guarded = [];

    /**
     * Die Spalten, die den Beleg nach § 356 Abs. 6 BGB tragen.
     *
     * Einmal geschrieben, nie geändert. Siehe {@see self::booted()}.
     *
     * @var list<string>
     */
    public const CONSENT_COLUMNS = ['consent_at', 'consent_text'];

    /**
     * Every status this package writes.
     *
     * One list, so the filter, the screen and the model cannot drift apart.
     *
     * @return list<string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_PAID,
            self::STATUS_OPEN,
            self::STATUS_INITIATED,
            self::STATUS_FAILED,
            self::STATUS_EXPIRED,
            self::STATUS_CANCELED,
        ];
    }

    /**
     * The lines go with the payment.
     *
     * The migration already declares `cascadeOnDelete`, but that is only
     * enforced when the connection has foreign keys switched on — and on
     * SQLite, which is what a small client site is most likely to run, it
     * quietly is not. Orphaned lines would then count towards every revenue
     * report ever run. Belt and braces, deliberately.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $payment) {
            $payment->items()->delete();
        });

        // Whose sale this is. Zero on every single-brand install, which is all
        // but a few of them. Only set where the caller did not say: a cycle of
        // a subscription and a follow-up charge inherit the brand of the row
        // they belong to rather than the brand that happens to be current in a
        // webhook, which is usually none. See {@see Brands::stampId()}.
        static::creating(function (self $payment) {
            if ($payment->getAttribute('brand_id') === null) {
                $payment->setAttribute('brand_id', Brands::stampId());
            }
        });

        // Die Zustimmung nach § 356 Abs. 6 BGB ist ein Beleg, und ein Beleg,
        // den ein späterer Schreibvorgang umformulieren kann, ist keiner. Ein
        // einmal gesetzter Wert bleibt: weder ein anderer Zeitpunkt noch ein
        // anderer Wortlaut noch ein Löschen gehen durch. Von null auf einen
        // Wert darf es genau einmal gehen — für den Fall, dass ein Host die
        // Zustimmung nachträglich aus einem eigenen Formular übernimmt.
        //
        // Eine Ausnahme, kein stilles Verwerfen: der Aufrufer, der das
        // versucht, hat einen Fehler in seiner Strecke, und der soll ihm
        // auffallen und nicht dem Anwalt.
        //
        // Rechtliche Entscheidung 01.09.2026, von Adrian zu prüfen. Dies ist
        // keine Rechtsberatung.
        static::updating(function (self $payment) {
            foreach (self::CONSENT_COLUMNS as $column) {
                if (! $payment->isDirty($column)) {
                    continue;
                }

                $before = $payment->getOriginal($column);

                if ($before === null) {
                    continue;
                }

                throw new LogicException(sprintf(
                    'statamic-payments: `%s` an Zahlung %s ist bereits gesetzt und kann nicht geändert werden — die Zustimmung nach § 356 Abs. 6 BGB ist ein Beleg.',
                    $column,
                    (string) $payment->getKey(),
                ));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount_cent' => 'integer',
            'meta' => 'array',
            'consent_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'failed_notified_at' => 'datetime',
            'abandoned_notified_at' => 'datetime',
            'recovered_at' => 'datetime',
            'refunded_at' => 'datetime',
            'charged_back_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_payment_id');
    }

    /** @return HasMany<PaymentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PaymentItem::class);
    }

    /**
     * Nachfassangebote, die aus dieser Zahlung heraus angenommen wurden.
     *
     * @return HasMany<Payment, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_payment_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'subscription_id');
    }

    /** @return HasMany<Withdrawal, $this> */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class, 'payment_id');
    }

    /**
     * Was zu dieser Zahlung hinausging: Mails, Zustellungen, Notizen.
     * Neueste zuerst. Siehe {@see PaymentLog}.
     *
     * @return HasMany<PaymentCommunication, $this>
     */
    public function communications(): HasMany
    {
        return $this->hasMany(PaymentCommunication::class)->orderByDesc('happened_at')->orderByDesc('id');
    }

    /**
     * What the lines add up to, in minor units.
     *
     * Not stored a second time. `amount_cent` on the payment is the total the
     * provider was asked to charge; this recomputes it from the lines, which is
     * what makes the two checkable against each other instead of merely equal
     * by assumption.
     */
    public function itemsTotalCent(): int
    {
        return $this->items->sum(fn (PaymentItem $item) => $item->discountedTotalCent());
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isFulfilled(): bool
    {
        return $this->fulfilled_at !== null;
    }

    /**
     * Ob der Anbieter diese Zahlung kennt.
     *
     * Falsch heißt: die Zeile steht, der Anbieter wurde noch nicht gerufen
     * oder hat nicht geantwortet. Wer sie mit einer Anbieter-Kennung
     * nachschlägt, findet nichts — das ist kein Fehler, sondern zu früh.
     */
    public function hasProviderId(): bool
    {
        $id = trim((string) $this->provider_id);

        return $id !== '' && ! self::isPlaceholderProviderId($id);
    }

    /** Ob eine Kennung der Platzhalter ist und keine des Anbieters. */
    public static function isPlaceholderProviderId(?string $providerId): bool
    {
        return is_string($providerId) && str_starts_with($providerId, self::PLACEHOLDER_PROVIDER_PREFIX);
    }

    /** The amount as a decimal string, for display and for the provider's API. */
    public function amount(): string
    {
        // Not a hard-coded 100. `amount_cent` is minor units, and how many of
        // those make one depends on the currency: the yen has none, the dinar
        // three. See {@see Money}.
        return Money::format($this->amount_cent, $this->currency);
    }
}
