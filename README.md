<!-- statamic:hide -->
# Statamic Payments
> Take payments in Statamic with Mollie or Stripe — and never believe the caller.
<!-- /statamic:hide -->

## Requirements

Statamic 6 · PHP 8.2+ · a database · a Mollie **or** Stripe account.

Mollie is the default because this was built for a German and European audience: SEPA direct debit,
Sofort, iDEAL and Bancontact are what people here actually reach for, and there is no monthly floor
— which matters on a client site that takes four payments a month. Stripe ships alongside it for
everyone whose answer to "which provider" was decided before they got here.

## Installation

```bash
composer require goldnead/statamic-payments
php artisan migrate
php please vendor:publish --tag=statamic-payments-config
```

Set `MOLLIE_KEY` in your environment, then list what you sell.

## Providers

Every payment and every agreement carries a `provider` handle, and the handle decides which adapter
is asked about it. Two ship:

| Handle | Needs | Notes |
|---|---|---|
| `mollie` | `MOLLIE_KEY` | The default binding. Payments, subscriptions, follow-up charges, changing the card on file. |
| `stripe` | `STRIPE_KEY`, `STRIPE_WEBHOOK_SECRET` | Payments, subscriptions, follow-up charges. Its own webhook endpoint. |
| `free` | nothing | Written by this package on an order the catalogue priced at zero. No provider is involved. |

### Stripe

```dotenv
STRIPE_KEY=sk_test_…
STRIPE_WEBHOOK_SECRET=whsec_…
```

`STRIPE_KEY` is the secret API key from the Stripe dashboard — a test key starts with `sk_test_`
and moves no money, which is what you want until the whole path has run once end to end.

`STRIPE_WEBHOOK_SECRET` is the **signing secret** of the endpoint, not the API key. Add the endpoint
in the Stripe dashboard first:

```
https://your-site.example/!/statamic-payments/webhook/stripe
```

and subscribe it to:

```
checkout.session.completed
checkout.session.async_payment_succeeded
checkout.session.async_payment_failed
checkout.session.expired
invoice.paid
invoice.payment_failed
charge.refunded
refund.updated
refund.failed
charge.dispute.created
```

Add `payment_intent.succeeded` and `payment_intent.payment_failed` **only if the site uses follow-up
offers** — those charge off-session and their rows carry a PaymentIntent id. On an ordinary
purchase Stripe sends the PaymentIntent event as a twin of the Checkout Session event, about a row
that is stamped with the session id, and the endpoint ignores it.

Stripe then shows you the `whsec_…` value. **Without it the endpoint refuses everything** — a
webhook that cannot be verified must not be believed, and the other way round is an endpoint anybody
on the internet can post to.

**The endpoint answers `503` when Stripe itself cannot be reached** (a timeout, a 502, a rate
limit), and gives the delivery back so Stripe redelivers it. Everything else it can act on gets a
`200`, whatever the outcome.

**Delayed methods are settled, not left waiting.** SEPA and Sofort leave the page complete and the
payment unpaid for days. The status comes from the PaymentIntent, not from the event type: a
refused debit becomes `failed` and fires `PaymentFailed`, a debit still in flight stays `open`.

**The endpoint keeps a row per delivery** in `payment_webhook_events`, which is what makes the
replay guard atomic — including for the many event types this package answers `200` and ignores.
Stripe stops retrying after about three days, so anything older is dead weight. There is no prune
command: delete rows older than a month on whatever schedule the site already runs.

```php
DB::table('payment_webhook_events')->where('created_at', '<', now()->subMonth())->delete();
```

To make Stripe the site's provider, switch it on:

```dotenv
STATAMIC_PAYMENTS_PROVIDER=stripe
```

One provider takes new payments at a time. A site that binds `PaymentGateway` itself keeps its own
binding, and this setting is then ignored.

Existing Mollie rows keep working: they say `mollie`, and that is what is asked about them. Leave
`MOLLIE_KEY` set, so refunds and running subscriptions on them still go through.

### A third provider

Register a factory against a handle. The rest of the package resolves it off the row.

```php
app(\Goldnead\StatamicPayments\Support\Gateways::class)
    ->register('paypal', fn () => new PayPalGateway);
```

A handle nobody registered **throws**. That is deliberate: quietly handing it to the default gateway
is how a webhook from the second provider gets asked about by the first, is told "not mine", and
leaves a paid order undelivered with nothing in the log.

### Money that goes to somebody else

A site that sells for others, each on an account of their own (Mollie Connect), registers its own
adapter as above and writes the seller's name into the payment's `meta` as `sold_by`. Such a payment
is fulfilled and refunded like any other, but it is not this site's sale: the revenue figures leave
it out, and its buyer is not sent to LeadHub. Somebody who is a contact already still has it in their
timeline and totals there, because LeadHub also reads the payments itself (as of 2.19).

### What is not in here

No payment-method picker, no wallet buttons, no Klarna logic. Which methods a buyer sees is decided
by the provider account, on both providers. And no Stripe Tax: the rates live in
`statamic-invoices` and stay there, because two systems with an opinion about the same VAT rate is
two invoices that disagree.

## Usage

### Products

```php
// config/statamic-payments.php
'products' => [
    'noten-paket' => [
        'name' => 'Notenpaket „Frühling"',
        'amount_cent' => 1900,
    ],
],
```

`amount_cent` is an integer in minor units. Not a float: a float is how a cent goes missing every
thousand orders.

### Starting a payment

```php
use Goldnead\StatamicPayments\Support\Checkout;

$checkout = app(Checkout::class)->start('noten-paket', [
    'email' => $request->input('email'),
    'name' => $request->input('name'),
]);

abort_if($checkout === null, 404);          // no such product

$checkout->payment;                          // the row
return redirect()->away($checkout->checkoutUrl);
```

**The amount is looked up, never accepted.** Anything the buyer sends is a label on the order, not a
term of it — a checkout that took a posted price would sell a €19 thing for a cent.

### Reacting

```php
use Goldnead\StatamicPayments\Events\PaymentPaid;

Event::listen(PaymentPaid::class, function (PaymentPaid $event) {
    $event->payment->product;   // what was bought
    $event->payment->email;     // by whom
    $event->payment->amount_cent;
});
```

**Dispatched once per payment**, guaranteed by a conditional `UPDATE` rather than by a check, and
the claim stands in the database *before* any listener runs. A listener may therefore grant access
without carrying its own idempotency for the ordinary case — redelivery, a duplicated request, two
deliveries landing together. `PaymentFailed` works the same way, on its own column.

**The one case a listener must still think about: its own exception.** If a listener throws, the
claim is released, the exception reaches the caller, the webhook answers non-2xx and the provider
delivers again — so that listener, and every other listener on the event, runs a second time. The
alternative would be keeping the claim, and the failure mode of that is a customer who paid, got
nothing, and no retry ever comes, silently, because the row says fulfilled. Given the choice, this
package repeats rather than loses. Make irreversible work in a listener idempotent, or queue it.

What a payment *means* belongs to your site. There is one optional exception, below.

### Entitlements (optional)

