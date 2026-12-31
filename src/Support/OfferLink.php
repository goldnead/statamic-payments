<?php

namespace Goldnead\StatamicPayments\Support;

use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * The address a follow-up offer is accepted at, and who may use it.
 *
 * Two conditions, both required. The **link** is signed over the payment and
 * the product and expires, so neither can be chosen by the caller. The
 * **session** is the one the first checkout was started in, so a link that is
 * forwarded or copied from a log is worth nothing in another browser.
 *
 * That an offer is charged once per order is not decided here but in
 * {@see FollowUp::accept()}, which refuses one that is already taken.
 */
class OfferLink
{
    public const SESSION_KEY = 'statamic-payments.checkouts';

    /** How long the order button on an open page keeps working. */
    public const MINUTES = 60;

    /** How many checkouts one session remembers. */
    protected const REMEMBERED = 20;

    /** Note that this session started this checkout. Without a session: nothing. */
    public static function remember(Payment $payment): void
    {
        $request = request();

        if (! $request->hasSession()) {
            return;
        }

        $known = (array) $request->session()->get(self::SESSION_KEY, []);
        $known[] = (int) $payment->getKey();

        $request->session()->put(self::SESSION_KEY, array_slice(array_values(array_unique($known)), -self::REMEMBERED));
    }

    /** Whether this session started the checkout of this payment, or of the order it grew out of. */
    public static function ownedBy(Request $request, Payment $payment): bool
    {
        return $request->hasSession()
            && array_intersect(app(FollowUp::class)->chain($payment), (array) $request->session()->get(self::SESSION_KEY, [])) !== [];
    }

    public static function to(Payment $payment, string $product): string
    {
        return URL::temporarySignedRoute(
            'statamic-payments.offer.accept',
            Carbon::now()->addMinutes(self::MINUTES),
            ['payPayment' => $payment->getKey(), 'payProduct' => $product],
        );
    }

    /**
     * The payment and product this request may accept, or null.
     *
     * Read from the query string alone: that is what was signed. A form field
     * of the same name is ignored.
     *
     * @return array{0: Payment, 1: string}|null
     */
    public static function resolve(Request $request): ?array
    {
        $id = $request->query('payPayment');
        $product = $request->query('payProduct');

        if (! $request->hasValidSignature() || ! is_string($id) || ! ctype_digit($id) || ! is_string($product) || $product === '') {
            return null;
        }

        $payment = Payment::find((int) $id);

        return $payment !== null && self::ownedBy($request, $payment) ? [$payment, $product] : null;
    }
}