With [`goldnead/statamic-entitlements`](https://github.com/goldnead/statamic-entitlements) installed:

```php
// config/statamic-payments.php
'entitlements' => ['enabled' => true],

'products' => [
    'noten-paket' => ['name' => '…', 'amount_cent' => 1900, 'grants' => 'noten-fruehling'],
],
```

Off unless all three are true: the sibling installed, the flag on, and the product carrying
`grants`. A failure in the sibling is logged and swallowed — the money was taken and the row says
so; an entitlements outage must not send the whole webhook round again.

#### Buying for someone else (a team)

By default the access belongs to the buyer's address. To buy for a team, a company or another
user, name it in `$details['for']`:

```php
app(Checkout::class)->start('chorlizenz', $buyer, $returnUrl, null, [
    'for' => $team,              // a saved Eloquent model, a Statamic user, or a SubjectReference
    'meta' => [
        // Billing data for statamic-invoices. An address in fields is turned into text.
        'address' => ['company' => 'Kammerchor Nord e. V.', 'line1' => 'Chorweg 1',
                      'postal_code' => '20095', 'city' => 'Hamburg', 'country' => 'DE'],
        'vat_id' => 'DE123456789',
    ],
]);
// Subscriptions::start($product, $buyer, $returnUrl, $details) takes the same `for`.
```

- `for` is checked at the till: the type must be one entitlements can find a record behind (a
  morph-map alias or an Eloquent class, or `user`), and the record must exist. Otherwise the
  purchase goes ahead for the address and a warning is logged. Any other PHP type (an array, a
  string) throws `InvalidArgumentException`.
- **The package checks that the record exists, not that the buyer may buy for it.** Membership
  and brand are the caller's to check (statamic-teams does in `Teams::checkout()`).
- It is stored as `meta.entitlement_subject = {type, id}`. That key is reserved: passing it inside
  `meta` throws.
- Grant, renewal, pause, cancellation, end, refund and chargeback then act on that subject, and
  only on grants this package wrote for **that** purchase (`source = statamic-payments`,
  `source_ref` = the payment's or the subscription's provider id, current or earlier). A
  renewal extends that grant itself, never shortens it and fires `EntitlementRenewed`; it does
  not go through entitlements' `renew()`, which takes any grant of the subject. A second purchase,
  a second subscription and a grant made by hand stay untouched.
- A full refund or chargeback of one cycle payment takes the access of the whole subscription,
  on purpose: the access is one grant for the agreement, not one per month, and money that went
  back means that period was not paid for.
- A subscription, its cycles, a follow-up offer and a resumed checkout keep the subject of the
  first payment unless the caller names another.

A subscription takes these keys of its first payment's `meta`: `entitlement_subject`, `team_id`,
`team_uuid`, `paid_by`, `company`, `address`, `address_fields`, `vat_id`. More with
`Subscriptions::inheritMeta('thanks_ref', …)` from a service provider's `boot()`.

## In the Control Panel

Utilities → **Payments**. When, what, how much, paid or not, **fulfilled or not**, and who bought it.
Built on core's `Listing`, so search, sorting and column choice behave like the rest of the CP.

The column that earns the screen is `Fulfilled`. Mollie can tell you the money arrived; only the site
knows whether the buyer got anything for it. The **Filters** menu has one entry for exactly that
case: *Paid, not fulfilled*. It survives sorting, paging and a reload, and it can be kept as a saved
view.

The payment detail page offers a two-step refund for Stripe and Mollie to users with the
additional permission `refund payments`. Disputes stay in the provider dashboard.

Access is the `access payments utility` permission, which appears in Statamic's own permission list
once the addon is installed.

### One payment, whole

Clicking a row (or **Details** in its menu) opens `cp/utilities/payments/{id}`: the amount, status
and timestamps at the top, then panels the way a publish form groups its fields — **lines** (kind,
quantity, unit price, the offer it was sold through), **buyer** (email, name, country, the address
from `meta.address`, the VAT ID from `meta.vat_id`), **consent** under § 356 (6) BGB (when, the exact
wording, the version of the instruction), the **access window** from `meta.access`, **origin** (UTM,
referrer, landing page), **payment method**, **refunds**, **related** (original order, follow-up
offers, subscription, invoice, withdrawals, cancellations) and **communication** — see below. With
`statamic-webhook-manager` installed, a panel lists that payment's webhook deliveries.

Same permission as the listing. On a multi-brand install with a brand selected, a payment of another
brand is a 404, not a 403: "does not exist" gives away less than "exists, not yours".

### The communication log

What went out for an order — the invoice mail, the welcome mail, a note from support — is otherwise
in nobody's memory once the mail log has rotated. `payment_communications` keeps one line per event,
append-only, and the detail page shows them newest first.

**It is a log, not a listener. Nothing is recorded that nobody records.** This is the one thing to
understand before you look at an empty panel and call it broken: the addon cannot see mail that
other code sends, so an order whose confirmation, access details and welcome mail all came from your
own site shows *no* lines at all. That is not a defect, it is a missing call — and the first real
purchase is where people find that out. Wire it up when you wire up the mail, not afterwards.

The addon records its own: the portal link (on the address's latest order), the withdrawal
acknowledgement and the withdrawal reported to the merchant (where a payment matched), the
cancellation acknowledgement, the cancellation reported to the merchant and the portal's
cancellation confirmation (on the subscription's latest payment), the abandoned-checkout reminder,
and a note when a reminder was suppressed. That is all of them, and none of them happens on an
ordinary purchase.

`statamic-invoices` records its invoice mail — but only when one actually went out. With
`INVOICES_DELIVER=false` no invoice mail is sent, so there is correctly no line, and the empty panel
is telling the truth.

Everything your own site sends is yours to record, through the facade:

```php
use Goldnead\StatamicPayments\Facades\PaymentLog;

PaymentLog::mail($payment, 'purchase_confirmation', $to, $subject);        // $payment or its id
PaymentLog::mail($payment, 'access', $to, $subject, 'failed', ['error' => $e->getMessage()]);
PaymentLog::note($payment, 'support', 'Zugang von Hand verlängert bis 31.12.');
PaymentLog::record($payment, 'export', 'datev', ['reference' => $batchId]);
PaymentLog::for($payment);                                                  // newest first
```

The usual place is the listener that already sends the mail, one line below the send — so a mail that
was not sent leaves no line saying it was:

```php
class SendPurchaseConfirmation
{
    public function handle(PaymentPaid $event): void
    {
        $mailable = new PurchaseConfirmation($event->payment);

        Mail::to($event->payment->email)->send($mailable);

        PaymentLog::mail($event->payment, 'purchase_confirmation', $event->payment->email, $mailable->envelope()->subject);
    }
}
```

`kind` is yours (64 characters); the screen translates the ones it knows (`invoice`,
`purchase_confirmation`, `access`, `receipt`, `portal_link`, …) and shows the rest as written.
Channels are `mail`, `webhook`, `export`, `note`; statuses `sent`, `failed`, `queued`. Every write
dispatches `PaymentCommunicationLogged`.

**A write that fails never throws.** A missing table, a lost connection — the mail is out either way,
and a checkout must not fail because its diary did. The failure is logged as a warning, loudly, so a
gap in the log is never mistaken for "nothing was sent".

### Subscriptions

Utilities → **Subscriptions**, next to it: the agreements rather than the money. Product, whether it
is a subscription or a payment plan, what one cycle costs, the rhythm, how many cycles have been
charged (`2 / 3` while there is an end to count towards), the next charge, the status and the buyer.
Sorted by what is charged next, so what is about to happen is at the top.

Two filters: **Status**, and **Still running** — the second is `isLive()` asked of the query, which
is the "who is still being charged" list.

Clicking a product opens a read-only slide-over with the whole agreement and the cycles it has
actually been paid: date, amount, status. The cycles are ordinary payments, so they also appear on
the Payments screen.

**Cancelling** is available from a row's menu and from the bulk toolbar, and both run the same
`Support\Subscriptions::cancel()`: the provider is told first and its answer is what gets written. A
provider that refuses, or that accepts the call and goes on reporting the agreement as running,
produces a **red** toast and leaves the row untouched. Nothing here creates a subscription — one is
what a confirmed first payment leaves behind, never something typed into a form.

Access is the separate `access subscriptions utility` permission. "May read the till" is not the same
authority as "may end an agreement".

## Order bumps and follow-up offers

A payment carries **lines**, not a single product, so a checkbox at checkout
adding a second item is one payment with two lines:

```php
app(Checkout::class)->start(['noten-paket', 'uebungsblaetter'], $buyer);
app(Checkout::class)->start(['noten-paket' => 1, 'uebungsblaetter' => 3], $buyer);
```

**All or none.** A handle that is not in the catalogue refuses the whole
checkout rather than quietly dropping the line — dropping it would charge the
buyer for less than the page offered, and the first anyone hears of it is a
customer who paid for two things and got one. Two currencies in one payment are
refused for the same reason.

An offer *after* the payment, charged without new card details, is off by
default and has its own page: [docs/follow-up-offers.md](docs/follow-up-offers.md).
Read it before switching it on — the technical part is small, the part that
decides whether you may ship it is not.

## Consent, withdrawal and cancellation

Three things German consumer law wants from a shop that sells digital goods to
consumers, and what this addon does about each. **None of this is legal
advice**; the wording and the decisions below are documented so a lawyer can
check them, not so you can skip the lawyer.

### Recording the consent (§ 356 Abs. 6 BGB)

For digital content delivered at once, the right of withdrawal ends only if the
buyer expressly agreed to immediate delivery and acknowledged losing the right.
A checkbox that is validated and forgotten proves nothing afterwards, so the
payment row carries two columns, written in the same INSERT as everything else:

| Column | What it is |
|---|---|
| `consent_at` | when the buyer agreed |
| `consent_text` | the exact wording that stood next to the checkbox, in full |

The text itself is stored and not a version key: the wording will change, and
"agreed" without the version agreed to is worthless. **Both columns are
immutable** once set — a later save that changes or erases either throws a
`LogicException`. Rows that predate the column stay `null`, which is the honest
state.

Hand both in through the details, together or not at all:

```php
app(Checkout::class)->start('noten-paket', $buyer, null, null, [
    'consent_at' => now(),
    'consent_text' => __('statamic-payments::messages.order_consent'),
]);
```

`consent_at` takes a Carbon, a `DateTimeInterface` or an ISO-8601 string and
must not lie in the future; `consent_text` must be non-empty and at most 4000
characters. A follow-up offer accepted through `POST /!/statamic-payments/offer`
records its own consent — the wording arrives in a hidden `consent_text` field,
falling back to `messages.order_consent` — and **does not inherit** the
original order's: every purchase is its own contract. A hidden field is a
field anybody can edit, so the submitted text is written only if it is one of
the sentences your pages actually show: `messages.order_consent` (German and
English) plus whatever you list in `consent.accepted_texts`. Anything else is
replaced by the addon's wording and logged as `consent text mismatch`.

**If you use `statamic-payments` without `statamic-funnels`, you build the
order summary, the button label and the consent text yourself** and pass
`consent_at`/`consent_text` when starting the checkout. This addon renders no
checkout page; the Button-Lösung of § 312j BGB is the host's to satisfy, and
the row can only record what the host hands it.

### The withdrawal button (§ 356a BGB, since 19 June 2026)

A shop that concludes distance contracts with consumers through a website has
to offer an electronic withdrawal function. The addon ships it, **public and
without a login**, in two steps:

```
GET  /!/statamic-payments/widerruf                       step 1: name, email, order reference, contact, message
POST /!/statamic-payments/widerruf                       …creates the declaration, leads to step 2
GET  /!/statamic-payments/widerruf/{W-…}                 step 2 (this browser only) / step 3 (anyone with the reference)
POST /!/statamic-payments/widerruf/{W-…}/bestaetigen     „Widerruf bestätigen" — the withdrawal itself
```

Step 2 shows the entered details above a single button reading „Widerruf
bestätigen" (§ 356a Abs. 3). Pressing it sets `confirmed_at`, mails the consumer
an acknowledgement at once (§ 356a Abs. 4: reference `W-XXXXXXXX`, date, time
and time zone, the order reference they typed) and notifies you at
`withdrawal.notify` (falling back to `portal.from`, then `mail.from`). Step 3
shows the reference and the time, nothing else, and stays readable for anyone
who has the reference — the mail says the same. A second press is one
withdrawal, one mail, one time.

**The form says nothing about whether an order exists.** Matching to a payment
happens after confirmation, on the server, on an unambiguous hit only (address,
case-insensitively, plus our id or the provider's id), and the result reaches
you and not the consumer. An unmatched declaration is still a declaration and
still acknowledged. `WithdrawalConfirmed` carries `withdrawal` and the nullable `payment`.
If a listener throws, repeating confirmation retries the event without resending the two emails.
Listeners must tolerate redelivery. The checkout stores the digital flag on each line. The consent
hint (`right_expired_hint`) requires every item to be marked `digital: true` in its metadata.
For older orders without items the payment product is checked.

Bind `Goldnead\StatamicPayments\Contracts\GoodsReceipt` in the container to supply the receipt date
through `receivedAt(Payment $payment): ?DateTimeInterface`. The merchant hint counts `withdrawal.days`
(default 14) from that date. For goods and mixed baskets a missing date leaves the period unknown.
Digital purchases and unclassified legacy orders without items or a receipt service retain the
fallback to `paid_at`, then `created_at`. A failing receipt service leaves the period unknown.

**Put the link in the footer, on every page, labelled „Vertrag widerrufen".**
§ 356a Abs. 1 wants the button „während des Laufs der Widerrufsfrist auf der
Online-Benutzeroberfläche ständig verfügbar, hervorgehoben platziert und für
den Verbraucher leicht zugänglich". The wording is in
`withdrawal.button`; the address comes from

```
{{ payments:withdrawal_url }}                       Antlers
Goldnead\StatamicPayments\Legal\Links::withdrawal()  PHP, null when switched off
route('statamic-payments.withdrawal.form')
```

Your withdrawal instruction (Widerrufsbelehrung) is not part of this addon; put
its URL in `withdrawal.policy_url` and the form links to it.

Withdrawals appear in the Control Panel under Utilities → Withdrawals
(permission `access withdrawals utility`), with the matched payment, the hints
and a „Mark as handled" action that takes a note (permission `handle payment
withdrawals`). The screen lists confirmed declarations only.

### The cancellation button without a login (§ 312k BGB)

The customer portal already cancels a subscription behind a mailed link. Under
the prevailing reading of § 312k the *declaration* must be possible without an
identification step, so there is a second way in, built like the withdrawal:

```
GET  /!/statamic-payments/kuendigung                     „Verträge hier kündigen": name, email, contract reference, type, reason, date
POST /!/statamic-payments/kuendigung
GET  /!/statamic-payments/kuendigung/{K-…}               confirmation page / acknowledgement
POST /!/statamic-payments/kuendigung/{K-…}/bestaetigen   „jetzt kündigen"
```

The confirmation page carries what § 312k Abs. 2 Nr. 1 names — type of
cancellation (ordinary or extraordinary, the latter with its reason), the
identification, the requested date — under a button reading „jetzt kündigen".
Both button labels are statutory and live in `cancellation.button` and
`cancellation.confirm_button`. Confirming acknowledges by mail and on the page
with date, time and the requested date, and notifies you.

Where the declaration names **one running** subscription unambiguously **by
the provider's id** (address plus e.g. `sub_…`), it is cancelled at the
provider immediately through `Subscriptions::cancel()` — provider first, row
second, exactly as the portal does — and `provider_cancelled_at` is set. A
match by our own running number (`subscriptions.id`) is attached to the row
but **not** cancelled automatically: that number is guessable, the provider's
is not, and an address plus "105" must not be enough to end somebody's
contract. Your notification says "matched by customer number, please check and
cancel in the Control Panel". Where nothing matches, or the provider will not
confirm, nothing is written to the subscription and your notification says so.
The consumer receives the acknowledgement either way: the declaration has
reached you.

A requested date in the future does **not** hold the provider-side cancellation
back. What the provider cancels is the next charge, and a charge after a
received cancellation is the harm the button exists to prevent; the date is
recorded and reported so you can carry the service to it where it is owed.
(Decision of 1 September 2026, documented for review.)

Footer link: `{{ payments:cancellation_url }}`, `Legal\Links::cancellation()`,
`route('statamic-payments.cancellation.form')`. Control Panel: Utilities →
Cancellations, permissions `access cancellations utility` and `handle payment
cancellations`.

Both flows are on by default and under `statamic-payments.withdrawal` and
`statamic-payments.cancellation` (`enabled`, `prefix`, `throttle`, `notify`,
`policy_url`, and `days` for the withdrawal). Every word the consumer reads is in
`lang/*/withdrawal.php` and `lang/*/cancellation.php`.

## Extending the catalogue

Another addon can contribute priced things:

```php
use Goldnead\StatamicPayments\Support\Catalogue;

Catalogue::extend(function (string $handle): ?array {
    return $handle === 'offer:fruehling'
        ? ['name' => 'Frühlingsangebot', 'amount_cent' => 1200]
        : null;
});
```

**The configured catalogue wins.** A resolver may add handles, never reprice one the site has
already decided about — config is the site owner's word, an addon is a helper. And the amount still
never comes from a request: a resolver runs on the server, which is the whole reason this is a seam
rather than a parameter.

`goldnead/statamic-offers` is built on it.

## Free products, and discounts

A product may cost **zero**. It is looked up in the catalogue like any other, the provider is never
called, and the payment is marked paid and fulfilled on the spot — same `PaymentPaid` event, same
one-time claim, so a listener that grants access cannot tell the difference and a free product is
not an account with nothing in it.

A **missing or mistyped** price is still refused. That is the distinction worth keeping: `0` is
somebody saying "this one is free"; `null`, a negative number, or `'19,00'` is a mistake, and a
mistake must never become a giveaway.

For a total lower than its lines, hand `start()` a `Discount`:

```php
use Goldnead\StatamicPayments\Support\Discount;

app(Checkout::class)->start(
    ['kurs', 'begleit-cd'],
    ['email' => $email],
    $returnUrl,
    new Discount(code: 'FRUEHLING', amountCent: 2500),
);
```

This addon knows nothing about coupons and should not: what a code is worth, who may use it and how
often are questions about **pricing**, and pricing lives in `statamic-offers`. What lives here is the
consequence — the payment records `discount_code` and `discount_cent`, so an old receipt keeps
saying what came off even after the coupon is edited or expires.

A `Discount` is built by server-side code that looked something up, never from input. The checkout
clamps it anyway: it cannot exceed the total and cannot be negative, because a bug upstream should
cost a wrong price, not a payment the provider rejects.

## Refunds

CP refunds require an active brand matching the payment. Payments without a brand cannot be
refunded in the CP. Select quantities on a paid order, review the total and confirm within ten minutes.
The server calculates the amount from the remaining unit counts and line discounts, including
shipping. Stripe Checkout sessions and invoices require a read during review to resolve the
PaymentIntent or charge. Only Stripe refunds marked `succeeded` are booked. Subscribe to
`refund.updated` and `refund.failed` to settle pending refunds or release failed requests.
Confirmation submits one refund request. A pending request blocks further submissions for this
payment. Check the provider before manually reconciling an uncertain or cancelled request in
`payment_refund_requests`. Mollie bookings wait for `refunded`.

`PaymentRefunded::$lines` and `payment_refunds.lines` contain the allocation as a list of
`payment_item_id`, `quantity` and `amount_cent` values. Dashboard refunds are still recorded
by provider reference with `lines` set to null. An unallocated amount blocks further line selection
in the CP because the remaining quantities are unknown. To record a movement already made elsewhere,
use `app(Refunds::class)->record($payment, 3000, 're_provider_id')`.

An **amount and a time**, never a status. An order half repaid is still a paid order — the money
moved and the thing was delivered — and a status forced to choose between "paid" and "refunded"
would be wrong about the other half.

`PaymentRefunded` carries both what came back this time and whether everything has now been repaid,
because those answer different questions. Passing the provider's own refund id makes it idempotent:
a re-announced refund is not booked twice.

**On a full refund the access goes with the money.** With the entitlements bridge on, every product
line of the order is revoked with a reason. This is the one place in the bridge that revokes — a
cancelled subscription keeps its paid period, because it *was* paid for; a refund is the opposite
fact. A **partial** refund leaves access alone: half the money back is not half a course, and there
is no honest way to withdraw half an access.

If a full refund **fails after the order was delivered**, the access stays withdrawn. Restoring it is
a human decision, as after a won dispute. The log says so once, with the payment and the refund.

## Chargebacks

A chargeback is not a refund, and it does not go in `refunded_cent`. A refund is a decision
somebody here made; a chargeback is one made against them. It carries a fee, it has a deadline for
evidence, and it may still be won — counting the two together would make every revenue figure
wrong about both. So it gets its own state, `charged_back_at`, next to the status rather than
instead of it: a disputed order is still `paid`, because the money did move and the thing was
delivered.

Both providers feed it, and neither needs configuring beyond the webhook — though Stripe needs one more event subscribed:

| Provider | How it arrives |
|---|---|
| Stripe | `charge.dispute.created`, its own event. Subscribe the endpoint to it. |
| Mollie | As a change on the payment. The ordinary webhook carries the id; the amount is read back from the provider. |

**`created`, not `closed`.** A dispute that has been opened has already removed the money. Waiting
for the outcome would leave the buyer with their access and the seller with neither the goods nor
the payment, for weeks. If the dispute is later won, restoring access is a human decision — the
same line this package holds on cancelling an invoice.

**The invoice is never cancelled automatically.** Cancelling one says the sale did not happen, and
nothing here may quietly decide that.

Recording is idempotent over the provider's own id, through a unique index — the same mechanism as
refunds, and for the same reason: a redelivered dispute must not revoke access twice.

One caveat written down rather than discovered: Mollie announces a chargeback on the payment rather
than as its own object, so **a second, separate Mollie chargeback on the same payment is seen as
the same one**. That is the trade for not making an extra API call on every ordinary webhook.
Stripe has a real per-dispute id and does not have this limit.

`PaymentChargedBack` carries the payment, the reference, the amount and the provider's own reason.
With the entitlements bridge on, the access is withdrawn in full.

## Dunning

What happens when a cycle of a running agreement is not paid. **Off by default**, like everything
here that writes to a customer.

```php
// config/statamic-payments.php
'dunning' => [
    'enabled' => true,
    'stages' => [3, 7, 14],   // days after the failure
    'grace_days' => 7,
],
```

Then schedule the pass. Nothing is scheduled for you, the same line this package holds for the
abandoned-checkout sweep:

```php
Schedule::command('payments:dunning')->daily()->withoutOverlapping();
```

`payments:dunning --dry-run` says what would happen and changes nothing.

### What it does

A failed cycle fires `SubscriptionCycleFailed` — new, and the counterpart to `SubscriptionStartFailed`
at the other end. Nothing is sent on the spot: the first letter is due days later, because a
sequence that wrote immediately would be writing before the provider has made its own retry.

Each letter carries a **signed, short-lived link into the customer portal**, where the payment
method can be changed. Short-lived is the point — it is minutes, not days. An expired one lands on
the portal's own "send me a link" page rather than nowhere, so a letter read the next morning still
works, with one extra click.

**On Stripe the sequence starts from the event, not the invoice status.** An invoice whose charge
failed stays `open` through Stripe's whole smart-retry window and only becomes `uncollectible`
afterwards, if the account is set up that way — so a sequence that waited for the status would
never start at all. `invoice.payment_failed` is therefore read as what it says. It can only make a
payment the provider already reports as **unpaid** count as failed; nothing in a webhook can make
anything paid. Subscribe the endpoint to that event.

**The sequence hangs on the provider, not on the calendar.** Before every letter the payment is
asked about at the provider. If the money arrived in the meantime the sequence ends **silently** —
no further letter, and no "we could not reach you" either. A card that failed on Tuesday and worked
on Thursday is an ordinary week at a payment provider, and nobody needs to hear about it. A
provider that will not answer sends nothing that run rather than writing on a guess.

**It ends.** After the last stage plus `grace_days` the agreement is ended and the access goes with
it, through the `SubscriptionEnded` listener that already exists. A sequence that only ever sends
leaves a free customer behind for ever. `grace_days => 0` means *the day after the last letter*,
not *instead of it* — the last letter is always written before the deadline is acted on.

**Switching it back off closes the running sequences, it does not freeze them.** The next
`payments:dunning` clears every open sequence and says how many. The agreements themselves stay
exactly as the provider set them, because a switch is not a cancellation — and the failed cycle
rows underneath become prunable again. Left standing, they would have received no further letter,
reached no ending, and been skipped by `payments:prune-unpaid` for ever.

**The run exits non-zero if any sequence threw**, naming the number, so a scheduler does not report
a silent success for a pass in which nothing worked.

### The gates

Every letter goes through the same three, in this order:

1. **Suppression.** Somebody who asked never to be written to meant it. A dunning letter is
   transactional, and the suppression list knows no such exemption. The sequence still ends on its
   own schedule; they simply are not told.
2. **The frequency cap** does *not* hold it — not warning somebody because they had a newsletter
   this week would be the wrong economy. It is still counted afterwards, so the Control Panel can
   say "three marketing mails and one payment notice".
3. **The brand.** Where `statamic-brand-context` is installed and configured, the letter leaves
   through that brand's own sender, so on a multi-brand install the second brand's letter does not
   arrive under the first brand's name.

Each stage is claimed with a conditional `UPDATE` before the mail is built, so two workers on one
schedule cannot both write to the same customer. If the send then fails, the claim goes back and
the next run tries the same stage again — a letter lost to a broken relay must not cost somebody a
stage of their own sequence. A missed week does not send three letters at once either; the customer
gets them one run at a time.

The mail is `resources/views/dunning/mail`, publishable, or an email-templates slug in
`dunning.mail.template`.

## Deleting checkouts that were never paid

```php
// config/statamic-payments.php
'prune_unpaid_after_days' => 30,
```

```bash
php artisan payments:prune-unpaid --dry-run
```

The reason is not tidiness. A paid order carries a retention *obligation*; an abandoned checkout
carries the opposite — the row holds the name and email of somebody with whom no contract was ever
concluded. Deleted rather than anonymised: an anonymised record with no purpose is still a record.

Never touched: anything paid, fulfilled, refunded, or that reached a final status — a failed attempt
may still be a question later — and anything inside a running reminder sequence, because an
automation whose trigger vanishes underneath it fails halfway through.

## What an invoice will need

Two facts are recorded at checkout because they cannot be recovered afterwards.

**The buyer's country**, frozen on the payment — not a reference to a customer record that changes
later. Pass it in the buyer array; it is normalised to ISO 3166-1 alpha-2 and anything else is
dropped rather than stored, because a wrong VAT rate looks like an answer:

```php
app(Checkout::class)->start(['kurs'], [
    'email' => 'wer@example.com',
    'country' => 'AT',
]);
```

If the checkout has no country, the provider fills the gap at fulfilment wherever it recorded one —
`country_source` then names the provider instead of `checkout`. That distinction matters: the EU
asks for two non-contradictory pieces of evidence for a consumer's location, and "the card issuer
said so" is worth more than "somebody typed it".

**The discount, per line.** A payment records one discount amount; an invoice has to place it across
lines that may sit at different VAT rates. Sheet music at 7%, a course at 19%, one voucher across
both — from the total alone that split is unrecoverable. `payment_items.discount_cent` carries it,
distributed proportionally to line value, with leftover cents going to the largest lines first so
the parts always add up to the whole.

Existing rows keep `null` for the country and `0` for the line discounts. That is the honest state,
and everything downstream has to tolerate it rather than guess.

## Where the sale came from

A payment can carry the campaign that produced it: `utm_source`, `utm_medium`, `utm_campaign`,
`utm_term`, `utm_content`, `referrer` and `landing_page`. The names are LeadHub's, letter for
letter, so the two sides never have to translate.

**Hand them in at the start of the checkout, not at the end.** The addon reads no request, ever —
the amount does not come from one and neither does this. Where you read them out of is your
decision (a session, a cookie, a signed link); what the addon refuses to do is invent them.

```php
app(Checkout::class)->start(['noten-paket'], $buyer, $returnUrl, null, [
    'utm_source' => session('utm.source'),
    'utm_campaign' => session('utm.campaign'),
    'landing_page' => session('utm.landing_page'),
]);
```

The reason for the timing is that there is no later. A visitor arrives from a newsletter, browses
for three days and buys; by the time the money lands, the campaign lives nowhere but in that
session. Read from the success redirect it is already gone, and "which newsletter sold anything"
stays unanswerable forever.

A wrong **type** throws — that is your code being wrong. An over-long **value** is cut to the
column width — that is a link builder appending noise, and no purchase may fail over it. A blank
value is dropped rather than stored, because "came from nowhere" and "we did not look" are the same
statement and both are `null`.

A follow-up offer inherits the original's attribution, so the upsell counts towards the campaign
that earned it.

## Sending purchases to LeadHub

Off by default. `STATAMIC_PAYMENTS_LEADHUB=true` (or `statamic-payments.leadhub.enabled`) and
`goldnead/statamic-leadhub` installed, and a paid order then leaves two facts in the CRM: a line on
the buyer's timeline saying what they bought, and an entry in their revenue ledger saying what it
was worth. A refund corrects both. The contact is created if it does not exist — a purchase may do
that, unlike a tracking pixel.

Both halves are idempotent: the timeline entry is keyed by a dedupe key, the ledger line by
`payments:payment:<id>`. A redelivered webhook changes nothing.

`php artisan payments:leadhub-backfill` sends paid orders that never arrived — because the bridge
was switched on afterwards, or the CRM was briefly unavailable. Safe to repeat.

**One limit, stated plainly:** a payment has no brand. On a multi-brand install
(`BRAND_CONTEXT_MULTI_BRAND=true`) the CRM resolves the contact against whichever brand is active,
and a payment webhook has none — so the bridge is built for single-brand sites today. The ledger
entry itself takes its brand from the contact rather than from the ambient context, so nothing is
mis-filed; what a multi-brand site would see is a contact not found and a warning in the log.

**Anything else your invoice needs goes in the same insert.** `Checkout::start()`,
`FollowUp::accept()` and `Subscriptions::start()` all take a `$details` array; besides the
attribution keys above it accepts `meta`, `country` and `country_source`, and writes them in the
same transaction as the payment:

```php
app(FollowUp::class)->accept($original, 'begleit-cd', $context, [
    'meta' => ['address' => $anschrift],
    'country' => 'DE',
]);
```

Adding it *after* the call would be a race against the webhook, and losing that race produces an
invoice without the buyer's address: a missing mandatory detail above 250 EUR, on a document that
gets cancelled and reissued rather than corrected. Fields the package owns (the amount, the product,
the status, the provider's ids) are refused with an exception rather than quietly dropped.

Subscription cycles have no caller to be given anything: the provider charges on its own and the row
is written in the webhook. They inherit instead, taking the first payment's `meta` minus the keys the
package runs itself, plus a `meta['cycle_of']` pointer, because the `subscription_id` column is still
empty when `PaymentPaid` fires. See `docs/follow-up-offers.md`.

The amount is inherited too — and only as long as the provider says nothing about it. **A cycle the
provider prices at zero or less is not booked at all**, with a line in the log. Stripe writes an
invoice worth nothing whenever a subscription with a trial period starts, and marks it `paid`;
booking it would give the buyer a second order and a second entitlement for a charge that happened
once. A **negative** total is the same refusal seen from the other side: the pro-rated credit note
Stripe writes on a mid-period downgrade also stands `paid` and also names the agreement, and booking
it would create a paid order over the full amount for a period in which money went *out*. An answer
that simply does not carry an amount is not the same as one that says zero — then the agreement's
amount stands, exactly as before.

The same refusal catches a cycle waived by a 100% coupon, and there the cost has to be said plainly:
it books nothing, so it extends no access — access is extended against a payment that was actually
paid — and `recordCycle()` does not run either, so `next_payment_at` is not moved on. The buyer
loses access and the agreement looks overdue on screen while the provider is perfectly happy. That
is why only the **first** cycle logs at `info`: it is the trial invoice, it arrives on every single
signup, and an alarm that always rings gets ignored. Every later zero-or-less cycle logs at
`warning` and says outright that no access was extended.

## Webhooks through the Webhook Manager

With `goldnead/statamic-webhook-manager` installed, every payment moment below appears there as a
trigger ("Payments: subscription paused" / "Zahlungen: Abo pausiert"). Pick one on an outbound
webhook and a Zapier zap, an n8n flow or a CRM hears about it. Nothing to switch on: offering a
trigger sends nothing, data leaves only through a webhook somebody creates.
`STATAMIC_PAYMENTS_WEBHOOK_MANAGER=false` (`statamic-payments.webhook_manager.enabled`) hides them.

The handles are the ones the automations addon uses for the same moments. Two public events are
not offered, as in automations: `SubscriptionCycleFailed` (the raw provider status behind
`subscription_attempt_failed` and `failed`) and `PaymentCommunicationLogged` (a line in this
addon's mail log).

**Brand.** Each moment is delivered in the brand of the row it is about, not the brand that happens
to be current: a provider webhook and the reminder command have none. A multi-brand install
therefore sends a brand's renewals through that brand's hooks only. `CheckoutBlocked` has no row
and uses the visitor's brand. A row naming a brand that cannot be set (deleted, a bad backfill) is
**not delivered** and logged as a warning, rather than sent through the current brand's hooks.

**After the commit.** A moment that fires inside a database transaction is handed to the manager
once that transaction commits, and never if it rolls back.

**Duplicates and order.** `event_id` is the same every time the same moment is told again (a
redelivered provider webhook, a repeated command), so a receiver can drop the second one.
`occurred_at` is when the moment happened according to the rows (`paid_at`, `refunded_at`,
`ended_at` …), not when it was sent. **Order is not guaranteed:** `affiliates.commission_reversed`
can reach a receiver before `payments.refunded`, and a delivery that is retried arrives late. Sort
by `occurred_at`, deduplicate by `event_id`.

### What every body carries

```json
{
  "event": "payments.subscription_paused",
  "event_id": "5f1c0e4a9d2b7c3e8a1f6b0d4c9e2a7f3b8d1c6e",
  "occurred_at": "2026-09-24T10:12:03+02:00",
  "brand": { "id": 2, "handle": "nordlicht" },
  "subject_type": "subscription",
  "subject_id": 41,
  "subscription": { "...": "see below" },
  "resumes_at": "2026-10-24T00:00:00+02:00",
  "by": "portal"
}
```

Money is always `*_cent` (integer, minor units) next to `currency`. Times are ISO 8601 or `null`.
`brand` is `null` without `statamic-brand-context`. `subject_type` / `subject_id` name the object
the moment is about, so the manager's "deliveries for this object" log files it correctly.

**`payment`**: `id`, `provider`, `provider_id` (null until the provider knows the payment),
`status`, `product`, `amount_cent`, `currency`, `discount_code`, `discount_cent`, `refunded_cent`,
`email`, `name`, `country`, `subscription_id`, `parent_payment_id`, `items[]` (`product`, `offer`,
`name`, `kind`, `quantity`, `amount_cent`, `discount_cent`), `attribution` (`utm_source`,
`utm_medium`, `utm_campaign`, `utm_term`, `utm_content`), `created_at`, `paid_at`, `refunded_at`,
`charged_back_at`.

**`subscription`**: `id`, `provider`, `provider_id`, `status`, `product`, `amount_cent`, `currency`,
`interval`, `times`, `times_charged`, `email`, `name`, `starts_at`, `next_payment_at`, `paused_at`,
`resumes_at`, `cancelled_at`, `ended_at`, `created_at`.

**Never in a body:** card digits and label, card expiry on the agreement, the mandate, the
provider's customer reference, provider responses, `meta` (holds the thank-you token), the portal
link, consent text, referrer and landing page (a URL can carry a token), the full IP address.

| Trigger | Besides the common keys |
|---|---|
| `payments.paid` | `payment` |
| `payments.failed` | `payment` |
| `payments.refunded` | `payment`, `refund` (`amount_cent`, `currency`, `full`) |
| `payments.charged_back` | `payment`, `chargeback` (`reference`, `amount_cent`, `currency`, `reason`) |
| `payments.checkout_abandoned` | `payment` |
| `payments.checkout_blocked` | `blocked` (`reason`, `email` as typed, `ip_prefix` /24 or /48) |
| `payments.subscription_started` | `subscription`, `payment` |
| `payments.subscription_start_failed` | `payment`, `reason` |
| `payments.subscription_renewed` | `subscription`, `payment` |
| `payments.subscription_attempt_failed` | `subscription`, `payment`, `attempt` |
| `payments.subscription_payment_upcoming` | `subscription`, `due_at`, `days_before` |
| `payments.subscription_card_expiring` | `subscription`, `expires_at` |
| `payments.subscription_card_expired` | `subscription`, `expired_at` |
| `payments.subscription_paused` | `subscription`, `resumes_at`, `by` (`cp`, `portal`) |
| `payments.subscription_resumed` | `subscription`, `by` (`cp`, `portal`, `schedule`) |
| `payments.subscription_changed` | `subscription`, `change` (`from_product`, `to_product`, `from_amount_cent`, `to_amount_cent`, `currency`, `direction` up/down/same, `proration_cent`, `immediate`, `by`), `proration_payment` |
| `payments.subscription_replaced` | `subscription` (the ended one), `purchase` (payment), `replacement` (subscription or null), `credit` (`amount_cent`, `currency`, `days`) |
| `payments.subscription_plan_completed` | `subscription`, `payment` |
| `payments.subscription_cancelled` | `subscription` |
| `payments.subscription_ended` | `subscription` |

`subscription_plan_completed` and `subscription_ended` fire at the same moment for a paid-off
instalment plan; hook one of them, not both.

## A subscription and the access it pays for

With `statamic-entitlements` installed and `entitlements.enabled` on, a subscription keeps its grant
in step by itself: a renewal pushes the window to the provider's own `next_payment_at`, and
cancelling or ending closes an open-ended grant at the end of the paid period.

Three rules, and each of them is deliberately *not* the obvious thing:

- **A renewal is not a second grant.** `grant()` refuses to widen an existing window on purpose — a
  retry is not a renewal — so calling it once a month would write a grant a month, and a year of
  membership would be twelve rows. Requires `statamic-entitlements` 1.1, which grew a `renew()` verb
  for this; against an older sibling the bridge stays quiet rather than writing the wrong thing.
- **Cancelling is not revoking.** Somebody who cancels has paid for the period they are in and keeps
  it to the end. Revoking would take away time they bought, and in the sibling a revocation carries a
  reason precisely because it means "taken away deliberately".
- **A renewal without a new date from the provider changes nothing**, says so in the log and stays
  open on the payment (`meta.renewal_pending`). A date that is not after the day of the payment is
  not a new one. The provider knows when it will charge again; a guess here is a grant that ends too
  early or too late, and either way the customer finds out first.

### Catching up what stayed open

Two steps after a payment can fail while the payment itself stands: the subscription step (counting
a cycle, starting or replacing an agreement) and the renewal of the access. Each leaves a note on
the payment, `meta.agreement_pending` or `meta.renewal_pending`, and this command does the open step
again:

```bash
php artisan payments:agreement-catch-up --dry-run   # lists, changes nothing
php artisan payments:agreement-catch-up
```

**Nothing is scheduled for you.** Without the command an open renewal stays open: paid, and without
the access. Schedule it:

```php
Schedule::command('payments:agreement-catch-up')->hourly()->withoutOverlapping();
```

It can be run again at any time. It delivers nothing a second time and counts a cycle at most once.
It exits non-zero while a payment is still open and names the payment ids, so let the scheduler
report failures.

What it does with an open renewal:

| Situation | Result |
|---|---|
| The end was noted when the cycle was paid | the access is renewed to that date |
| No end was noted | the provider is asked again. Its date counts if it is after the payment and at most one interval later (plus three days for months of different length) |
| No such date | nothing is renewed, the note stays, the command exits non-zero |
| The access has no end, or already reaches further | left as it is, the note goes |
| The cycle was refunded or charged back in full, or the access was withdrawn since | stays closed, the note goes |
| Paused since, with `pause.access` = `immediate` | stays closed, the note goes; resuming renews it |
| Switched to another product since | the product of the payment is renewed, not the new one |
| Cancelled since | the paid period is renewed, with an end |

Its limits:

- **The last instalment may never get a date.** A provider that names no next charge after the last
  one leaves the renewal open, and every run exits non-zero until a person decides. Set the end by
  hand and run the command again:

  ```php
  $payment = \Goldnead\StatamicPayments\Models\Payment::findOrFail($id);
  $meta = $payment->meta;
  $meta['renewal_pending']['until'] = '2027-03-22'; // the end you decided on
  $payment->forceFill(['meta' => $meta])->save();
  ```

- After a switch, or once the provider has charged again, its date belongs to something else and is
  not used. A later paid cycle settles the older one when it carries the access far enough;
  otherwise the end has to be set by hand as above.
- A product that is no longer in the catalogue stays open: nobody can say what it grants.
- `pause.access` is read when the command runs, not as it was on the day of the pause.
- Cycles lost before the note existed carry none and are not found.
- A cycle that could not be counted before its agreement ended is treated as a straggler: not
  counted, not renewed, and the command reports success for it.
- `EntitlementRenewed` can fire more than once for one cycle, also when two runs work at the same
  time. Listeners that send mail should check. Keep `withoutOverlapping()`.

## Abandoned checkouts

Somebody started a checkout and did not finish it. Off by default:

```php
// config/statamic-payments.php
'abandoned' => [
    'enabled' => true,
    'after_minutes' => 60,
],
```

Then run the sweep on a schedule:

```php
// routes/console.php
Schedule::command('payments:sweep-abandoned')->hourly()->withoutOverlapping();
```

Each unpaid checkout past the waiting period dispatches `CheckoutAbandoned` **once** — claimed with a
conditional update on its own column, so overlapping sweeps cannot both announce the same one. A
payment that arrives afterwards clears the claim, and the sequence should end on `PaymentPaid`, which
is the honest signal that they bought it.

`failed`, `expired` and `canceled` are not abandoned: those have `PaymentFailed` already, and
announcing both would mean two mails about one thing.

With `statamic-automations` installed, the trigger **Checkout Abandoned** appears under Payments and
needs no code at all.

> **Before you build a mail step on this.** The address on an unfinished checkout was given to
> complete a purchase, not to receive advertising. Whether a reminder may go out is a question of
> consent, not of configuration — and the suppression list belongs in front of the send either way.
> That is why this ships switched off.

### The reminder mail

If the consent question is answered, the addon can send the reminder itself:

```php
'abandoned' => [
    'enabled' => true,
    'after_minutes' => 60,
    'mail' => [
        'enabled' => true,
        'template' => 'warenkorb-erinnerung',   // an email-templates slug, or null
        'subject' => null,                       // null: the built-in subject
        'resume_url' => null,                    // null: a signed link that restarts the checkout
        'resume_days' => 14,
    ],
],
```

One mail per announced checkout, to the address on it. With `statamic-suppression` installed the
address is checked first; a suppressed one gets no mail and a note in the communication log instead.
Without that addon there is no list to ask — put your own in front, or leave this off.

With `statamic-email-templates` installed and `template` resolving, that template is sent exactly as
its preview shows, with the variables `{{ buyer.email }}`, `{{ buyer.name }}`, `{{ order.lines }}`
(an HTML list), `{{ order.total }}`, `{{ order.currency }}` and `{{ resume_url }}`. Without it, a
plain built-in mail goes out — German and English, no images, publishable under
`views/vendor/statamic-payments/abandoned/mail`.

`resume_url` is where the button points. Left `null`, it is a signed link
(`/!/statamic-payments/weiter/{id}`, valid `resume_days`) to an **order page** in the portal layout:
the lines, the total, the withdrawal note, the § 356 (6) consent box with the wording from
`meta.withdrawal` (or `messages.order_consent`), and one button reading „Zahlungspflichtig
bestellen". Opening the link creates nothing — a mail client prefetching it must not order. The
button is a signed POST that runs `Checkout::resume()`: the same lines, buyer, origin and discount as
a **new** payment whose `meta.resumed_from` points back (the provider's original checkout URL expires
within minutes). The consent is **fresh** — `now()` and the wording shown, only if the box was
ticked; nothing is copied from the abandoned row. A second press within an hour reuses the open
checkout instead of creating a third payment. A paid or emptied payment answers with a one-sentence
page instead. Your own URL may carry `{payment}`.

**Recovered revenue.** When a reminded payment is paid after all — itself, or through the restarted
checkout — `payments.recovered_at` is set on the reminded row. `abandoned_notified_at` is cleared as
before; `recovered_at` is what a report sums.

## Customer self-service

A buyer with no account can see their orders, download the invoice, cancel a subscription and put a
different card on file. There is no password: the way in is a signed, expiring link mailed to the
address on the order.

```
GET  /!/statamic-payments/konto/anmelden            ask for a link
POST /!/statamic-payments/konto/anmelden            …and send it
GET  /!/statamic-payments/konto/kuendigen           the § 312k cancellation button's destination
GET  /!/statamic-payments/konto/link/{payLink}      follow one (signed, expiring)
GET  /!/statamic-payments/konto/                    orders and running contracts
GET  /!/statamic-payments/konto/bestellung/{payOrder}
GET  /!/statamic-payments/konto/bestellung/{payOrder}/rechnung
GET  /!/statamic-payments/konto/abo/{paySubscription}/kuendigen    the confirmation page
POST /!/statamic-payments/konto/abo/{paySubscription}/kuendigen    „Jetzt kündigen"
POST /!/statamic-payments/konto/abo/{paySubscription}/zahlungsmittel
```

On by default, because § 312k BGB requires the cancellation button on the site where the contract
was concluded and an addon that ships the requirement switched off ships it to nobody. Everything
about it is under `statamic-payments.portal`.

**Link to it from your site.** The two URLs worth putting in a footer are
`route('statamic-payments.portal.request')` and, for the statutory button,
`route('statamic-payments.portal.cancel.entry')`.

### Logo, greeting, and what the portal offers

`portal.logo_url` (a web address or a path on this site), `portal.logo_alt` and `portal.greeting`
(plain text) dress the pages, per brand on the settings screen. `portal.self_cancel` (or
`portal_cancel` on a product) takes the cancel button out of the portal; the page then points to the
cancellation without login, which stays untouched. Pause and switch buttons appear where
`portal.allow_pause` / `pausable` and `portal.allow_switch` with `switch_to` allow them.

### Du or Sie

`anrede` (`STATAMIC_PAYMENTS_ANREDE`, also on the settings screen, per brand) sets how the German
texts address a buyer: `sie` (default, the wording this addon has always shipped) or `du`. It covers
everything a buyer reads: checkout refusals, the customer portal, withdrawal and cancellation pages,
the confirmation mails, reminders and dunning. Pick the one the rest of your site speaks; an account
area that switches from "du" to "Sie" halfway through reads like two shops.

The `du` lines live in `lang/de/du/<group>.php`, only the ones that differ; everything else comes from
the normal file. The words the statute prescribes ("Verträge hier kündigen", "jetzt kündigen",
"Vertrag widerrufen", "Widerruf bestätigen") contain no form of address and are the same in both.
English is not affected. A site with published translations overrides `du` lines the usual way, under
`lang/vendor/statamic-payments/de/du/`. In your own code, `Support\Anrede::trans($key)` is `__()` with
the shop's form of address.

### The link

Signed, encrypted, and good for thirty minutes. There is no token table: the payload rides inside
the URL, which means there is nothing to revoke against and the lifetime *is* the revocation story
— shorten it rather than reaching for a table.

Requesting one is public and unauthenticated by definition, so it is throttled twice (by address and
by origin), the response says the same sentence whatever happened, and it is held open to a floor so
the outcome cannot be read off a stopwatch either. An address that has bought nothing gets no link
and no hint that it got none. Following a link regenerates the session id, so a session somebody
else fixed does not become a way into a stranger's order history.

### Cancelling, and § 312k BGB

The statute prescribes a shape and the addon ships that shape: a button reading „Verträge hier
kündigen", a confirmation page naming the contract with „Jetzt kündigen" on it, and an immediate
confirmation in Textform carrying the date and the time. The confirmation is a **mail**, not a green
box on the page — a screen is gone on reload and proves nothing afterwards.

**Every one of those words is a translation key.** Not one of them is compiled into a PHP file:

```bash
php artisan vendor:publish --tag=statamic-payments-translations
```

The wording of a statutory button belongs in front of a lawyer, the statute has already been amended
once, and a site that needs a different phrase must not have to wait for a release of this addon.
What the code owns is the sequence; what `lang/*/portal.php` owns is the text. **None of this is
legal advice.**

The cancellation itself goes through `Subscriptions::cancel()`, which asks the provider first and
writes the provider's answer. A provider that will not answer — and a provider that accepts the call
while the agreement keeps running — both leave the row untouched, and the buyer is told plainly that
nothing happened and to try again. A screen that said "cancelled" on a local flag is how somebody
keeps being charged for a thing their account says they ended.

### The invoice

`statamic-payments` does not write invoices and must not have to be installed with something that
does, so the download comes through a seam. With no invoicing addon the order page shows the order
without a download button, which is also what an order with no invoice yet looks like.

`goldnead/statamic-invoices` is picked up automatically where it is installed — by shape rather than
by type, so that the PDF and delivery work happening in that package lands here without a change on
this side. A host with its own accounting system registers an answer directly:

```php
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\InvoiceDocument;
use Goldnead\StatamicPayments\Support\Invoices;

Invoices::extend(fn (Payment $payment) => new InvoiceDocument(
    number: 'RE2026-08-001',
    issuedAt: $payment->paid_at,
    contents: fn () => $pdfBytes,          // called only on the download route
    filename: 'RE2026-08-001.pdf',
    contentType: 'application/pdf',
));
```

Returning `null` is a normal answer. The document is served by this addon rather than linked into
another one, because the only thing that says the buyer may have it is the portal session this route
sits behind.

### Changing the payment method

Offered where the bound gateway implements `Contracts\MandateGateway`, and hidden where it does not
— the screen asks the gateway what it can do and never asks it by name, so a second provider is a
class and a binding rather than a change to the portal.

**On Mollie this charges the buyer.** There is no zero-amount authorisation and no hosted "update
your card" screen: a mandate comes from a payment made with `sequenceType: first` and from nothing
else. The amount is `portal.mandate_verification_cent` (one cent by default) and the buyer is shown
it above the button. No local row is written for that charge and it deliberately carries no webhook
URL — a paid payment with no local row reaches the fulfilment path as a phantom purchase and is
logged as an alarm about something that went exactly to plan.

### Multi-brand

With `goldnead/statamic-brand-context` in multi-brand mode, a link for one brand shows only that
brand's orders — and its subscriptions, and its invoices. The brand is sealed into the link next to
the address, so it travels with the link and never with the session.

`payments.brand_id` and `subscriptions.brand_id` are what make that possible; they are stamped from
the brand a row was created in, inherited from the parent row where a webhook creates one, and `0`
on the single-brand installs that are the great majority. In multi-brand mode a row on `0` belongs
to nobody and is shown to nobody. Fail-closed, on purpose.

A one-click follow-up charge and a new agreement are the exceptions to the inheritance, and the
reason is that both are a **sale**: they belong to whoever sells them, not to whoever sold the order
before. So each takes the `brand_id` of the catalogue entry being charged, and falls back on the
parent row's brand only where the catalogue names none. A mismatch between the two is logged as a
warning with both brands and the handle, and the charge goes through anyway — the buyer pressed the
order button, and a funnel that offers another brand's upsell is the operator's mistake to see, not
the buyer's to pay for. An `int` or a string of digits counts as a brand id; anything else is
inherited past with a warning of its own, rather than cast into whatever number PHP would make of
it. One rule, one implementation: `Brands::forCatalogueEntry()`.

For an agreement it matters more than for a charge. A follow-up stamped wrong is one line; an
agreement stamped wrong is every cycle, every invoice and its visibility in the portal, for as long
as it runs.

**A contributed catalogue entry only reaches this by returning `brand_id` from its resolver** — the
same passthrough that carries `interval` and `times`. `statamic-offers` does so from 1.11.2 (the
offer's own brand, not the product's underneath) and `statamic-products` from 1.6.1. On an older
version of either, a sale on such an entry inherits exactly as before and says so at `info`.

#### Rows that predate the column

The migration that adds `brand_id` **derives** the brand of existing rows rather than picking one.
Three routes, strongest first: a payment with an invoice takes the invoice's brand, an agreement
takes the brand of its first payment, and a cycle or follow-up charge takes the brand of the row it
belongs to. Applied until nothing more resolves, because each route feeds the next.

What none of them answers stays on `0` and is written to the log. `0` already means "belongs to no
brand" and is shown to nobody, and a reported gap is worth more than a quiet wrong answer. The
default brand is never written onto a row that could not be resolved.

```
php artisan payments:brand-backfill --dry-run
php artisan payments:brand-backfill
```

The same derivation as a repair pass, for installs that already migrated with the first version of
that backfill — which stamped the lowest brand id onto everything. It writes a row **only where a
derived source contradicts it**, leaves rows nothing can be derived for exactly as they are, and
counts both. Where `statamic-invoices` is installed, `php artisan invoices:brand-check` is the
measurement afterwards: it compares every invoice against the brand of its payment.

Nothing happens at all without `goldnead/statamic-brand-context`, or with multi-brand off. Then
every row is `0`, and `0` is right.

#### Agreements that predate the rule

From 1.24.2 a new agreement takes the brand of its catalogue entry. Ones that already existed kept
the brand of their first payment — the answer that fix overruled. This moves them:

```
php artisan payments:subscription-brand-backfill          # zeigt nur
php artisan payments:subscription-brand-backfill --apply  # schreibt
```

The dry run is the default and prints one row per deviation: agreement, product, brand today, brand
derived, reason. `--apply` writes each row under the brand it was read at, so a hand correction made
in the meantime wins and is reported rather than overwritten, and it logs one line per change.

An agreement whose catalogue entry cannot be resolved — the product is gone, a contributed resolver
failed, or the entry names something that is not a usable brand id — is **reported and left exactly
as it is**, and the command exits non-zero. It derives, it never guesses.

This is a sibling of `payments:brand-backfill` and not an option on it: that one derives an
agreement's brand from its first payment, which is the rule this one overrules.

## Running a subscription: pause, switch, remind

### Pausing and resuming

From the Control Panel (row actions *Pause* and *Resume* on the subscriptions screen) and, where
`portal.allow_pause` or `pausable: true` on the product allows it, from the customer portal. A
pause may carry a date to resume on; without one it lasts until somebody resumes it.

- **Stripe** pauses natively (`pause_collection` with `void`). **Mollie** has no pause: the running
  agreement is ended and a new one is started on resume, against the same mandate. On both, nothing
  is charged during the pause and nothing at the moment of resuming; the next charge falls on the
  old billing day (the 31st stays the 31st).
- Instalment plans, trials and agreements in dunning are not paused.
- `pause.access`: `period_end` (default, the paid period stays, then the access rests),
  `immediate`, or `keep`.
- A charge that settles during a pause is counted: a late direct debit on Mollie moves the resume
  date one period on; Stripe lifting the pause on its own is followed by the row.
- Every pause, resume and switch is claimed on the row before the provider is asked, so two
  requests at once reach the provider once, and a cancellation waits for a pause, resume or switch
  that is still talking to the provider. Schedule
  `Schedule::command('payments:resume-paused')->daily()->withoutOverlapping();` wherever
  subscriptions are paused: it resumes dated pauses and puts right rows a dead process left in a
  claim for more than ten minutes (it adopts an agreement a dead resume started, finishes or undoes
  a half pause, and logs an error for a half switch it cannot read back).

### Switching between products

Row action *Switch*, and in the portal with `portal.allow_switch`. The targets are the product's
`switch_to` list; without one, the Control Panel offers the recurring products of the same brand
(a catalogue entry **without** `brand_id` counts as every brand's and is offered to all of them;
give an entry a `brand_id` or give the product a `switch_to` list to narrow it),
rhythm and currency. An upgrade applies at once and the rest of the current period is charged as
its own payment (`meta.proration = true`); a downgrade applies from the next charge. Neither provider
prorates on its own side. A difference that later fails is marked in the agreement's history.

Changing a subscription needs the permission *Manage subscriptions* (`manage payment subscriptions`)
on top of access to the screen.

### Reminders

`payments:reminders` (`->dailyAt('09:00')->withoutOverlapping()`) sends, each switch off by default:
a mail `reminders.upcoming.days` before a charge, one `reminders.card_expiring.days` before the card
on file expires, and one when it has. Once per agreement and date. Days are counted in Statamic's
display time zone; the portal link in the mail works until the day it is about. A product with
`reminders: false` gets none. A running coupon is named with the amount actually charged.

### A purchase that replaces a subscription

`replaces: ['monthly']` on a product ends the buyer's running `monthly` agreement when the purchase
is paid. What was left of its period moves the new agreement's first charge back
(`replaces_credit`, on by default).

### Events

`SubscriptionPaused`, `SubscriptionResumed`, `SubscriptionPaymentUpcoming`,
`SubscriptionCardExpiring`, `SubscriptionCardExpired`, `SubscriptionAttemptFailed` (with the count),
`SubscriptionPlanCompleted`, `SubscriptionChanged`, `SubscriptionReplaced`, `CheckoutBlocked`.

## The checkout's door and the thank-you page

- **Block list, brake, captcha.** `protection.blocklist.*` (addresses, domains, IP ranges, editable
  on the settings screen), a brake per IP and per address (`protection.rate_limit`, 100 and 10 per
  10 minutes; a private address, i.e. an untrusted proxy, is not counted. **Behind Cloudflare set
  up TrustProxies**: without it every buyer arrives from one of Cloudflare's public edge addresses,
  which are counted, so many buyers share one brake), and an optional captcha
  (`turnstile` or `hcaptcha`; every checkout form then renders `{{ payments:captcha }}`). A refused
  checkout answers null and `Checkout::refusal()` holds a sentence for the page.
- **Expiring thank-you link.** `thanks.expires_minutes`: the buyer comes back through a signed
  link (valid `thanks.link_hours`), and the page is theirs for that many minutes from the first
  visit. `{{ payments:thanks }}` hands over `valid` (in time and paid), `paid` and `pending`.
- **Addresses of unfinished checkouts.** `abandoned.capture`: `consent` (default, only with
  `meta.reminder_consent = true` from the form), `always`, `never`.

## Configuration

| Key | Default | What happens when it is wrong |
|---|---|---|
| `products` | **none** | Nothing can be bought. An addon that shipped prices would be wrong about every site. |
| `currency` | `EUR` | Must match what your provider account accepts. |
| `provider` | `STATAMIC_PAYMENTS_PROVIDER`, `mollie` | Who takes new payments: `mollie` or `stripe`. |
| `return_url` | `/danke` | Where the buyer lands after paying. **Not** where fulfilment happens. |
| `rate_limit` | `60` | Per minute, per IP, on both webhook endpoints. |
| `stripe.key` | `STRIPE_KEY` | Empty, and the Stripe adapter refuses to talk rather than half-working. Unused on a Mollie-only site. |
| `stripe.webhook_secret` | `STRIPE_WEBHOOK_SECRET` | Empty, and the Stripe endpoint refuses every delivery. See Security. |
| `entitlements.enabled` | `false` | On, plus a `grants` key on a product, grants that entitlement to the buyer. |
| `methods` | `null` | A list of Mollie method ids restricts the hosted checkout; `null` lets Mollie decide. See below. |
| `abandoned.mail.enabled` | `false` | On, the addon mails the reminder itself. Consent first. |

## Payment methods

`methods` names which Mollie methods the hosted checkout offers — `['creditcard', 'paypal', 'ideal']`,
or `STATAMIC_PAYMENTS_METHODS=creditcard,paypal,ideal`. Nothing configured sends no `method` key and
Mollie shows what the account has switched on.

What matters is subscriptions and payment plans. Only some methods let the provider charge again
**without the buyer**; with the others the customer triggers every instalment by hand, which makes
them no method at all for a recurring agreement. The checkout therefore asks Mollie to remember the
buyer (`customerId`, `sequenceType: first`) only when at least one listed method can leave a mandate.

| Method (Mollie id) | Charged again automatically? | Note |
|---|---|---|
| Card (`creditcard`) | **yes** | card mandate |
| SEPA direct debit (`directdebit`) | **yes** | the mandate comes from a first payment via iDEAL, Bancontact, SOFORT, EPS, KBC/CBC, Belfius, Przelewy24 or Pay by Bank |
| PayPal (`paypal`) | **yes** | PayPal billing agreement |
| Apple Pay (`applepay`), Google Pay (`googlepay`) | **yes** | tokenised card payment; the follow-up runs on the card mandate |
| iDEAL, Bancontact, SOFORT, EPS, KBC, Belfius, Przelewy24, Pay by Bank | first payment only | leaves a SEPA mandate, is not charged itself again |
| Klarna, bank transfer, invoice/`billie`, `in3`, TWINT, paysafecard, gift cards, vouchers | **no** | the customer pays each instalment |

Sources: Mollie's recurring-payments guide, and the ablefy note in the suite register (K·18): automatic
charging works for card, SEPA, Google and Apple Pay; everything else the customer triggers per
instalment. `Support\PaymentMethods::RECURRING` and `::MANDATE_FIRST` are the two lists in code.

## Security

**Mollie's webhook has no signature, and does not need one.** Mollie posts a payment id; this
package reads nothing else from the request. The status is fetched from Mollie by that id, so the
worst a forged call can do is make the server ask about a payment that is not paid.

That is a stronger position than a shared secret, because it does not depend on the secret staying
secret. It is also the only design that survives someone replaying a genuine delivery.

**Stripe's webhook is signed, because Stripe's body decides things.** It carries an event type and a
refund amount, not just an id, so it is verified before it is parsed: HMAC-SHA256 over
`<timestamp>.<raw body>` under `STRIPE_WEBHOOK_SECRET`, compared with `hash_equals`, with a
five-minute tolerance so a captured body cannot be replayed for ever. A body that does not verify is
not read at all — no request goes out to Stripe for it.

Everything a signature does not cover still holds on both endpoints: the amount, the status and the
subscription id are fetched from the provider, never taken from the delivery. And because Stripe
redelivers until it gets a 2xx, the **event id itself is claimed** with a unique index before the
work runs — an insert, not a lookup, so two redeliveries milliseconds apart cannot both win it. A
delivery whose work throws releases the claim so Stripe retries.

**A delivery cannot cross providers.** Each provider has its own endpoint, and every lookup is
scoped to that provider's handle, so a Stripe event naming a Mollie payment finds nothing and
changes nothing.

Three consequences worth knowing:

- **Fulfilment runs once.** The claim is staked with a conditional `UPDATE`, before any listener
  runs, so two simultaneous deliveries cannot both win it. A read-then-write guard loses that race,
  and a redelivery arriving twice within milliseconds is exactly that race. The exception is a
  listener throwing, above.
- **An id this site never issued creates nothing** — even if it really is paid at Mollie. An id we
  did not issue is not evidence of an order here.
- **The endpoint answers identically for known and unknown ids**, and asks Mollie in both cases.
  Asking only about known ids would answer, in the response time, the question the flat `200`
  refuses: which payment ids this site has seen.
- **A payment nobody can match is logged, loudly.** The one way a real site loses money is a
  checkout dying between Mollie creating the payment and the id reaching the database. The buyer
  pays, the webhook matches nothing. This package sends its own row id along as metadata and
  recovers the payment from it; if even that fails, `Log::warning` says so instead of a silent
  `200`.

**The return URL proves nothing.** A buyer who closes the tab still paid; a buyer who reaches that
page has not necessarily paid. Only the webhook decides.

## What it stores

Provider and its id, product handle, amount and currency, status, buyer name and address, and the
timestamps for paid, fulfilled and failure-announced. A row is `initiated` until Mollie has
acknowledged it — deliberately not `open`, so a checkout that died mid-flight is not counted as an
order in flight. An address the buyer typed is never overwritten by the one on
their Mollie account — those are often different people.

`payment_items` carries one line per thing bought, with `offer` naming the offer it was sold through
where the caller said (`PaymentDetails` key `offer_handles`, product handle → offer handle) or the
catalogue entry carried it; otherwise `null`. `payment_communications` is the communication log
above: payment, brand, channel, kind, recipient, subject, status, reference, `meta`, `happened_at`.
`payments.recovered_at` marks a reminded checkout that was paid after all.

Declarations under § 356a and § 312k that were begun and never confirmed are deleted by
`payments:prune-legal-drafts` after seven days (`--days`, `--dry-run`); confirmed ones never are.
Like the sweep, it is not scheduled for you:

```php
// routes/console.php
Schedule::command('payments:prune-legal-drafts')->daily()->withoutOverlapping();
```

## Multi-site

Payments are not site-scoped. A payment is a transaction, not content.

## Support

Only the latest version is supported. <https://github.com/goldnead/statamic-payments/issues>

## Changelog · License

[CHANGELOG.md](CHANGELOG.md) · [LICENSE.md](LICENSE.md)
