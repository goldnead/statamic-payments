# Changelog

## Unreleased

### Fixed

- A payment plan that was paid off still ended on the date of its last instalment. Access that the product gives without an end is open-ended again once every instalment is paid; a window the product sets itself stays. Rows dated before this release are not changed.
- A debit that settles after the subscription was cancelled now keeps its period: counted, and the access runs one interval from the day the money arrived. The subscription stays cancelled.
- A refund retried after an unanswered request carries the same idempotency key, and Mollie now receives one. At Stripe a repeated key can replay a stored error for up to 24 hours (unverified for this endpoint); nothing is refunded twice, the retry waits.
- A refund started in the Mollie dashboard is noted while it is under way. A refund that arrives together with a chargeback is booked. A second partial chargeback raises the recorded amount.

## 1.37.2 — 2026-12-25

### Fixed

- `EntitlementRenewed` is sent once the renewal is committed. Before, it went out while the transaction was still open: a queued listener could read the old end date, and a renewal that was rolled back and tried again was announced each time. A listener that fails is reported and no longer undoes the renewal.
- Insights: a metric that joins the items of a payment, such as the shipping revenue of statamic-storefront, failed with an ambiguous column `meta` since 1.37.0.

### Upgrading

- No migration, no new config key.

## 1.37.1 — 2026-12-24

Security release for sites on 1.33 to 1.37. It contains only the fix that 1.32.1 brought to 1.32.

### Security

- One-click offers: the order link is now signed, names payment and product itself, expires after 60 minutes and works only in the browser session that started the checkout. A payment number alone no longer reaches a stored card.
- Two browsers that name the same buyer and basket no longer share one open payment.

### Upgrading

- No migration, no new config key.
- A template that builds the form itself must post to `{{ action }}` of `{{ payments:offer }}`. Posting `payment` and `product` to the bare route is refused.
- A buyer who is at the provider while you update is not shown the one-click offer afterwards. The order itself is not affected.
- If your code starts a checkout without `replaces`, a buyer who logs in between two clicks gets a second open checkout, because the login changes the session. Pass the cart's unpaid payments as `replaces` to lead them back to the first one.

## 1.37.0 — 2026-12-23

### Added

- A host's own Mollie adapter, registered under its own handle with `Gateways::register()` for accounts that are not this site's (Mollie Connect), can refund: `RefundRequests::enabled()` accepts its payments, and a failed refund on such an account is noticed. Before, both only worked for the handle `mollie`.
- `meta.sold_by` on a payment names somebody else as the seller. Such a payment is left out of the revenue figures, and its buyer is not sent to LeadHub.

### Fixed

- A database error while the provider was being asked about a payment was answered like an unknown payment, with a 200. The provider stopped calling, and the news was lost. It is answered with a 500 now, and the provider calls again.

### Upgrading

- No migration, no new config key.

## 1.36.1 — 2026-12-23

### Fixed

- Control Panel, subscriptions: the difference charged for a switch is listed among the payments of its subscription, also when the switch was finished by the sweep or released to the old product. Before, that money was not shown anywhere on the subscription.

### Upgrading

- No migration, no new config key.

## 1.36.0 — 2026-12-23

### Added

- `Checkout::close($payment)` ends an open checkout its buyer came back from and frees the stock it reserved. The provider is asked first: a checkout that was paid meanwhile is fulfilled instead. Stripe closes any open checkout, Mollie only some payment methods. A gateway of your own can implement `ClosesCheckout`.
- `Checkout::start(..., replaces: $payments)` takes what the same cart started earlier and has not paid. These checkouts are closed before a new payment starts. If one was paid meanwhile, the start is refused, so nobody pays twice. If the provider keeps one open, the same order leads back to it, however often it is sent. While a direct debit is still settling at Stripe, the same goods cannot be ordered again; the buyer is told that the first payment is still open. A checkout closed this way fires `PaymentFailed`, like one that expires. So does one the provider never answered: after a few minutes it ends, and the provider is asked anew.

### Fixed

- Stripe: a full refund that reached the site before the order was fulfilled and then failed at Stripe left the buyer without the order. The money stayed with the shop, but nothing was delivered. The event about the failed refund now fulfils the payment. If Stripe cannot confirm it, the event is left for redelivery.
- Stripe: a refund event that could not be handled gives its claim back, so the redelivery and the Resend button work. A refund that cannot be read, or that has an unknown status, is left for redelivery. Before, it was dropped.
- A full refund that fails after delivery leaves the access withdrawn, as before, but now says so in the log. Restoring it is a human decision.
- A second refund announced while a failed one still filled the payment was booked with too little, down to zero. The missing part is booked as soon as the first one is reversed.
- A refund or chargeback booked while an order was being fulfilled could leave the access open for good. The check and the grant now share one transaction that holds the payment row.
- A paid cycle whose access could not be renewed was only logged. It now stays on the payment as `meta.renewal_pending`, and `payments:agreement-catch-up` renews it. A cycle is claimed, counted and noted in one transaction.
- A renewal no longer uses the date of the cycle just paid as its end. If the provider names no new date, nothing is renewed and the note stays.
- The end of a payment plan (`SubscriptionEnded`, `SubscriptionPlanCompleted`) is announced once, also when two runs finish the same plan. A plan the provider already reports as completed still announces it.
- A failed follow-up charge no longer inherits `agreement_pending` and `renewal_pending` from the first payment.

### Upgrading

- No migration, no new config key. `renewal_pending`, `agreement_pending` and `order_fingerprint` are reserved metadata keys.
- With statamic-entitlements, Composer now asks for 1.8.4 or later: update both together. Access is now granted inside a transaction, and older versions send `EntitlementGranted` before it is committed. A job queued by a listener could then miss the grant.
- Schedule `payments:agreement-catch-up`. Nothing does it for you: without it an open renewal stays open, paid and without the access. See "Catching up what stayed open" in the README, also for the last instalment of a plan.

## 1.35.1 — 2026-12-22

### Fixed

- Stripe: a site whose payment numbers start again (a database set up anew on the same Stripe account) could send a buyer to an old checkout, already paid, within 24 hours of an identical order. The `Idempotency-Key` is now random per payment and kept with the request.

### Upgrading

- No migration, no new config key.

## 1.35.0 — 2026-12-22

### Added

- `STATAMIC_PAYMENTS_PROVIDER=stripe` makes Stripe the provider for new payments. No service provider code is needed any more. The default stays `mollie`. An unknown value throws instead of falling back. A `PaymentGateway` binding of the site's own still wins.
- `Checkout::start()` accepts a trailing `$cancelUrl`: where a buyer lands who turns back at Mollie or Stripe without paying. Addresses off this site are ignored. Without it, nothing changes.
- Stripe's payment page is prefilled with the email address from the checkout.

### Fixed

- On a site that switched to Stripe, the Mollie webhook asked Stripe about Mollie payments, so renewals and refunds on older Mollie orders were not booked. It now asks Mollie.
- Stripe: two identical orders sent at the same moment could open two payable checkouts for one payment. The same could happen when Stripe's first answer got lost. The first request is now kept on the payment until Stripe has answered (`meta.provider_request`) and sent again unchanged under the same `Idempotency-Key`.
- Return addresses must be `http` or `https`.

### Upgrading

- No migration. New optional config key `provider`. When switching to Stripe, keep `MOLLIE_KEY` set for existing orders.

## 1.34.0 — 2026-12-20

### Added

- Bind `Goldnead\StatamicPayments\Contracts\HoldsStock` to reserve physical products during checkout. A refused hold rolls back checkout. Failed payments and expired holds release stock. Resume can reuse a recent open checkout created directly from the same reminder. A new checkout releases holds across the entire resume tree and reserves stock in one transaction.
- Recurring charges reserve physical items from the current catalogue and commit them during fulfilment. If reservation or booking fails with `false`, the paid cycle still counts towards the existing subscription. The payment carries `meta.stock_unavailable` and emits `StockUnavailableAfterPayment`. Hold shipment for review.
- A payment received after release sets `meta.stock_unavailable` and dispatches `StockUnavailableAfterPayment` before `PaymentPaid`. Check this flag before shipping.
- Webhook Manager exposes `payment.stock_status` and the `payments.stock_unavailable` trigger. Unavailable orders cannot start or replace agreements.
- `PaymentRefunded` and `RefundReversed` carry the optional `refundId` (the primary key of `payment_refunds`).
- Checkout records `price_bound: true` on payment items for fixed-price products.

### Changed

- Checkout, resumed orders, one-click purchases and subscriptions protect fixed-price goods, single offers referencing them and bundles containing them from vouchers. Trial pricing applies only to the primary item. Ineffective vouchers leave no discount code. Vouchers are capped at the eligible subtotal. A fixed-price plan keeps its full price on subsequent charges.
- Reservations use product or variant handles across offers. Checkout creation errors leave stock reserved. A failed release no longer interrupts the sweep or reminders.
- On a trial subscription with extras, the full difference between regular and trial prices now belongs to the subscription line. Extras retain their prices. The order total stays the same, but line amounts and tax allocation across different rates can change.

### Fixed

- A checkout response arriving after a paid webhook preserves the payment status and stock warning.

### Upgrading

- Merchants who set a trial price on a `price_bound` subscription are responsible for that price. The agreed trial price applies to the primary item even when vouchers are blocked.
- Shipping fingerprints now include physical handles and price protection. Finish open shipping checkouts before upgrading from 1.33.0. Resuming an old quote returns `shipping_changed`, and restarting can create another provider payment.
- Allow the new nullable `payment.stock_status` field in strict webhook schemas, including installations without stock tracking. The metadata keys `stock_unavailable` and `stock_event_pending` are reserved.
- Stock booking and the fulfilment claim share a transaction. An exception rolls both back for webhook redelivery. Keep listeners idempotent. If the sweep or a new resume releases stock before a retry succeeds, the payment is recorded with `meta.stock_unavailable`. Stop shipment and review the order for a refund.
- Run migrations for the nullable `payments.stock_status` column. Stock tracking is optional. Implement atomic holds and idempotent releases and commits on the same database connection. Return `false` from `commit(Payment $payment): bool` for an unavailable hold, and `true` for a successful or previously completed sale.
- Schedule `payments:sweep-abandoned` regularly even with reminders disabled. It releases unfulfilled holds after `stock.hold_days` (default 3), including outstanding holds after refunds or chargebacks. An unpaid `initiated` payment without a saved checkout URL expires sooner once it is older than `stock.orphan_minutes` (default 30). Both limits count from payment creation.
- Set `price_bound: true` on catalogue entries that must keep their full price. Existing agreements are unchanged.

## 1.33.0 — 2026-12-20

### Added

- Checkout accepts a separate `shipping_address` in `PaymentDetails`. Supply `name` or `company`, `line1`, optional `line2`, `postal_code`, `city` and a two-letter `country`. The address stays in `meta.shipping_address` alongside the billing address. Both appear in the Control Panel and customer portal. Mollie receives `shippingAddress` and Stripe receives `payment_intent_data.shipping`, including when collecting a mandate.
- `Checkout::start()` and `Subscriptions::start()` accept a trailing `Support\Shipping` quote from the shop (method, label, amount in cents, `requiresAddress`). Even free collection gets its own `PaymentItem` with `kind=shipping` and quantity one. Stripe and Mollie charge the discounted basket plus shipping once. Shipping receives no discount and grants no access. Set `requiresAddress` to false for collection to discard the delivery address.
- `WithdrawalConfirmed` carries the confirmed withdrawal and the matched payment, which can be null. If a listener throws, repeating confirmation retries the event without resending either email.
- The Control Panel payment detail page lets staff refund individual quantities, including shipping, on paid Stripe and Mollie orders. `RefundLines` calculates the remaining amounts after discounts and earlier refunds. Staff review the total and confirm within ten minutes. `RefundRequests` checks the provider's refund history before submitting and blocks further submissions while a refund is pending.
- `Refunds::record()` accepts an optional fourth argument, `$lines`. Each entry in `payment_refunds.lines` and `PaymentRefunded::$lines` gives the `payment_item_id`, `quantity` and `amount_cent`. Refunds made in the provider dashboard have no allocation (`null`), so the CP cannot offer further line refunds on that payment.

### Changed

- Products marked `type: physical`, including those in bundles, require a shipping quote. Checkout checks their availability against the delivery country when present. One-click follow-ups refuse physical goods. Resuming checkout keeps the address and quote but refuses a changed basket or price.
- `Withdrawals` now counts `withdrawal.days` from the receipt date supplied by `Contracts\GoodsReceipt::receivedAt(Payment $payment)`. Bind the contract in the container to supply that date. For goods and mixed baskets without a receipt date the merchant sees no deadline hint. The consent hint (`right_expired_hint`) now requires an entirely digital order.
- Refunds are booked when Stripe reports `succeeded` or Mollie reports `refunded`. If the provider later reports a booked refund as failed or cancelled, `Refunds` adjusts the refunded total and dispatches `RefundReversed` with the payment, reference, amount in cents and any line allocation.

### Fixed

- `Checkout::resume()` preserves `meta.subscription_intent` on instalment offers so paying the resumed checkout schedules the remaining charges. It refuses to resume if mandate collection is unavailable or the original schedule has changed.
- When a full Stripe refund arrives before fulfilment, the later payment notification records the payment without granting access or triggering invoice listeners.

### Upgrading

- Run `php artisan migrate` for `2026_12_20_140000_add_payment_refund_lines.php`, `2026_12_20_150000_add_withdrawal_event_pending.php` and `2026_12_20_160000_track_refund_delivery_and_reversal.php`. No new config key.
- Add `refund.updated` and `refund.failed` to your Stripe webhook so pending refunds can settle and failed requests can be released.
- Grant `refund payments` to staff who may issue refunds in the CP. On multi-brand sites the active brand must own the payment.
- The `shipping:` prefix is now reserved for shipping lines. Rename any product handles that use it.

## 1.32.1 — 2026-12-23

Security release for sites on 1.32. It contains only this fix.

### Security

- One-click offers: the order link is now signed, names payment and product itself, expires after 60 minutes and works only in the browser session that started the checkout. A payment number alone no longer reaches a stored card.
- Two browsers that name the same buyer and basket no longer share one open payment.

### Upgrading

- No migration, no new config key.
- A template that builds the form itself must post to `{{ action }}` of `{{ payments:offer }}`. Posting `payment` and `product` to the bare route is refused.

## 1.32.0 — 2026-11-18

### Added

- `payments:agreement-catch-up` (`--dry-run` lists without acting): redoes the subscription step (count a cycle, create a new agreement, end a replaced one) of payments that carry `meta.agreement_pending` after a partial failure. Run it from your scheduler or by hand. No migration, no new config key.

### Changed

- Subscription replacement: the credit of a purchase that ends an older agreement is now kept on the payment at the first run, in `meta.replacement_credit` (`cent`, `days`, `from`), and only where there is something to replace. A catch-up after a partial failure (`payments:agreement-catch-up`) reuses that value instead of recalculating it, so the new agreement's first charge and the `SubscriptionReplaced` credit stay the ones of the first run. Payments without a replacement are unchanged. No migration, no new config key.

### Fixed

- A rejected API key (401 or 403) is no longer read as an unknown payment. `MollieGateway::fetch()` and every Stripe call now throw `ProviderUnavailable` and log an error naming the key setting; the webhook answers 503 and the provider keeps redelivering until the key is fixed. Before, the webhook answered 200 and, after a key rotation, nobody was fulfilled, with a warning as the only trace. For Stripe calls outside the webhook a rejected key now counts as transient in `Transport::isTransient()` (the row stays claimed and the next run asks again). No migration, no new config key.
- **Monitoring:** on top of the error per call, a rejected key writes one `Log::critical` per provider and hour („Stripe rejects the API key; no payment from Stripe is fulfilled until STRIPE_KEY is fixed", same for Mollie), claimed through `Cache::add`. Point your log alerting (Sentry, Bugsink, a log watcher) at `critical` to hear about a rotated key within the hour. Needs a shared cache store across workers for the once-per-hour limit to hold.
- Fulfilment: a failure after the fulfilment claim but before `PaymentPaid` (a save of the buyer's email, name, country or card, or the abandonment cleanup) now gives the claim back and reaches the caller, so the provider redelivers. Before, the claim stayed staked, every redelivery saw it as taken, and the payment stayed paid without `PaymentPaid` for good. No migration, no new config key.
- Mollie: refunds are now recorded. Before, nothing read them: `refunded_cent` stayed 0, `PaymentRefunded` never fired, `WithdrawOnRefund` never ran and a fully refunded buyer kept access. Mollie calls the payment's webhook when a refund turns `processing`, `refunded` or `failed`; when `amountRefunded` is above zero the gateway now reads `GET /v2/payments/{id}/refunds` and books every refund in status `refunded` under its own id through `Refunds::record()` (once per id). **A refund is booked only once Mollie reports it `refunded`, not when it is started**: `processing` can still turn `failed`, `queued` and `pending` can still be cancelled, and `failed` and `canceled` are never booked. Refunds are noted after fulfilment, so a full refund seen on the first successful delivery withdraws the access it just granted. New `RemotePayment::$refunds`. No migration, no new config key.
- Refunds: when a `PaymentRefunded` listener throws (withdrawing access, a mail), `Refunds::record()` now rolls back this refund's booking and claim and rethrows, so the provider redelivers and the refund is booked and announced again. Before, claim and booking stayed, every redelivery saw the refund as known, and the event never fired again: money back, access open. An earlier refund on the same payment is kept. For this to reach the rollback, `EntitlementsBridge::revokeFor()` now rethrows the first failure after logging it and after trying every other grant (it used to swallow it); this also lets `Chargebacks::record()` roll back and retry a failed withdrawal. No migration, no new config key.
- Stripe subscriptions: when `invoice.paid` wins the fulfilment claim before the checkout session, the buyer's name from the session is now still taken over into an empty `Payment::name`. Before, the second delivery returned at the taken claim and the name was lost for good. A name already set is never overwritten; no second `PaymentPaid`. No migration, no new config key.

### Upgrading

- No migration, no new config key. Behaviour changes to know: a rejected Stripe or Mollie key now answers the webhook with 503 (the provider redelivers) and writes one `Log::critical` per provider and hour; Mollie refunds are now booked; a throwing `PaymentRefunded` listener rolls the refund back so the provider redelivers.

## 1.31.2 — 2026-11-17

### Fixed

- Stripe: the buyer's name from the checkout (`customer_details.name`) is now taken over into `Payment::name`, also in funnel mode `billing=minimal`, so invoices carry it. A name the funnel set wins; an empty Stripe name overwrites nothing. No migration, no new config key.

## 1.31.1 — 2026-11-16

### Changed

- The package download no longer contains `art/` and `MARKETPLACE.md` (`export-ignore`). No code change, no migration, no new config key.

## 1.31.0 — 2026-10-17

### Changed

- Settings: the addon now declares `settingsNavParent()` (`[section, name]` of its own Control Panel navigation entry). With statamic-brand-context 1.16 or newer its settings show as the sub-item "Einstellungen" under that entry; addons without a navigation of their own share one "Addon-Suite" page under Settings. Older brand-context versions ignore the method and keep the previous layout.

### Upgrading

- No migration, no new config key.

## 1.30.0 — 2026-10-17

### Fixed

- A Mollie webhook no longer answers 200 when Mollie itself cannot be asked (network error,
  timeout, 5xx, 429, 408). `MollieGateway::fetch()` now throws `ProviderUnavailable` for those,
  and the webhook endpoint answers 503. Mollie redelivers on anything but a 200 (10 calls over
  26 hours, https://docs.mollie.com/reference/webhooks); the 200 used to end that, and the buyer
  had paid for an order that was never fulfilled. A 404 stays an answer.
- A double click on „buy" no longer creates two payments. `Checkout::start()` gives a repeated
  start of the same basket by the same buyer (same address, products, quantities, discount,
  return URL, methods) the open payment of the last ten minutes back, with the same checkout
  URL. The claim is a unique index on the new `payments.checkout_key` (works on SQLite, where
  `lockForUpdate()` does nothing), and two requests in flight at once end up on one row.
  Every provider create call also carries an `idempotencyKey` (Mollie: `Idempotency-Key`
  header), so a retry after a lost answer gets the first payment back.

### Upgrade

- Run `php artisan migrate` (adds `payments.checkout_key`, nullable, unique).
- A custom `PaymentGateway` now receives `idempotencyKey` in the `createPayment()` payload.
  Drop it or send it as your provider's idempotency header; do not pass it on in a request body.

## 1.29.4 — 2026-10-11

### Changed

- References to the consent for immediate delivery of digital content now cite § 356 Abs. 6 BGB
  (Abs. 5 covers services): CP section label, merchant hint on a withdrawal, comments and docs.
  No behaviour change.

## 1.29.3 — 2026-10-06

### Fixed

- The Suite licence notice no longer appears inside a framed control panel (an add-on's
  overlay, a live preview). There it covered the frame's own controls, for example Inline
  Edit's Save button. It still appears in the control panel itself.

## 1.29.2 — 2026-09-26

### Fixed

- A cancelled agreement whose paid term still runs no longer reads „Beendet am <day it was
  cancelled>" next to „Bezahlt bis <end of term>". The portal says „Gekündigt · Läuft bis
  <end of term>" while the term runs and „Beendet am <end of term>" afterwards. New
  `Subscription::endsAt()` (end of the paid term where it lies after the stop, else the stop) and
  `Portal\Display::ending($subscription, standalone: false)`; `standalone: true` gives the
  sentence on its own line („Gekündigt, läuft bis 26.09.2027") for an app.

### Added

- `Cancellations::cancel($subscription, ?$email, array $copies = [])`: further addresses get the
  same confirmation as a mail of their own (a team's billing address), each once, never the
  recipient again, logged with `meta.copy`. A copy that fails changes nothing else;
  `CancellationOutcome::$copiedTo` lists the addresses reached.

## 1.29.1 — 2026-09-26

### Changed

- The cancellation sequence (provider first, confirmation in Textform `CancellationConfirmed`,
  entry in the payment's log) is one public call now:
  `app(Support\Cancellations::class)->cancel(Subscription $subscription, ?string $email = null): Support\CancellationOutcome`.
  The portal's `CancellationController` uses it; an app API ending the same agreement can too,
  without rebuilding the three steps. Who may cancel stays the caller's decision. The outcome
  carries `status` (`cancelled`, `already_ended`, `busy`, `failed`), `cancelled()`, `moment`,
  `until`, `confirmationSent`, `name`, `email`. No behaviour change in the portal.

## 1.29.0 — 2026-09-25

### Added

- `anrede` setting (`sie` | `du`, env `STATAMIC_PAYMENTS_ANREDE`, on the settings screen per brand):
  how the German buyer-facing texts address the buyer. Portal, checkout refusals, withdrawal and
  cancellation pages, their mails, reminders and dunning all follow it. `du` lines ship in
  `lang/de/du/`. Finding from ChoirLive: account and team pages said "du", the portal after cancelling
  said "Ihr Vertrag".

### Changed

- Settings screen descriptions (Control Panel) now say "du" like the rest of this addon's CP texts.

### Upgrading

- Default is `sie`: nothing a buyer reads changes until you pick `du`. No migration.

## 1.28.0 — 2026-09-25

Findings from the ChoirLive end-to-end check.

### Upgrading

- New config key `display_timezone` (`STATAMIC_PAYMENTS_DISPLAY_TIMEZONE`), also on the settings
  screen per brand. Null keeps today's behaviour for most sites: it falls back to `legal.timezone`,
  then `statamic.system.display_timezone`, then `app.timezone`. No migration. **Do not change
  `app.timezone` to fix a displayed time**: stored timestamps carry no zone and would all shift.
- Portal texts: new keys `cancel_paid_until`, `cancel_effect_until`, `cancelled_until`,
  `mail_cancelled_until`; `cancel_effect` and `mail_cancelled_body` no longer say "immediately".
  Sites with overridden translations should review them.

### Fixed

- **Control Panel, buyer column:** a purchase `for` an Eloquent user without a morph alias
  (`App\Models\User`) read "App\ Models\ User Lara Muster". It now reads "User Lara Muster", and a
  purchase for the buyer themselves shows no second name at all (list, subscription list, detail).
- **Cancellation page:** "Beginn" showed `starts_at`, the day the provider's rhythm starts (for an
  annual plan one year after the purchase). It now shows when the contract began. "Nächste
  Abbuchung" is replaced by "Bezahlt bis".
- **Cancellation wording:** "Die Kündigung wirkt sofort" contradicted the checkout (end of the paid
  term). Page, confirmation screen and confirmation mail now say: no further charge, the contract
  ends when the paid period runs out on <date>. Matches what `closeFor()` does with the access.
- **Times in the shop's zone:** the cancellation screen and mail, order pages, pause and switch
  notes and the § 312k/§ 356a receipts formatted in `app.timezone`, so a UTC server wrote
  "19:07 Uhr" for 21:07 in Berlin. All go through `LocalTime` now; storage stays UTC.

- **Subscription line name:** "ChoirLive Chortarif (jährlich) — jährlich" named the rhythm twice.
  A product name that already contains the rhythm word gets no suffix (`Subscriptions::lineLabel()`,
  whole word only: "halbjährlich" is not "jährlich"). This is the name the invoice line carries.

### Documented

- The portal needs no confirmed user account: the link goes to the address on the order and
  following it proves the address. A buyer who never confirmed the site's account mail can still
  see orders and cancel (test `PortalWithoutConfirmedAccountTest`).

## 1.27.0 — 2026-09-25

### Upgrading

- No migration, no new permission, no new config key. Payments without `for` behave as before,
  except that a refund, chargeback, pause or end now touches only the grants of that purchase.
- A caller that put `entitlement_subject` into `meta` itself (statamic-teams until its next
  release) now gets an `InvalidArgumentException`; pass `for` instead.
- A subclass of `EntitlementsBridge` that overrides `grantSlug()`, `grantLine()` or `extendFor()`
  must widen `string $subject` to `mixed $subject`: the subject is now resolved before it gets there.

### Added

- **Buying for someone else (a team): `$details['for']`.** A saved Eloquent model, a Statamic user
  or a `SubjectReference`, checked at the till (resolvable type, existing record; otherwise the
  address, with a warning). Stored as `meta.entitlement_subject = {type, id}`, which is now a
  reserved key: passing it inside `meta` throws. The entitlements bridge then grants, renews,
  pauses, closes and revokes for that subject instead of the buyer's address.
- **Refund, chargeback, pause and end touch only this purchase's grants**: `source =
  statamic-payments` and `source_ref` among the payment's and its subscription's provider ids
  (current, previous, first payment). Before, a refund revoked every grant of the buyer on that
  product, including a second purchase and one made by hand.
- **A renewal extends this subscription's own grant** instead of calling entitlements' `renew()`,
  which took any grant of the subject and could push a grant made by hand (or another
  subscription's) forward. Never shortens, fires `EntitlementRenewed`, grants only when the
  subscription has no grant of its own. Same for a pause in `keep` mode.
- A price change that restarts the agreement at the provider remembers the old provider id, so its
  grants and late cycles are still found.
- **A subscription keeps billing and subject data of its first payment**: an allow-list
  (`entitlement_subject`, `team_id`, `team_uuid`, `paid_by`, `company`, `address`,
  `address_fields`, `vat_id`), extendable with `Subscriptions::inheritMeta(...)`. Cycles, follow-up
  offers and resumed checkouts keep the subject too. Agreements created before this release find
  the subject on their first payment.
- **Team billing address for the invoice.** A `meta.address` in the fields statamic-teams writes
  (`company`, `name`, `line1`, `line2`, `postal_code`, `city`, `country`; one of them is enough)
  becomes the text statamic-invoices prints; `meta.company` is filled from it when not set, the
  fields stay under `meta.address_fields`. An address given as text, or with fields of its own
  (`street`, …), is kept as it was.
- **Control Panel:** payments and subscriptions show "Bought for: Team …" in the listing and the
  detail; names are loaded once per page. The search finds a payment or subscription by the team's
  name. The payment detail shows the company when it differs from the name.

## 1.26.0 — 2026-09-24

### Upgrading

- No migration, no new permission.
- **With statamic-webhook-manager 2.10 the payment and subscription moments appear there as
  triggers.** Nothing to do if you want that. To switch it off, set
  `statamic-payments.webhook_manager.enabled` to `false` (env `STATAMIC_PAYMENTS_WEBHOOK_MANAGER`).
  Without the webhook manager nothing changes.

### Added

- **Webhook Manager triggers.** With `goldnead/statamic-webhook-manager` installed, the twenty
  payment and subscription moments appear there as triggers under the automations handles
  (`payments.paid` … `payments.subscription_ended`), labelled in German and English. Each body is a
  chosen list of fields, never a model: no card data, no mandate, no provider responses, no
  thank-you or portal token, the IP only as its /24 or /48 network. Every body carries `event`,
  `occurred_at`, `brand` (`id`, `handle`), `subject_type` and `subject_id`; the full list per
  trigger is in the README. Delivered in the brand of the row, so a provider webhook or the
  reminder command reaches the right brand's hooks. `SubscriptionCycleFailed` and
  `PaymentCommunicationLogged` are not offered, as in automations.
- Every body carries `event_id` (`sha1` of handle and what makes the moment unique: the object,
  its own time or reference), the same when the same moment is told twice, so receivers can drop
  duplicates. `occurred_at` and the manager's event time are the moment's own time (`paid_at`,
  `refunded_at`, `ended_at` …), not the time of sending.
- Handed over after the surrounding database transaction commits, never after a rollback (the
  dunning run ends a subscription inside one).
- A row naming a brand that cannot be set is not delivered at all (logged), instead of going out
  through the current brand's hooks.
- The README says it plainly: order between triggers is not guaranteed; sort by `occurred_at`,
  deduplicate by `event_id`.
- Config `webhook_manager.enabled` (`STATAMIC_PAYMENTS_WEBHOOK_MANAGER`, default on).
- The coupling is optional: composer `suggest`, the manager's classes are checked by name before
  anything that implements its interface is loaded, and registration retries at the end of the
  booted queue. A new test boots the addon in its own process with the manager and brand-context
  hidden from the autoloader.

## 1.25.0 — 2026-09-23

### Upgrading: read this first

- **New permission `manage payment subscriptions` ("Abos verwalten").** Pausing, resuming,
  switching **and cancelling** a subscription in the Control Panel now need it on top of
  `access subscriptions utility`. Roles that could cancel until now lose the action silently:
  the menu entry is simply gone. Add the permission to every role that should keep it. Super
  users are not affected.
- **`php artisan migrate`**, one additive migration: `subscriptions.paused_at`, `resumes_at`,
  `card_expires_at`, `card_checked_at`, and the table `payment_subscription_notices`.
- **`abandoned.capture` defaults to `consent`.** Sites with `abandoned.enabled` on get abandoned
  checkouts announced only where the form passes `meta.reminder_consent = true`; `always` restores
  the old behaviour.
- **The checkout brake is on by default**: 100 checkouts per IP address and 10 per email address
  within 10 minutes (`protection.rate_limit`), editable on the settings screen.
- **Behind Cloudflare or another proxy, set up TrustProxies.** Without it every checkout comes
  from the proxy's address. A private one is skipped by the checkout brake; Cloudflare's public
  edge addresses are not, and many buyers share a few of them.
- **Schedule the new commands**, each with `->withoutOverlapping()`:
  `payments:resume-paused` (`->daily()`) wherever subscriptions can be paused; it also puts right
  rows a dead process left in `pausing`, `resuming`, `switching` or `cancelling`. And
  `payments:reminders` (for example `->dailyAt('09:00')`) once you switch reminders on.
- **Published views:** if you ran `vendor:publish --tag=statamic-payments-views` before, publish
  again with `--force` (or merge by hand). The portal (`layout`, `orders`, `cancel`), the abandoned
  checkout's resume page and the new pause, switch, reminder and expired-link views changed or are
  new; an old copy hides the new portal actions.
- Coupons on later charges, the second country check and the setup-fee line need
  statamic-offers 1.12. Against an older statamic-offers nothing of this applies.

### Added: pause and resume a subscription (P1)

New status `paused`, next to `suspended` (which stays the provider's word for failed charges).
From the Control Panel as row actions *Pausieren* (optional resume date) and *Fortsetzen*, and from
the customer portal where `portal.allow_pause` or the product's `pausable` allows it. Stripe pauses
natively (`pause_collection`, invoices voided); Mollie has no pause, so the running agreement is
ended and a new one is started on resume, against the same mandate. On both nothing is charged
during the pause or at the moment of resuming; the next charge falls on the old billing day.
Payment plans, trials and agreements in dunning are not paused. `pause.access` decides the access
during a pause: `period_end` (default), `immediate` or `keep`. A pause with a date is resumed by
`payments:resume-paused` (schedule it daily). A paused agreement can still be cancelled; `refresh()`
leaves it alone and now also clears a stale `ended_at` once the provider runs an agreement again.

- The first charge after a pause is counted from the original day: the 31st stays the 31st.
- Money during a pause is counted. Stripe lifting a pause on its own is followed when its charge
  arrives or on a refresh; a late direct debit on the agreement a Mollie pause ended is counted
  and moves the resume date one period on. Charges on an agreement id the row had before (after a
  resume or switch) find their row (`meta.previous_provider_ids`). A late debit during a pause
  does not write a second, open-ended access: `grantFor()` skips payments that are cycles of a
  known agreement, and their access follows `renewFor()`.

### Added: switch between products with pro-rata difference (P2)

Row action *Wechseln* and, where `portal.allow_switch` is on, a portal page offering what the
product lists under `switch_to`. Between recurring products with the same rhythm and currency.
Upgrade: at once, the difference for the rest of the period charged as its own payment
(`meta.proration = true`, `meta.subscription_change`), then the new amount from the next charge.
Downgrade: from the next charge, nothing charged or refunded. Neither provider prorates on its own
side (`proration_behavior=none` on Stripe). Below `switch.min_proration_cent` nothing is charged.

### Added: reminders before a charge and before a card expires (P3)

`payments:reminders` (schedule daily): a mail `reminders.upcoming.days` before each charge, one
`reminders.card_expiring.days` before the card on file expires and one once it has expired. Each
kind off by default, each claimed once per agreement and date in `payment_subscription_notices`.
Card expiry from Stripe (newest card) and Mollie (valid credit card mandate), cached on the row. A
product with `reminders: false` gets none. Mails through email-templates when a slug is set,
otherwise built-in Blade, with the portal link to replace the card. The mail, the portal and the
Control Panel show the amount a running coupon leaves, and the coupon with the date of the last
charge it covers. The portal link in a reminder works until the day the mail is about.

### Added: a purchase can end another subscription (P4)

`replaces: [handles]` on a product ends the buyer's running agreements of those products when it
is paid (matched by address). What is left of the old period moves the new agreement's first charge
back (`replaces_credit`, on by default). Event `SubscriptionReplaced`.

### Added: the thank-you link can expire (P5)

`thanks.expires_minutes`: the provider sends the buyer back through a signed link that forwards to
the thank-you page and notes the visit; `{{ payments:thanks }}{{ if valid }}…` on the page. A late
link gets a short page or `thanks.expired_url`. Off by default.

The link is signed for `thanks.link_hours` (24); the `expires_minutes` window starts at the first
visit. `valid` needs the payment paid; the tag also hands over `paid` and `pending` (`pending` only
for an open payment, not a failed or cancelled one).

### Added: events (P6)

`SubscriptionPaused`, `SubscriptionResumed`, `SubscriptionPaymentUpcoming`,
`SubscriptionCardExpiring`, `SubscriptionCardExpired`, `SubscriptionAttemptFailed` (with `attempt`,
counted since the last paid cycle), `SubscriptionPlanCompleted`, `SubscriptionChanged`,
`SubscriptionReplaced`, `CheckoutBlocked`.

### Added: checkout protection (P7)

Block list for addresses, domains and IP ranges, a rate limit per IP and per address (on by
default, 100 and 10 per 10 minutes), and an optional captcha (Cloudflare Turnstile or hCaptcha,
`{{ payments:captcha }}` in the form, secret in `.env`). Checked in `Checkout::start()` before
anything is written. Editable on the settings screen.

A private IP address (the application sits behind a proxy it does not trust) is not counted, only
the email address, and the log says once that TrustProxies is missing. A refusal answers with a
sentence the checkout can show: `Checkout::refusal()`, `CheckoutBlocked::$message`; the abandoned
checkout's resume page shows it.

### Changed: abandoned-checkout addresses need their own consent by default (P8)

`abandoned.capture` (`consent` by default, `always`, `never`). With `consent` only a checkout that
carries `meta.reminder_consent = true` is announced as abandoned and reminded. **Behaviour change**
for sites that had `abandoned.enabled` on: set `abandoned.capture` to `always` for the old
behaviour, or pass the consent from the checkout form.

### Changed: Control Panel permission for subscription actions

New permission *Manage subscriptions* (`manage payment subscriptions`) for pause, resume, switch
**and cancel**. Roles that could cancel with only the screen permission need it now (see
Upgrading). Switch targets are the product's `switch_to`, otherwise the same brand's products. A
difference that later fails is marked in the history. Dates and amounts in the detail are
formatted on the server in the display time zone.

### Changed: mails say "Sie"

The mails address the buyer formally, like the family's other transactional mails; the dunning
letter too.

### Added: what statamic-offers hands over (O6, O3, O2)

- **Coupon on later charges (O6).** `meta.coupon` of the first payment (as statamic-offers
  freezes it) is kept on the agreement. The provider is asked to charge the lowered amount for as
  long as `Offers::recurringDiscountCent()` says the coupon covers a charge, and the full price
  from the charge after that (`UpdatesSubscriptions` on Stripe and Mollie, otherwise ended and
  started again on the same day). Each cycle carries `discount_code` and `discount_cent`;
  `amount_cent` on the agreement stays the price. A pause keeps the coupon, a switch ends it.
- **Country rule, second check (O3).** `Checkout::start()` and `Subscriptions::start()` ask
  `Offers::availableIn()` for every line and refuse the checkout where it says no.
- **Setup fee (O2).** A line whose catalogue entry says `setup_fee: true` takes no share of a
  coupon, and the coupon is measured against the lines it may reduce.

### Added: portal logo, greeting and cancellation per product (P9)

`portal.logo_url`, `portal.logo_alt`, `portal.greeting`, `portal.self_cancel` (and `portal_cancel`
per product). With the portal button off the page points to the statutory cancellation without
login, which stays untouched.

### Added: a coupon on the one-click upsell

`FollowUp::accept()` takes an optional `Discount` (a funnel-wide coupon on the one-click upsell);
where it leaves nothing to charge, the upsell takes the free path instead of `chargeAgain()`.

### How pause, resume, switch and cancel hold up

Changing a running agreement means asking a provider that can be slow, answer twice or not at
all, while a webhook, a second click or the statutory cancellation button arrives at the same
time. The rules:

- **Two requests about one agreement reach the provider once.** Pause, resume, switch and cancel
  claim the row with a conditional UPDATE before the provider is asked (`pausing`, `resuming`,
  `switching`, `cancelling`) and give the claim back on a refusal. A cancellation waits for a
  pause, resume or switch still in flight. Creating an agreement and `chargeAgain()` send an
  `Idempotency-Key` (Stripe and Mollie); a refused resume is retried under a new key (attempt
  counter). Every documented schedule line says `->withoutOverlapping()`.
- **No answer is not a refusal.** A timeout, connection error or 5xx
  (`Support\Transport::isTransient()`) leaves the row in its claim, and the sweep settles it later.
  Before creating an agreement, a resume looks for one an earlier attempt left at the provider and
  adopts it, so a resume that timed out never starts a second agreement. Pausing and the sweep's
  own resume do the same.
- **Rows a dead process left behind.** `payments:resume-paused` puts right rows claimed for more
  than ten minutes (`SubscriptionClaims`): it adopts the agreement a dead resume started (new
  optional contract `ListsSubscriptions`, Stripe and Mollie), finishes or undoes a half pause,
  finishes a half cancellation, and logs an error for a half switch it cannot read back. A charge
  on a claimed row is counted, not discarded, and takes the next charge date from the provider; a
  charge on an agreement the row never learned the id of is found by the row id in its metadata
  (`Subscription::forCycle()`). `refresh()` leaves claimed rows alone.
- **New CP action "Release switch"** for a switch a dead process left behind: a person checks the
  provider and says whether the old or the new product is true. The CP cancel action is offered
  for stuck rows too, and ends the agreement they left at the provider.
- **Switching.** A switch whose answer was lost keeps its claim instead of going back to the old
  product. The difference is charged at most once per switch: a difference whose answer was lost
  is asked again under the same key, and a new try of the same switch in the same period uses a
  difference already charged and not used ("Release switch" to the old product leaves it unused,
  to the new product marks it used). The switch reads `meta` fresh at the end, so a pause in
  between is not written over.
- **Cancelling.** Cancelling always ends what a resume or switch left behind at the provider, also
  when the row itself was not stuck. `SubscriptionCancelled` fires once, whether dunning or the
  sweep finishes it. Resume, the provider's own resume, cancel and the sweep's adoption of a
  switch read `meta` fresh right before they save, so a `cancel_requested` written meanwhile
  survives and is carried out. Noting it does not reset the clock by which a claim counts as
  stuck, and a refused cancellation leaves no `cancelling_from` behind.
- **The portal never reports "cancelled" for a contract it did not cancel.** A contract being
  changed right now shows a "try again in a moment" message. The statutory cancellation button
  does not skip such a contract: the cancellation is noted on the row and carried out by
  `payments:resume-paused` once the change is done.
- **Commands and webhooks run under the brand of the row.** `payments:reminders`,
  `payments:resume-paused` (including the sweep), the Mollie and Stripe webhooks, Stripe refunds
  and disputes set the row's brand through `statamic-brand-context` (`Brands::runFor()`) around
  the work and its events, so brand-aware listeners hear the right brand. Brand 0, or no
  brand-context installed: unchanged.

### Fixed: the buyer of the last piece of a limited offer got no access

An offer with a quantity limit stops resolving in the catalogue once its last piece is paid, and
the webhook for that very payment arrives afterwards. The entitlements bridge found no `grants`
and granted nothing. The checkout now freezes `grants` onto the payment line (`meta.grants`), and
the bridge falls back to it when the catalogue has nothing to say.

### Fixed: a subscription bought through an offer could not switch (found on staging, rc.1)

- Switch targets listed only configured products, so a subscription bought through an offer
  never had one, and `switch()` returned false without a word. The active offers of the
  subscription's brand (with each pricing option that has a rhythm) are now targets too, read
  from `statamic-offers` where it is installed, under the same rules: brand, rhythm, currency,
  and the product's `switch_to` list where it has one. An offer has no `switch_to` or `pausable`
  of its own; it inherits both from the product it sells.
- Every switch that is not made now logs why (`reason`: cannot switch, target does not fit, not
  a target, no provider, row changed meanwhile).
- CP subscription detail: "Starts" shows when the contract began, no longer the provider's start
  date, which a resume on Mollie replaces with the new agreement's.

## 1.24.5 — 2026-09-22

### Fixed: static analysis had been red in CI for a week

The `Tests` workflow last passed on 2026-09-09. The run of 2026-09-15 was already red, and
nobody looked, because the check is green on any machine whose lockfile still holds Larastan
3.11. From 3.12 Larastan verifies a `view-string` by asking the view finder whether the template
exists — and this addon registers its `payments::` namespace at boot through `loadViewsFrom()`,
which the analysis never runs. Sixteen findings about the analysis environment, none about a
view.

Same exception as in `statamic-marketing`, `statamic-automations` and `statamic-lead-magnets`,
plus `reportUnmatchedIgnoredErrors: false` so an older Larastan does not fail on the *unused*
exception instead. Nothing in `src/` changed.

### Fixed: the three tables on the payment detail page had lost their card padding

Items, communications and webhook deliveries each sat in `<Card inset>`. `inset` is exactly
`p-0!` under a different name — it strips the card's own `px-4 sm:px-4.5 py-5`. That padding is
what makes `TableCell`'s built-in `first:pl-0 last:pr-0` work: the pseudo-class removes the inner
edge of the first and last column because the card was supposed to supply the outer one. With the
card zeroed, both edges vanished and the tables sat flush against the card border.

All three cards are normal, padded `Card`s again (`overflow-x-auto` stays, wide tables still
scroll inside their card, not the page). The `p-4` on each table's empty-state text is gone too —
it was only there to fake the padding the zeroed card no longer gave it, and would have doubled
up once the card supplies its own again.

## 1.24.4 — 2026-09-15

### Fixed: cancelling took away the period the buyer had already paid for

The rule has been written down since the bridge existed, in the class header and again in
`FollowSubscriptionWithEntitlement`: **cancelling is not revoking. Somebody who cancels has paid for
the period they are in and keeps it to the end.** It was not what happened.

`Subscriptions::cancel()` sets `next_payment_at` to `null` and `ended_at` to now — correctly, nothing
will be charged again — and only then dispatches `SubscriptionCancelled`. `closeFor()` read
`next_payment_at ?? ended_at ?? now()`, found the first link of that chain freshly emptied, and
landed on the cancellation day.

Measured on a real test purchase on 15.09.2026: an instalment plan of 3 × 520 €, first instalment
paid, cancelled — and the access expired in the same second. The buyer had paid for the running
month and lost it.

Nothing about it was a mistake in reasoning. It was an ordering, and a test that described a
cancelled row the running system never produces: it still carried its `next_payment_at`, so the first
link always answered and the second was never reached.

`closeFor()` now asks `Subscription::paidThroughAt()` when the provider's date is gone. That date is
derived from what actually arrived — the last paid instalment plus one interval — and survives a
cancellation, because it is a fact rather than an intention. A **fully** refunded instalment does not
count; the same line the refund revocation draws. A partial refund is a discount, not a withdrawal,
and the period stays bought. With nothing ever charged, the window still closes at the cancellation:
there is no paid period to leave anyone.

### Changed: one interval calculation instead of two

`Subscription::addInterval()` is now the single place that adds an interval to a date, and
`Subscriptions::afterOneInterval()` delegates to it. Two copies would have been two ways to disagree
about the end of a month — which is exactly what `addMonthsNoOverflow()` is there to prevent.

## 1.24.3 — 2026-09-09

### Added: `payments:subscription-brand-backfill`

1.24.2 gave a *new* agreement the brand of its catalogue entry. Agreements that already existed kept
the brand of their first payment — the very answer that fix overruled. A fix that only applies going
forward leaves the stock wrong, and for an agreement wrong is expensive: the brand hangs on every
cycle, every invoice and its visibility in the portal, for as long as it runs.

```
php artisan payments:subscription-brand-backfill          # zeigt nur
php artisan payments:subscription-brand-backfill --apply  # schreibt
```

The dry run is the default and prints one row per deviation (agreement, product, brand today, brand
derived, reason). `--apply` writes each row under its own condition — the brand it was read at — and
logs one line per change. Agreements whose catalogue entry cannot be resolved, or whose entry names
something that is not a usable brand id, are **reported and left alone**, and the command then exits
non-zero: "I have no evidence" is not evidence, and a run that leaves such rows behind must not pass
for done inside a script.

**A sibling of `payments:brand-backfill`, not an option on it.** That one derives an agreement's
brand from its *first payment*, which is the rule being overruled here. Two contradicting rules
inside one fixed point would resolve by pass order.

`Brands::forCatalogueEntry()` keeps its behaviour and its log messages to the word; the decision it
makes is now `Brands::decideForCatalogueEntry()`, which decides and says nothing. The backfill uses
that same body rather than a copy — and its dry run therefore cannot log "the new row is made under
the brand of the offer" about a row it does not touch.

## 1.24.2 — 2026-09-09

### Fixed: an agreement belongs to the brand that sold it, not to its first payment

`Subscriptions::startFromPayment()` wrote `'brand_id' => $payment->brand_id` while the catalogue
entry sat loaded two lines above it. Same shape as the follow-up charge 1.24.1 fixed, with a much
longer reach: an upsell stamped wrong is one line, an agreement stamped wrong is every cycle, every
invoice and its visibility in the portal, for as long as it runs.

The rule is the one 1.24.1 settled and it is now literally the same code, moved to
`Brands::forCatalogueEntry()` and called from both places. The offer wins; a catalogue entry that
names no brand keeps the inheritance and says so with `info`; one that names something that is not a
brand id keeps it too and says so with `warning`; a mismatch is sold under the offer's brand with a
`warning` naming both. On a single-brand install none of it runs and nothing is logged.

Two copies of a decision about money are the one that later learns something and the one that does
not, so `FollowUp::brandFor()` is gone rather than duplicated. It was `protected`, so no caller
outside the package could reach it — a subclass could have overridden it, and such an override is no
longer followed.

Every one of those log lines now carries `for`, either `follow-up` or `subscription`. The sentence
is the same for both; the work behind it is not. On a follow-up an operator straightens out a
funnel, on an agreement they also have to move a running row that every cycle and every invoice
hangs off.

And a catalogue that no longer knows the thing being sold is its own case, at `warning`, rather than
passing for "names no brand" at `info`. The callers ask the catalogue a second time (`find(…) ?? []`)
and an offer can be deleted, deactivated or run out of its window while the webhook is working —
brand, amount and currency then all fall back to the payment at once, and that is not the everyday
event the `info` line describes.

No backfill run for existing rows. `payments:brand-backfill` derives a brand rather than choosing
one, and for an agreement whose first payment was itself stamped wrong there is nothing to derive
from. Measured on 2026-09-09: in the addon playground 4 of 10 agreements would land on a different
brand, on `adg-staging` none of 1, because that install has a single brand. Whether those rows get
moved is a decision, not a migration.

**This needs `statamic-offers` 1.11.2 or `statamic-products` 1.6.1 to change anything.** Older
versions of both leave `brand_id` out of the catalogue entry, so every sale lands in the inheritance
branch and behaves exactly as before, plus one `info` line. No constraint was added for it: the
dependency runs the other way — those packages require this one — and this package must keep working
on its own.

## 1.24.1 — 2026-09-09

### Fixed: a one-click upsell carried the brand of the payment before it

`FollowUp::accept()` stamped `brand_id` from `$original->brand_id`. As inheritance that is well
meant — no request runs here, a follow-up is accepted from a background run too, and
`Brands::stampId()` would answer zero — but it answers the wrong question. Asked is not "whose
payment was the previous one" but "whose offer is being sold here".

The two answers come apart in two real cases. A payment from before `statamic-funnels` 1.15.2 was
stamped with the default brand, because a funnel runs under `/f/<handle>` where `SetBrandForSite`
finds neither host nor path segment — and the visit cookie lasts a month, so every upsell on such a
payment inherited the wrong brand onward, with invoice series, sender and withdrawal text attached.
And any funnel whose upsell belongs to a different offer, and therefore a different brand, than its
first offer.

The charge now takes the brand of the catalogue entry being sold. Where that differs from the
inherited one, the sale still happens — the buyer pressed the order button, and an operator's
configuration mistake is not something a buyer should pay for — but it is a `warning` naming both
brands and the handle. Where the catalogue entry names no brand (a configured product, a seeder, an
import), the inheritance stands and says so at `info`. Both are skipped on a single-brand install,
where every brand is zero and a line per order would be noise — asked as `Brands::mode()`, not as
`multiBrand()`, because the latter also answers false when the sibling refused to say. That refusal
is the moment a wrong brand is most likely and least reconstructible, so the check runs there too.

`brand_id` reaches this code the same way `interval` and `times` reach the subscription code:
`Catalogue::find()` keeps whatever else the catalogue declared. An `int` or a string of digits — an
Eloquent column without a cast hands over the latter — counts; anything else is not a brand id, and
is inherited past with a warning of its own rather than dressed up as "names no brand". A `(int)`
cast would have turned a stray array into brand `1`, which on some install is a real tenant.

**This half alone does not fix a live site.** No shipped resolver returns `brand_id` yet, so on
today's installs every follow-up takes the `info` branch and behaves exactly as before.
`statamic-offers` and `statamic-products` have to hand the key over before the charge can land on
the selling brand; that is filed separately. What ships here is the payments side and its proof.

## 1.24.0 — 2026-09-09

### Fixed: the entitlements bridge never asked the host who the buyer is

`EntitlementsBridge` built the subject itself — `SubjectReference('email', …)` — and
`EntitlementManager::reference()` passes a finished pair straight through. So the host's
`SubjectResolver` was never asked, on any installation, ever. The docblock in this very method
already said "a host that wants grants against its own users binds its own `SubjectResolver`,
which is what that seam is for". The seam existed; nothing reached it.

Measured on adriangoldner.com on 09.09.2026, against the grant of a real test purchase:

```
found by email: 0
found by user:  1
```

Grants there hang off the site's own `User`. `renewFor()` and `closeFor()` were therefore
**silent no-ops**: the dunning run went through to the end, reported the withdrawal and withdrew
nothing. **Whoever stopped paying kept their access** — and a subscription's cycle extended
nothing, so a second grant would pile up instead of the first one moving.

The bridge now hands the resolver the raw address and lets it decide. Answers it, the address
itself is the subject and `forSubject()` asks the same resolver again with the same value —
twice the same answer is cheaper than two paths that can drift apart. Throws it (the default
`MorphSubjectResolver` can do nothing with a string), it stays the `email` pair, exactly as
before. Hosts without their own resolver see no change at all.

**The reason it looked like the seam did not exist:** the container lookup used a leading
backslash. `interface_exists()` and `new` forgive that, the service container does not — it
looks the string up verbatim, finds no binding, and builds a fresh default that cannot handle
an address. The fallback then always won.

**A note for hosts binding one:** `EntitlementManager` is a singleton with the resolver in its
constructor. Bind in `register()`, not in `boot()` — a binding set after the manager stands
changes nothing, and nothing fails; it just keeps finding nothing.

## 1.23.3 — 2026-09-09

### Fixed: a credit note walked straight through the guard from 1.23.1

The check that stops a worthless cycle from being booked asked `amountCent !== 0`. A Stripe invoice
with a **negative** total — the pro-rated credit note written on a mid-period downgrade — is not
zero, so it passed. It stands `paid`, because nothing stays open on an invoice that gives money
back, and it names the agreement. Behind the guard it did exactly the damage 1.23.1 had just
removed, with the sign reversed: a paid order over the full subscription amount for a period in
which money went **out**, a second entitlement, and `times_charged` moved on.

The guard now passes only two things: an amount the provider did not state (`null`, inherited as
before, unchanged for Mollie) and an amount above zero. Zero or less aborts.

`amountCent` remains a veto and is still **not** read as a price. An invoice for a partial period
continues to book the inherited amount; that is a named follow-up, not part of this release.

### Changed: a zero cycle after the first one is a warning, not a note

The abort is logged, and until now always at `info`. That is right for the trial invoice — it
arrives on every single signup, and an alarm that always rings gets ignored — but far too quiet for
the other case the guard deliberately covers: a cycle waived by a 100% coupon or a month suspended.

The consequence there is larger than the comment admitted. Without a payment `recordCycle()` does
not run, so `refresh()` does not run, so `next_payment_at` stays on the old date. The buyer **loses
access** and the agreement reads overdue on screen while the provider is perfectly happy.

Anything that is not the first cycle now logs at `warning`, and the message says outright that no
payment was booked, no access was extended and the payment date was not moved. First cycle is told
apart by `times_charged`: the column starts at `0` and is only ever incremented by `recordCycle()`.
`next_payment_at` was rejected for the job — it is set to `nextPaymentAt ?? startsAt` at creation
and is therefore already in the past on the very first webhook when the provider sent no date. The
lookup costs nothing on the hot path: it sits behind the veto, so an ordinary cycle never reaches
it. An agreement this site has no row for counts as not-the-first-cycle and warns.

### Fixed: the docblock over `openCycle()` had drifted off it

1.23.1 inserted `nothingToCharge()` between the old comment block and the function it describes,
leaving the block orphaned and `openCycle()` undocumented. Moved back, word for word.

## 1.23.2 — 2026-09-09

### Fixed: paying the last instalment took the access away

An instalment purchase over 3 × 520 € creates an agreement with `times = 3`. When the last
instalment went through, `recordCycle()` set the row to `completed` and fired
`SubscriptionEnded` — and the listener next to it closed the access. The buyer transferred
1,560 €, in full, and **lost in that same second** what he had bought.

`SubscriptionEnded` arrives from two directions that mean the opposite of each other, and the
difference is written on the row:

- **`cancelled`** — the dunning run gave up, nothing was paid. Access runs out at the end of
  the paid period. Correct, and unchanged.
- **`completed`** — the plan received its last instalment. All paid. Access stays.

Only the second case was wrong, and only it could be: `closeFor()` touches grants without an
expiry date and skips the rest. An open-ended grant is exactly what a purchase for keeps hands
out — the thing itself, paid in instalments. A time-limited subscription hands out its window
through `access_days` and is extended per cycle by `renewFor()`.

The price of this rule, said out loud: whoever sells a time-limited subscription with an
open-ended `grants` and relies on the ending to take it back now keeps the access. That is the
smaller of two wrongs — the other one takes something away from somebody who paid for it.

**Found on a real test purchase on staging, not in the code.** The whole chain had been green
in the test suite; what nobody had walked was the last instalment.

## 1.23.1 — 2026-09-09

### A trial no longer books a second payment nobody made

Buying a subscription with a trial period produced **two** paid orders and two entitlements for one
charge. Found on a real Stripe test account, not in a fixture.

Stripe writes an invoice the moment a subscription starts — `billing_reason: subscription_create`,
`total: 0`, `charge: null` — and marks it `paid`, because nothing stays open on an invoice worth
nothing. `invoice.paid` therefore arrives in the same second as the checkout that took the money.
The cycle path then wrote a second payment over the **agreement's** amount, granted the entitlement
a second time, and moved `times_charged` on. Revenue reports counted money that never came, the
buyer saw two orders, and the instalment counter ran ahead of the instalments.

The amount was inherited from the agreement and never asked for, because a provider-driven cycle
has no calling side to carry one. It is asked for now: `RemotePayment` has an `amountCent`, the
Stripe adapter fills it from the invoice's `total`, and a cycle the provider prices at zero is not
booked — with a line in the log, not silently.

Two boundaries this was built against, both with tests:

- **Nothing said is not zero.** A response without `total` — an older API version, a trimmed answer,
  Mollie, which does not set the field at all — leaves `amountCent` at `null` and the amount is
  inherited exactly as before. Only a number that is really there decides.
- **`total`, not `amount_paid`.** An invoice settled from a customer's credit balance has
  `amount_paid: 0` and is a full cycle. What the invoice is worth decides, not the route the money
  took.

The billing reason is deliberately **not** read: a `subscription_cycle` worth zero — a 100% coupon,
a month waived — takes the same path. A line over the full amount for a period in which no money
moved would be wrong in every report, and the amount there is inherited rather than evidenced. The
price of that: such a period extends no access either, because access is extended against a paid
payment. That is why the log line exists.

## 1.23.0 — 2026-09-08

Two silent holes closed, both provider-neutral.

### Dunning: a failed cycle is no longer the end of a customer

A cycle of a running agreement that was not paid produced `STATUS_SUSPENDED` mirrored from the
provider and nothing else — no retry of our own, no letter, no way back. On a subscription product
that is a lost customer who never finds out they were one.

`SubscriptionCycleFailed` is the new event, the counterpart to `SubscriptionStartFailed` at the
other end. It opens a configurable sequence — three letters at 3, 7 and 14 days by default, each
carrying a signed, short-lived link into the customer portal where the card can be replaced.

Three properties it was built for:

- **Each letter goes out once.** The stage is claimed with a conditional `UPDATE` before the mail
  is built, so two workers on one schedule cannot both write to the same customer. A missed week
  does not send three letters at once either.
- **The provider decides when it is over, not the calendar.** Before every letter the payment is
  asked about at the provider. If the money arrived meanwhile the sequence ends *silently* — a card
  that failed on Tuesday and worked on Thursday is an ordinary week, and nobody needs to hear about
  it. A provider that will not answer sends nothing that run rather than writing on a guess.
- **It ends.** After the last stage plus `grace_days` the agreement is ended and the access goes
  with it. A sequence that only ever sends leaves a free customer behind for ever.

Suppression still applies — a dunning letter is transactional, and the frequency cap therefore lets
it through, but somebody who asked never to be written to meant it. Where
`statamic-brand-context` is installed and configured the letter leaves through that brand's own
sender.

Off by default. `Schedule::command('payments:dunning')->daily();` — nothing is scheduled for you.

### Chargebacks: a disputed order no longer keeps its access

Chargebacks appeared in this addon only as a word in a comment. A dispute left a paid purchase with
open access and nothing anywhere to notice it by — the same shape of hole `WithdrawOnRefund` closed
for refunds, without even the way to see it.

Now both providers feed it: Stripe through `charge.dispute.created`, Mollie through the ordinary
payment webhook, where the charged-back amount is read back from the provider. Recording is
idempotent over the provider's own id through a unique index, like refunds.

**Its own state**, `charged_back_at`, and not `refunded_cent`. A refund is a decision somebody here
made; a chargeback is one made against them, it carries a fee and it may still be won — counting
them together would make every revenue figure wrong about both. The order stays `paid`: the money
did move and the thing was delivered.

`PaymentChargedBack` withdraws the access in full. **The invoice is never cancelled** — that says
the sale did not happen, and it is a human decision.

One limit written down rather than left to be discovered: Mollie announces a chargeback on the
payment rather than as its own object, so a second, separate Mollie chargeback on the same payment
is seen as the same one. Stripe has a real per-dispute id and does not have this limit.

### What the review rounds changed, because none of it was cosmetic

- **On Stripe the sequence would never have started.** An invoice whose charge failed stays `open`
  through Stripe's whole retry window and only becomes uncollectible afterwards, if the account is
  set up that way — and `open` was excluded as "not a failure". So nothing happened on Stripe: no
  letter, no log. The signed event type now carries the answer, and it may only make a payment the
  provider already reports as unpaid count as failed. The test that should have caught this had been
  written with the one status that works.
- **A paying customer could still be dunned to cancellation.** Guarding only against a *running*
  sequence left the *stopped* one open: a redelivery of the old, permanently failed Mollie payment
  opened a fresh sequence dated later, and the replacement payment then sat before it, invisible.
- **Postgres answered 500 to every redelivered chargeback.** A failed statement aborts the whole
  transaction there, so the catch-up query died. The claim insert now sits behind a savepoint.
- **A dispute on a subscription renewal found no row**, because that row carries the invoice id
  rather than a session or an intent — and renewals are the population this release is about.
- Voiding a Stripe invoice no longer starts a dunning sequence: that is a hand in the dashboard, not
  a failed collection.
- **A sequence whose letters could not leave never ended at all** — and that was the machinery
  eating its own purpose. `dueToEnd()` demanded that every stage had actually gone out, so each of
  the ordinary reasons a letter does not leave (a brand with no verified sender, a provider that
  will not answer, a pruned cycle row) froze the counter for ever: no letter, no ending, no
  withdrawal, and a customer whose money never arrived keeping the paid access indefinitely. The
  deadline is now a question to the calendar alone, and ending without having sent every letter is
  an `error` in the log naming how many went out.
- **"The suppression list could not be read" no longer means "is suppressed."** For the abandoned
  reminder that reading is right — one marketing mail is skipped. Here a cancellation hangs on it: a
  brief outage ran all three stages without a single letter, ended the agreement, and left a line in
  the communication log claiming the address had been on the suppression list. Now the letter is
  withheld, the stage is given back, and the next run tries again.
- **A chargeback whose event threw lost the withdrawal for ever.** The state is committed before the
  event so no listener runs inside a transaction — but a listener that threw left `charged_back_at`
  set, so every redelivery found the work done and never fired again: money back, access open, and
  after the first delivery not a line anywhere. The state is now rolled back and the throw reaches
  the caller, so the provider's next delivery completes it.
- **`payments:prune-unpaid` deleted the cycle a dunning sequence hangs on.** A failed Stripe cycle is
  written `open` and stays `open`, matching the prune query exactly. It now carries the same guard
  the abandoned sequence already had.
- **One broken agreement no longer stops the whole run.** `running()` is ordered by when the sequence
  opened, so a row that threw stood first again the next day and everything behind it was never
  written to again. Each agreement is now handled on its own, and the failures are counted.
- **The run's own report stopped lying.** "1 letter(s) sent" was printed for an agreement with no
  address and for a suppressed one, and "0 letter(s) sent" looked identical whether nothing was due
  or the migration had never run. Sequences checked, letters sent, stages counted without a letter,
  providers that would not answer and letters withheld are now separate numbers.

### What the acceptance round changed

- **A listener that throws no longer costs both the access and the sequence.** `SubscriptionEnded`
  is what withdraws the access, and it was dispatched *after* the sequence had been cleared and the
  agreement cancelled. A listener that threw left the access standing and no row anywhere to find
  it by — `running()` never saw that agreement again. The event now fires inside the same
  transaction as the claim: either the access goes, or the sequence is still there for the next
  run. The failure is logged as `critical`.
- **A failed cycle is no longer swept up as an abandoned checkout.** A failed Stripe cycle is
  written as `open` and stays `open`, which is exactly the shape `payments:sweep-abandoned` looks
  for. It is not a cart somebody forgot, it is a card that stopped working — and a "you left
  something behind" alongside the dunning letters burns the channel at the worst possible moment.
  `Abandonment` now carries the same guard `payments:prune-unpaid` has, on both the sweep and
  `announce()`.
- **`payments:dunning` exits non-zero when a sequence threw**, and the report names how many. In
  cron the exit code is the only thing that gets read, so a run in which every single row threw was
  reported as a success.
- **`grace_days => 0` no longer eats the last letter.** With no grace period the deadline and the
  last stage fell on the same day, and the run asks about the deadline first: the customer was
  cancelled having received two of the three letters they were promised. Zero now means "the day
  after the last letter", not "instead of the last letter".
- **`dunning.enabled` switched off no longer freezes the running sequences.** They used to stand
  for ever: no letter, no ending, and `payments:prune-unpaid` would not touch the cycle rows
  underneath them either. `payments:dunning` now **closes** the running sequences when the switch
  is off and says how many — the agreements themselves are left exactly as the provider set them,
  because a switch is not a cancellation, and the cycle rows become prunable again.
- **A brand-aware mailer that cannot be built is a `warning`, not a `debug` line**, and it names the
  sender the letters actually went out under. Every letter falls back to the default sender, which
  on a multi-brand install is the wrong brand's name on a letter about somebody's money — and
  `debug` is in nobody's channels.

### What the second acceptance round changed

- **Ending a sequence announces one thing once.** `Dunning::end()` ends locally and lets the
  provider follow, and `Subscriptions::cancel()` then dispatched its own `SubscriptionCancelled` on
  top of the `SubscriptionEnded` that had already gone out. The two are deliberately different
  events, so anything hanging a farewell mail or a churn counter off the cancellation got both for
  one act, and nothing said so. `cancel()` now stays quiet about an agreement that was already
  ended here.
- **A cycle for an agreement this site has already ended is logged.** If the provider refuses the
  cancellation, the row is cancelled here while the provider keeps charging — and every further
  cycle was dropped in silence. The only trace was one line at the moment the cancellation failed.
- **The counters reset on every run.** The console keeps one instance per command, so two
  `Artisan::call('payments:dunning')` in one process counted the first run's rows again — and with
  the exit code now hanging off them, the second, successful run reported the first one's failure.
- **Switching the sequence off survives a broken row.** The closing pass now catches per row like
  the main run, for the same reason: `running()` is ordered, so one throwing row would leave
  everything behind it frozen — the very state that pass exists to resolve.
- **The dunning badge is `purple`, not `amber`.** `suspended` is already amber on that screen, and
  that is exactly the pair that stands together most often, since Mollie sets `suspended` when a
  charge fails. Two badges of one colour are one badge.
- The chargeback badge has tests now, in the listing and on the detail screen, and
  `AbandonedCheckoutTest` runs in the MySQL and Postgres matrix — it carries a JSON path
  (`meta->cycle_of`) and that is what the matrix is for.

## 1.22.0 — 2026-09-08

The two things 1.21.1 knowingly left open.

### A delayed payment that was refused is now `failed`, not `open` for ever

SEPA, Sofort and the other delayed methods leave the Checkout Session `complete` and the payment
`unpaid` for days, then either settle or do not. Both outcomes look identical at the session level.
Stripe announces the difference as an event type (`checkout.session.async_payment_failed`) — and a
webhook's claim about what happened is exactly what this package refuses to believe.

So the PaymentIntent is read instead, on the object that was fetched anyway:
`requires_payment_method` **with a `last_payment_error`** on a completed session is a payment that
was attempted and refused. Without the error it is a buyer who has not paid yet, which stays `open`;
a `canceled` intent is `canceled`. Nothing an intent says can turn an unpaid session into a paid
one — `payment_status` already settled that, and there is a test for the direction that must not
exist.

Left as `open`, a failed direct debit sat in the till for ever: no fulfilment, no `PaymentFailed`
for a listener to react to, and an order that looked like it was still coming.

### CI proves the claims on MySQL and Postgres, not only SQLite

Two money paths are guarded by a unique index rather than a row lock, because `lockForUpdate()`
compiles to an empty string on SQLite. That a unique index holds everywhere was an argument, not a
measurement, while CI only ever ran SQLite.

A new job runs the claim tests again against `mysql:8` and `postgres:16` as services. Not the whole
suite, and that is measured rather than assumed: testbench migrates and rolls back per test, which
costs about three seconds on SQLite, twenty on Postgres and two minutes on MySQL for these tests —
the full suite would be well over twenty minutes on MySQL for a property none of the other tests are
about. What runs there is what the engine actually decides: both claim tables, the fulfilment claim,
and the resolution that keeps one provider's ids out of the other's rows.

`tests/TestCase.php` takes the connection from `DB_CONNECTION` and still defaults to in-memory
SQLite, so nothing changes for a local run. The job runs with `--fail-on-empty-test-suite`, and
`DatabaseDriverTest` asserts the suite really is on the driver it was told to use — the way a job
like this fails is by going green having proved nothing.

### Also

A follow-up charge Stripe declined is `failed` too, not `open`. It sat at
`requires_payment_method` exactly like an intent nobody has paid yet — except that on an
off-session charge there is no buyer on a page to pay it, so it would have looked like it was still
going through for ever. And an intent status this package has not met, on a completed session, now
says so in the log instead of landing on `open` in silence.

## 1.21.1 — 2026-09-08

Two defects in 1.21.0's Stripe endpoint, both found by review rather than by anything failing.

### Fixed: a delivery during a Stripe outage was never redelivered

`Fulfilment::fetch()` catches everything a gateway throws, logs it and carries on with a null.
That is right for Mollie — an id this account never issued is a stray call, and Mollie redelivers
on its own schedule whatever the endpoint answers.

On the Stripe path it was fatal. The event id is claimed **before** the work runs, so a timeout, a
502 or a rate limit produced a quiet `200` with the claim still standing. Stripe then never came
back — not on a retry, and not from the Resend button, which sends the same `evt_` id into the same
claim. A buyer paid, one warning landed in the log, and the order was never fulfilled.

A gateway now throws `Support\ProviderUnavailable` when the answer is "ask again later" — a 5xx, a
429, a connection that never came up. `Fulfilment` lets that one through instead of swallowing it,
the endpoint releases its claim and answers `503`, and Stripe redelivers. A 404 is still an answer
and still a quiet `200`.

### Fixed: the only alarm this package has fired on every single sale

`payment_intent.succeeded` was in the README's recommended event list. Stripe sends it alongside
`checkout.session.completed` for the same purchase — but the row is stamped with the session id, so
the intent matched nothing and `Fulfilment` logged "webhook for an unknown payment id". That line
exists for a buyer who paid into thin air. Firing it on every order made it worthless.

A PaymentIntent event is now only acted on when a row actually carries that id, which is the
follow-up-offer case and nothing else. The README lists the events properly, including the failure
ones, and says which two are only for sites using follow-up offers.

### Also

- `Refunds::book()` lost the remainder when another refund booked between its read and its write:
  the claim stood, so the money was never booked and no redelivery could fix it. It now books what
  still fits.
- The README's binding example casts the config value, so an unset `STRIPE_KEY` is a clear message
  rather than a `TypeError`.

## 1.21.0 — 2026-09-08

**A second payment provider, and the resolution that had to come first.** Stripe ships as an
adapter beside Mollie. Nothing about a Mollie site changes.

### The `provider` column is finally read

It was written on every payment and every agreement from the first version, and read by nothing.
The container bound `PaymentGateway` once, globally, so whatever arrived was handed to whichever
provider happened to be bound.

On a site with one provider that is invisible. On a site with two it is the worst failure this
package can have: a webhook from the second provider asks the first about an id it has never seen,
the lookup finds no row, and the buyer's order is never fulfilled. **No error, no alarm.**

`Support\Gateways` resolves a handle to an adapter, and a host extends it:

```php
app(Gateways::class)->register('paypal', fn () => new PayPalGateway);
```

A handle nobody registered **throws** rather than falling back to the default — a silent fallback
is the bug, not the cure. `free` (an order the catalogue priced at zero) resolves through the same
registry to a `FreeGateway` that never reaches a provider.

Read off the row now, not off the binding: which provider is asked about an agreement
(`Subscriptions::refresh()`, `cancel()`), which one holds a buyer's stored card
(`FollowUp::accept()`), and which one the customer portal asks whether a card can be changed.

### Stripe

`Gateways\StripeGateway` satisfies `PaymentGateway`, `FollowUpGateway` and `SubscriptionGateway` —
no fourth contract. Hosted Checkout Sessions, subscriptions with the same six states
`Subscriptions::refresh()` already mirrored from Mollie, off-session follow-up charges, and refunds
recorded as an amount with a time.

Built on Laravel's HTTP client rather than `stripe/stripe-php`: no new dependency on sites that
only ever wanted Mollie, and the tests check the wire format instead of a mocked method call.

**Its own webhook endpoint**, `/!/statamic-payments/webhook/stripe`. Mollie's body is an id and
needs no signature; Stripe's carries an event type and a refund amount, so it is verified before it
is parsed (HMAC-SHA256 over `<timestamp>.<raw body>`, `hash_equals`, five-minute tolerance). Stripe
redelivers until it gets a 2xx, so the event id is claimed with a unique index — an insert, not a
lookup, because read-then-write loses to two redeliveries milliseconds apart. A delivery whose work
throws releases the claim so Stripe retries.

Set `STRIPE_KEY` and `STRIPE_WEBHOOK_SECRET`. Without the signing secret the endpoint refuses
everything, which is the right way round.

### Fixed: two refunds arriving at once could lose one and then book it twice

`Refunds::record()` read the payment, decided whether the reference was already noted and how much
was still outstanding, and then saved — all outside any lock. With Mollie that never bit: refunds
are entered by hand in a dashboard, one at a time. Stripe announces two partial refunds as two
events, which can land in two processes at once.

The second write then went over the first: its amount gone from `refunded_cent`, its reference gone
from `meta['refunds']`. And because a Stripe refund event carries the charge's **whole** refund
list, the next delivery saw the lost reference as new and booked it a second time. Nothing failed,
nothing was logged, and the wrong number reached the annual figures.

A refund reference is now claimed by inserting it into `payment_refunds`, which carries a unique
index — the same shape as the webhook replay guard, and for the same reason. A row lock would not
have done: Laravel's `lockForUpdate()` compiles to an empty string on SQLite, and this addon asks
for "a database", not for one that can lock a row. The amount goes on with a conditional `UPDATE`
that cannot take back more than came in, and `meta['refunds']` is now derived from the claim rows
rather than appended to.

Existing references in `meta['refunds']` are still honoured, so a refund booked before this version
is not booked again after it. Run `php artisan migrate`.

### Fixed: the Control Panel screens answered 500 before the migrations ran

`composer require` puts the payments and subscriptions screens in the navigation; `php artisan
migrate` puts their tables in the database. Opening either in the gap between the two hit an
unguarded query. Both now check the table first, say so in the log, and render their empty state.

### Fixed: a yen subscription went out at a hundredth of its price

`Subscription::amount()` still divided by 100 and formatted two decimals, and that string is what
is handed to the provider when an agreement is created. `Payment::amount()` stopped doing this in
1.11.0; the agreement did not. Now both go through `Support\Money`.

## 1.20.0 — 2026-09-07

**A payment plan now survives a checkout with a cart — and says on the invoice which instalment
it is.** Three changes that belong together, because they are the same sale.

### An agreement may start from a cart

`Subscriptions::start()` took exactly one handle. A checkout with order bumps (statamic-funnels)
could therefore not call it and went to `Checkout::start()` — which knows nothing about plans.

The outcome was a **silent partial payment**: an offer with `interval` (statamic-offers 1.8.0)
was charged once, access was granted in full, and the missing instalments turned up nowhere. No
error, no message, no outstanding claim. The catalogue handed out the plan correctly; on this
path nobody asked it.

`start()` now takes `string|array`. The rhythm is set by the **first** handle, and the following
charges only debit that handle's amount — a bump next to an instalment option is therefore bought
once and not again with every instalment. Plus an optional `$discount` as the fifth parameter,
for the voucher the flow has already calculated; a trial period still takes precedence.

New: `Subscriptions::canStart()`. Whether this installation can start agreements at all
(provider plus mandate collection), without starting a purchase to find out. A flow that
**shows** an instalment option has to know that beforehand — finding out inside `start()` as a
`null` is a dead end in the middle of the checkout.

### Choosing an instalment no longer shows payment methods that cannot do instalments

`Checkout::start()` set `sequenceType: first` and passed the configured method list on unchanged.
If Klarna or a bank transfer sat next to the card in it, the buyer saw both, picked one of them,
and the provider refused — after everything had been filled in.

When a mandate is being collected, only the configured methods from
`PaymentMethods::MANDATE_FIRST` remain. An **empty** configuration stays empty: it means "the
provider decides", and on a first payment the provider shows only what can leave a mandate anyway.
Inventing a list here would switch off a payment method the provider enables tomorrow.

### Every invoice says which instalment it is

Three instalments produced three invoices with the same sentence and the same amount three times.
The main line now carries the addition: "Chorleitungskurs — Rate 1 von 3 (Gesamt 1.560,00 €)", or
the rhythm instead on an open-ended subscription. **The amount is unaffected** — § 14 UStG wants
the amount of the service being invoiced, and that is the instalment. The addition only says what
it belongs to.

Two defects picked up along the way that nobody had seen before:

- **A cycle's line carried the raw handle.** `Fulfilment::openCycle()` wrote
  `offer:choiraccelerator-raten` as the name, while the first payment took "ChoirAccelerator" from
  the catalogue. From the second instalment onwards the label on the invoice changed silently.
  `InvoiceWriter` prints `item.name` unchanged and fetches nothing for a line item that is already
  there.
- **`trial_discount` was in neither of the two language files.**
  `Subscriptions::trialDiscount()` called the key, and the key itself ended up on the payment.

Plus `Money::display()` and `Money::symbol()`: the same amount for a human rather than for the
wire. `format()` still writes "1560.00" for the provider.

## 1.19.0 — 2026-09-07

**A settings page in the Control Panel.** § 356a BGB (the German withdrawal button) and § 312k
BGB (the German cancellation button) both require a place to report to, and both allow linking to
a policy of one's own. Those four values — `withdrawal.notify`, `withdrawal.policy_url`,
`cancellation.notify`, `cancellation.policy_url` — were only in `.env` so far: required by law
and out of reach for the operator they belong to. Alongside them: the customer portal, abandoned
checkouts, consent sentences and the switches to the sibling addons.

The page is not built here. The addon only registers its field list (`Support\Settings`,
`Goldnead\BrandContext\Contracts\ProvidesSettings`) with the `SettingsRegistry`; screen, form,
validation, storage, brands and routes come from `statamic-brand-context`. That package stays
optional (`require-dev`, now `^1.12`) — without it everything runs as before, only without the
section: the registration sits behind a `class_exists`, and `Support\Settings` is then never
loaded.

- New permission `manage payments settings`, always registered, even without `brand-context`.
- **The Mollie key is not on the page** and never will be: it moves money and does not belong in
  a database backup. Nor does `suite.license_key`.
- Not on the page, because they are read at boot: `rate_limit`, `portal.prefix`,
  `portal.middleware`, `portal.request_rate_limit`, `withdrawal.prefix`, `withdrawal.throttle`,
  `cancellation.prefix`, `cancellation.throttle`. `SettingsManager::apply()` runs from
  `app->booted()`, `routes/web.php` reads before that — a change there would only arrive after
  the next deploy.
- Also not: `webhook_url` (deployment), `products` and `portal.throttle` (nested), `methods` (the
  config holds a comma-separated string there, not a list) and `portal.min_response_ms` (the
  floor against a timing oracle).

## 1.18.0 — 2026-09-05

One finding from Adrian's pass on 2026-09-03 (F36), plus a test that no longer started under
Laravel 13.

### Sales screens in a section of their own in the sidebar

Payments, subscriptions, withdrawals and cancellations are registered as Statamic utilities and
therefore sat under "Utilities", between the cache, PHP info and search. Now one nav entry each
points at the same route, in a section named after what one does there. Routes and permissions are
unchanged; the utility registration stays, because it carries the route, the permission and the
middleware. The entry under "Utilities" is unhooked for that (`Nav::remove('Tools', 'Utilities',
…)`). The first attempt, on 2026-09-04, had merely put the new section beside it, and every screen
appeared twice. Under "Utilities" only Statamic's own five remain: Cache, Email, Licensing, PHP
Info, Search.

The section name lives in `Cp\SuiteNav::section()`, because Statamic does not translate section
names: the NavBuilder shows the key it is given, as it is. Two addons with "Sales" and "Shop"
would produce two half-filled sections side by side. `statamic-offers`, `statamic-funnels` and
`statamic-products` call that method from their next versions onwards and need this version for
it.

### Test suite under Laravel 13

`InsightsMetricsTest` declared a helper method `query()` as `protected`. Orchestra Testbench 11,
the Laravel 13 leg of the matrix, ships a public method of the same name on `TestCase`, and PHP
aborts while loading the class, before a test runs. The helper is now called `metricQuery()`. Only
the suite was affected, not the package.

## 1.17.1 — 2026-09-02

Three findings from a real purchase test on staging (Mollie test mode, payments 29/30/31).

### `payment_items.offer` on a follow-up offer

`FollowUp::accept()` did not write the column — on precisely the row it was built for. The upsell
report in `statamic-insights` therefore attributed that revenue to no offer. Now in the same order
as at the checkout: what the caller says through `PaymentDetails` (`offer_handles`), otherwise what
the catalogue attached to the product (`statamic-offers` supplies `offer` with it), otherwise
`null`. Callers that pass nothing keep running unchanged.

### Card details: each field on its own, and only what is evidenced

`card_last4` and `card_label` hung together: if the provider named the card brand without the
number, the brand was lost; if it named the number without the brand, a brand already recorded was
overwritten with `null`. On a follow-up offer's page there was then either nothing or something
assembled from two answers. Each field is now written individually, only from an answer that
evidences it, and only while it is empty — frozen stays frozen.

On the field finding itself: in test mode, Mollie names a different card number for a recurring
charge than for the first payment (6787 instead of 9996, both as "Mastercard", although a VISA
test card was used). The addon reports what the provider says for **this** payment; the
discrepancy comes from Mollie's test data, not from here.

### Communication log

The two mails to the merchant — withdrawal reported (`withdrawal_notice`), cancellation reported
(`cancellation_notice`) — were sent but not recorded. They are now in the log, with the recipient
and the case reference.

Stated more plainly, in the README and in the panel's empty state: **the log is a log, not a
listener.** On an ordinary purchase this package sends no mail at all — the purchase confirmation,
the credentials and the welcome message come from the site, and the site has to record them itself
with `PaymentLog::mail(…)`. An empty panel after a purchase is therefore not a defect but a
missing call. `statamic-invoices` only records its invoice mail if one went out; with
`INVOICES_DELIVER=false` there is correctly nothing there.

## 1.17.0 — 2026-09-02

### Payment detail page with a communication log

Utilities → Payments → clicking a row (or "Details" in the row menu) opens
`cp/utilities/payments/{id}`: a header with amount, status and timestamps; panels for line items
(kind, quantity, unit price, offer), buyer (email, name, country, address from `meta.address`, VAT
ID from `meta.vat_id`), consent under § 356 Abs. 5 BGB (timestamp, wording, version of the policy),
access window (`meta.access`), attribution (UTM, referrer, landing page), payment method, refunds,
links (first order, follow-up offers, subscription, invoice, withdrawals, cancellations) and
**communication**. If `statamic-webhook-manager` is installed, a "Webhook deliveries" panel
(`WebhookLog::forSubject('payment', id)`). The same permission as the listing; on multi-brand
installations with a brand set, another brand's payment is a 404. Register S·8.

New: the table `payment_communications` and the `PaymentLog` facade — `PaymentLog::mail($payment,
'invoice', $to, $subject)`, `::note()`, `::record()`, `::for()`. A failure while writing is logged
and never breaks a purchase path. The addon records these itself: the portal link (on the
address's most recent order), the withdrawal acknowledgement (where a payment could be matched),
the cancellation acknowledgement and the cancellation confirmation from the portal (on the
subscription's most recent payment), the abandonment reminder. `statamic-invoices` records its
invoice mail. Event `PaymentCommunicationLogged`.

### Abandoned cart mail

`abandoned.mail.enabled` sends one reminder per announced checkout to the address on it — not if
`statamic-suppression` lists the address (then a note in the log). `template` takes an
email-templates slug with the variables `buyer.email`, `buyer.name`, `order.lines`, `order.total`,
`order.currency`, `resume_url`; without a template a built-in, publishable Blade mail goes out
(de/en). `resume_url` is a signed link (`abandoned.mail.resume_days`, default 14) to an order page
in the portal layout: line items, total, withdrawal notice, the § 356 Abs. 5 checkbox with the
wording from `meta.withdrawal` (otherwise `messages.order_consent`) and the button
"Zahlungspflichtig bestellen" (the German wording § 312j Abs. 3 prescribes for an order button).
The GET creates nothing; only the signed POST starts the same cart as a new payment through
`Checkout::resume()` — same line items, buyer, attribution, discount and brand,
`meta.resumed_from` points back, the consent is fresh (now, the wording shown, only with the box
ticked) and is never copied. A second click within an hour finds the open checkout again. Or an
address of your own with `{payment}`. New column `payments.recovered_at`: set when a payment that
was reminded is paid after all, including through the restarted checkout. Register K·8.

### Payment methods

`methods` (a list of Mollie identifiers, or `STATAMIC_PAYMENTS_METHODS` with commas) goes into the
Mollie request as `method`; with nothing given, no key. The buyer is only registered for
remembering (`customerId`, `sequenceType: first`) if at least one of the methods can leave a
mandate. `Support\PaymentMethods` holds the two lists, the README holds the table. Register K·18.

### Stragglers

- `EntitlementsBridge::grantFor()` passes `meta.access` (`starts_at`, `days`, from
  `Offer::accessWindow()`) on to `Entitlements::grant()` as `startsAt`/`expiresAt`. Register K·5.
- `payment_items.offer`: the offer a line item was sold through — from
  `PaymentDetails::offer_handles` (product handle → offer handle) or from the `offer` key the
  catalogue attaches to the line; otherwise null.
- `payments:prune-legal-drafts` deletes unconfirmed withdrawal and cancellation declarations after
  seven days (`--days`, `--dry-run`).
- No more `email:filter` in the addon; the forms use `EmailAddress::rule()` (they already did).

### Withdrawal button under § 356a BGB

Mandatory in Germany since 2026-06-19, absent until here. New: a public, two-step path without a
login under `!/statamic-payments/widerruf` (config `withdrawal.prefix`). Step 1 takes name, email,
order reference, means of contact and a message; step 2 shows the entries and the "confirm
withdrawal" button; immediately afterwards the acknowledgement goes to the consumer, carrying a
reference (`W-` plus eight characters without 0/O/1/I), date, time and timezone, and a
notification goes to `withdrawal.notify` (otherwise `portal.from`, otherwise `mail.from`). Step 3
shows the reference and the time, nothing else, and stays readable for anyone holding the
reference; step 2 only for the browser that declared. Idempotent: a second click is one
withdrawal, one mail, one timestamp.

Table `payment_withdrawals`. The match to a payment happens after the confirmation, server-side,
only on an unambiguous hit (address plus our id or the provider's); the form never reveals whether
an order exists. A consent under § 356 Abs. 5 BGB on the matched payment is passed to the merchant
as `right_expired_hint`, never held against the consumer; the same goes for whether the
declaration arrived after `withdrawal.days` (default 14).

Footer: `{{ payments:withdrawal_url }}`, `Legal\Links::withdrawal()`, label from
`withdrawal.button` ("Vertrag widerrufen"). Control Panel: the "Withdrawals" utility with the
match, the hints, an open/handled filter and the "mark as handled" action (a note); permissions
`access withdrawals utility` and `handle payment withdrawals`.

Legal decisions in this version, to be reviewed by Adrian, not legal advice: no login; no oracle
about what exists; unmatched is permitted and is reported; an expired right is a hint, not a
refusal; the IP only as a salted hash; the model policy stays the host's business
(`withdrawal.policy_url`). The read permission is core's utility permission, not a second
`view payment withdrawals` — one switch per door.

### Cancellation button under § 312k BGB, without a login

The portal path (`/konto/kuendigen` → magic link) remains as the convenient route. New beside it,
in the same mechanics as the withdrawal: `!/statamic-payments/kuendigung` (config
`cancellation.prefix`), the button "Verträge hier kündigen" (the German wording § 312k prescribes),
a confirmation page with the kind of cancellation (ordinary or for cause, the latter with a
mandatory reason), identification and a desired date under "cancel now", then a confirmation by
mail and on the page with date, time and the date named. Table `payment_cancellations`.

An unambiguously matched **running** subscription is cancelled with the provider immediately
through `Subscriptions::cancel()` (provider first, row afterwards; `provider_cancelled_at`).
Ambiguous, not running, or refused by the provider: nothing changed on the subscription, the
merchant notified, and the consumer gets the acknowledgement regardless. Footer:
`{{ payments:cancellation_url }}`. Control Panel: the "Cancellations" utility, permissions
`access cancellations utility` and `handle payment cancellations`.

A legal decision in this version, to be reviewed by Adrian: a date named in the future does not
hold the cancellation back at the provider — what is cancelled is the next charge, and the date
appears in the row and in the notification. Not legal advice.

Changed after criticism (2026-09-02): only what was matched through the **provider's identifier**
is cancelled at the provider; a hit through our own sequential number is matched but not
cancelled, and the merchant is told "matched by customer number, please check" (the number is
guessable, the identifier is not). `OfferController` only stores a submitted `consent_text` if it
matches `messages.order_consent` (de/en) or an entry in `consent.accepted_texts` — otherwise the
server-side wording plus `Log::warning('consent text mismatch')`. On top of that: named limiters
`statamic-payments.withdrawal` / `.cancellation` instead of an anonymous `throttle:`,
`legal.timezone` for the time on documents, the reason for a cancellation for cause appears in the
confirmation mail, an expired session leads back to the form instead of to a 404,
`MerchantAddress` warns in the log when it falls back to `mail.from`, and the cancellation listing
hides "kind" and "desired date" by default.

In passing: `Tags\Offer` is now `Tags\Payments` (handle unchanged, `payments`), and
`Portal\EmailAddress::rule()` is the address check as a validation rule — `email:filter` would
have refused every address containing an umlaut.

### The consent is recorded instead of discarded (§ 356 Abs. 5 BGB)

`payments` gets two columns, `consent_at` and `consent_text`. Until here `confirmed => accepted`
was checked and then forgotten; the comment in the code called that "the record", and there was
none. Now the timestamp and the **complete wording** that stood next to the checkbox go into the
row with the first INSERT — through `PaymentDetails`, like `country`. The text itself and not a
version number, because the wording changes and "consented" evidences nothing without the version.

Both columns are immutable: rewriting or deleting them later throws a `LogicException`. From null
to a value happens exactly once. Existing rows stay null.

`OfferController` writes the consent onto the follow-up payment (wording from the hidden field
`consent_text`, otherwise the new language string `messages.order_consent`); `FollowUp::accept()`
does **not** inherit it from the first order.

Legal decisions in this version, to be reviewed by Adrian, not legal advice: both values or
neither; the timestamp never in the future; the wording not empty and at most 4000 characters,
refused rather than truncated; every purchase carries its own consent; the timestamp is when the
form arrived at the server, not the click in the browser. Anyone using the addon without
`statamic-funnels` builds the order summary, the button and the consent text themselves and passes
`consent_at`/`consent_text` — the addon renders no checkout.

## 1.16.0 — 2026-08-31

### A mandate belongs to the person, not to the device

`FollowUp::eligible()` now additionally takes the address of the buyer currently in front of the
screen, and refuses if it does not match the payment that is to be charged against. The same goes
for `accept()`, which takes the address as a fifth argument and passes it on to the check. Callers
that pass nothing get the previous behaviour — there are callers that know their buyer from a
signed session and have no address at hand.

The occasion was a reproduced case in `statamic-funnels`: there, the question "who is this" hung
on a visit cookie with a thirty-day lifetime. Whoever went through the same funnel second on the
same machine got no card form any more. Mollie charged the first purchase's customer by stored
mandate with `sequenceType: recurring`, and access and invoice both ran on that person's address —
the freshly entered one was simply overwritten by `FollowUp`. On a family computer, in an office
or in a library that is not an edge case.

This version does not remove the possibility, it only requires evidence. If either side has no
address, there is nothing to contradict, and the remaining conditions apply as before.

### How the buyer recognises their card

New columns `payments.card_last4` and `payments.card_label`, filled from what the provider supplies
with the payment anyway (`RemotePayment::$cardLast4` / `$cardLabel`). They are needed on a
follow-up offer's page: it must not charge without saying what it charges with beforehand —
§ 312j Abs. 3 BGB requires the essential details directly above the button, the payment method
included. They can only be obtained at the moment of payment; later it costs a provider call while
rendering a page.

Four digits and a name such as "Mastercard" are not a card number and do not fall under PCI DSS.
Nothing more is stored. Existing rows stay null, and every page has to cope with that.

### Migration

`2026_08_31_220000_add_card_hint_to_payments_table` — two nullable columns on `payments`.

## 1.15.0 — 2026-08-30

### Added: `Brands::readerId()` — the missing half of `Brands::only()`

`only()` takes a nullable brand id and does the right thing in every case. But every calling site
had to obtain that id itself, and the obvious wrong answer sat right next to it: `stampId()`. That
one answers "which brand is this **new** row written to" and returns a **null** wherever no brand
is set. Passed on to `only()`, null does not mean "show nothing" but "show the rows nobody has
claimed" — that is, everything a webhook or a console command created.

A listing written that way looks right on a single-brand installation, looks right on a
multi-brand installation with a brand selected, and silently shows the ownerless rows as soon as
somebody opens it without a brand.

```php
Brands::only($query, Brands::readerId());   // right
Brands::only($query, Brands::stampId());    // the ownerless rows
```

Null here, null there — two different questions, as the class comment already said. The comment
alone was not enough.

### Added: `Catalogue::contribute()` — the catalogue can enumerate now

`Catalogue::extend()` answers "what does this handle cost". It cannot answer "what is there at
all", because a resolver only ever gets to see a single handle. Every screen that offers a product
list was therefore blind to everything not in the config file: the product picker in the offer
form showed three of six products and then refused to save with a 422, because the `Rule::in()`
was built from the same blind list.

```php
Catalogue::contribute(fn () => [
    'atemkurs' => ['name' => 'Atemkurs', 'amount_cent' => 4900],
]);
```

**Two seams, not one, and that is deliberate.** `contribute()` enumerates, `extend()` prices.
`find()` therefore stays a config lookup plus a few cheap resolvers and never runs through a
database because somebody asked for a handle that does not exist — `find()` is reachable by
anything a browser sends. The price of that separation is a rule: **whoever contributes has to
resolve as well.** An addon that enumerates a handle it cannot price puts an unsellable row into
the picker.

**Config wins on a tie.** A price in a file is under version control and was written down
deliberately; a database row must not silently overrule a deploy.

Contributed entries without an integer `amount_cent` >= 0 are not listed. Config entries are still
listed unchecked — checking them now would mean a running installation's mistyped price
*disappearing* from its own picker on upgrade, and that reads as "nothing to sell".

## 1.14.0 — 2026-08-29

### Fixed: revenue figures counted every brand, and lost the last second

Three defects of the same family, none of them with a failing test.

**The brand.** `paidInPeriod()` and `refundedInPeriod()` summed every brand, no matter what the
brand picker in the top right said. A test that puts one own row against two foreign ones reports
13,000 instead of 1,000 cents against the old state. `brandScoped()` here is transcribed word for
word from `TableMetric::brandScoped()` — this class does not build on it, it is older and reads
two tables and a join — because two spellings of one rule are the path by which two tiles side by
side count different things.

**The window.** The upper bound was inclusive, and a binding formats `23:59:59.999999` as
`Y-m-d H:i:s`. On a millisecond column that dropped every sale in the last second: on SQLite
always, on plain MySQL timestamps accidentally correct, invisible in both cases. Half-open now.
The test writes one millisecond and reports 1 instead of 2 against the old state.

**The join.** `productRows()` does not go through `paidInPeriod()` but starts at the line items and
joins back — exactly the shape that slips past a centrally applied filter. Every condition is
written out there now.

### Added: seven figures in Insights

Gross, net, refunded, orders, buyers, average order value and refund rate, with splits by campaign,
source, product and country. `statamic-insights` no longer reads **any** table of this addon for
that — the arithmetic now sits on the side of the fence that owns the data. The coupling is a
`suggest` in both directions, never a `require`.


### Added: `grants` may be a list

A product could grant exactly one access. For a bundle — one line, one price, three things — that
was not enough, and `statamic-offers` 1.4 sells exactly that.

`grants` now also takes a list:

    'fruehlings-buendel' => [
        'name' => 'Frühlings-Bündel',
        'amount_cent' => 4900,
        'grants' => ['noten-fruehling', 'playback-fruehling', 'workshop-mitschnitt'],
    ],

A single string stays allowed and is still the ordinary case; old configurations do not change.
Duplicate slugs are granted once — two rows saying the same thing are not a second access.

All four paths an access hangs on are affected: purchase, renewal, cancellation and refund. Each
slug is an attempt of its own, so that the second one failing does not prevent the third — and the
line in the log names the missing slug instead of "the bundle".

**Before this it was a silent total failure, not a partial one.** A list fell out at `is_string()`,
and `slugFor()` returned `null`: not the first item, but nothing. Payment through, invoice written,
no access, no error message.


### Added: self-service for buyers

A buyer can now view their orders, download their invoice, cancel their subscription and change
their payment method without an account. The way in is a signed, expiring link to the address on
the order — no password, no account, because somebody buying a book of sheet music never wanted to
create one.

The mechanics are those of `statamic-preference-center`, taken over instead of reinvented: double
throttling, one answer for every outcome, response time held to a floor, session id renewed on
opening. The same look, the same palette, no build step — the page is opened from a mail client
and has to be there at the first byte.

**§ 312k BGB ships with the addon.** A cancellation button with a URL of its own, a confirmation
page naming the contract, and after that a confirmation in text form with date and time — as a
mail, not as a green box that is gone on reload. **Every prescribed wording lives in
`lang/*/portal.php`** and in no PHP file; it belongs in front of a lawyer, and the rule has been
amended once already. `--tag=statamic-payments-translations`.

Cancelling runs through `Subscriptions::cancel()`: the provider is asked first, and its answer is
what gets written. If it does not answer — or accepts the call and lets the subscription keep
running — the row stays untouched and the buyer gets an honest message instead of a confirmation.

### Added: `brand_id` on `payments` and `subscriptions`

Nothing here carried a brand so far, and `statamic-invoices` wrote exactly that into an exception
class: "a brand is not recoverable from the payment either". For the customer portal that gap is
not affordable — on a multi-tenant host the brand on the order is the only thing keeping brand A's
link away from brand B's order.

The seam knows **three** states, not two: "no tenants", "tenants, and the current one is known" and
"the sibling addon is there and did not answer". A `bool` collapses the last two, and a
`catch (Throwable) { return false; }` around `multiBrandEnabled()` would have turned a throwing
licence callback — which the host writes itself — into "this installation has no tenants", that
is, into "no filter". A defensive catch that opens outwards is worse than no catch: it produces a
page that works.

`default(0)`, no foreign key, no hard dependency on `brand-context`: on every single-brand
installation it is 0 everywhere and nothing changes. The stamp comes from the brand the row comes
into being in; if it comes into being in the webhook for another row — a subscription cycle, a
follow-up payment — it inherits that row's brand instead of guessing one. In multi-tenant
operation a row on 0 belongs to nobody and is shown to nobody.

**The existing data is derived, not guessed.** The first version of this migration took the lowest
brand id and wrote it onto every existing payment and subscription. On the demo playground that
made eleven payments belong to "nordlicht", and `invoices:brand-check` found seven invoices sitting
in a different brand's series than the payment they belong to. The invoices were right — and since
`statamic-invoices` reads the column, the guessed answer would have been passed on into new
documents from then on.

Three paths, strongest first: a payment with an invoice gets the invoice's brand, a subscription
the brand of its first payment, a recurring charge the brand of the row it belongs to. Run until
nothing more is added, because each path feeds the next. Whatever is left after that stays on `0`
and is written to the log; the default brand is not used anywhere. The access to `invoices` runs
through `Schema::hasTable()` and is a hint, not a requirement: the invoicing addon is a `suggest`,
and the real dependency runs the other way round.

### Added: `payments:brand-backfill`

The broken migration is committed and has already run on at least two installations; there it
never runs again, and the rows sit on the wrong brand instead of on `0`. This command runs the
**same** derivation (one place, `Support\BrandBackfill`, not written twice) and only corrects a row
where a derived source contradicts it. A row for which nothing can be derived stays as it is — even
if it carries the guessed brand: missing evidence is not evidence. Both are counted and printed.

`--dry-run` only shows. Without the option it writes, with a summary of how many rows came from
which source.

### Added: a soft seam to the invoice

`Contracts\InvoiceSource` + `Support\Invoices` (a registry, like `Catalogue`). Without the
invoicing addon the order shows without a download instead of breaking.
`Integrations\InvoiceBridge` recognises `goldnead/statamic-invoices` **by shape, not by type**: a
single string names its facade, everything after that is `method_exists`. PDF and delivery are
being built there in parallel right now; a bridge against today's classes would be a bet on
unfinished work.

### Added: `Contracts\MandateGateway`

Changing the payment method through the provider's mandate path. `MollieGateway` implements it; the
customer portal asks whether the bound gateway can do it and never names Mollie anywhere. On Mollie
this costs the buyer one cent — there is no zero-amount authorisation there — and the amount is
stated above the button rather than later on the bank statement.

### Fixed

- `Payment` did not know the attribution columns from 1.13 in its `@property` block.
- `Checkout` asked `request()` with `?->`, which is never null.

### Added

- **Seven metrics for `statamic-insights`** — gross revenue, net, refunded,
  orders, buyers, average order and refund rate, with splits by campaign,
  source, product and country. The addon that owns the data now owns the query;
  Insights owns the screen. Optional in both directions: a `suggest`, a
  `class_exists` guard, and nothing loaded when the sibling is absent.
- `HasFilterOptions` on every metric, so the currency switch on the reporting
  screen is filled by this addon rather than guessed by the other one.

## 1.13.0

### Added: a seam for details the package attaches no meaning to

`FollowUp::accept()`, `Checkout::start()` and `Subscriptions::start()` now take a `$details`
parameter: `meta`, `country` and `country_source`. What is passed there is written in the same
transaction as the payment itself and is therefore settled **before** the provider is called.
Described in `docs/follow-up-offers.md`.

What the caller passes overwrites nothing the package sets itself. Amount, product, status, the
provider's identifiers, the link to the parent payment: anyone sending those gets an
`InvalidArgumentException` before a row is created and before money has moved. An amount discarded
silently would look to the caller like an amount that was set, and the difference would only show
up on the bank statement.

### Fixed: the follow-up payment had nowhere for its details to land

`FollowUp::accept()` created a payment and called the provider without the calling flow being able
to attach anything to that payment. Anyone who needed the address or a reference of their own added
both **after** the call, and that is a race against the webhook: if the provider reports the
payment faster than the caller writes, the invoice writer reads a row without an address.

This could only surface from €250 upwards. Below that the Kleinbetragsrechnung under § 33 UStDV
(the German small-amount invoice) suffices, which does without the recipient's address; above it,
it is a missing mandatory detail on a document that is no longer corrected but reversed and
rewritten. A follow-up offer is typically the cheap thing beside the order, and that is exactly why
the gap keeps quiet until somebody puts an expensive one next to it.

### Fixed: a subscription payment from the second cycle on never had an address

A cycle comes into being in the webhook, because the provider charges of its own accord. The row
was built exclusively from the subscription and inherited nothing from the payment that started
it. Every cycle invoice therefore lacked the address, and a subscription is the kind of revenue
most likely to break the €250 line. To make it worse: the `subscription_id` column is not yet set
at the time of `PaymentPaid`, so a listener did not even have a pointer to look it up.

A cycle now inherits the first payment's `meta`, without the keys the package maintains itself, and
carries the identifiers of the subscription and the first payment in `meta['cycle_of']`. The
country is deliberately not inherited: the provider supplies that afterwards, and its evidence
weighs more.

### Fixed: a trial period without an amount never became a subscription

`Subscriptions::start()` only wrote `subscription_intent` after `Checkout::start()` had returned.
With a trial period that costs nothing today, the payment is already fulfilled at that point: the
catalogue prices it at zero, `Checkout::start()` fulfils it itself, `PaymentPaid` fires,
`startFromPayment()` looks for the intent and finds none. Result: a paid order, no subscription, no
log line, no difference from an ordinary one-off payment.

The intent now goes into the checkout instead of after it. With a trial period without an amount it
remains the case that no subscription comes into being (no charge means no mandate, and no mandate
means no subscription), but it is now an error in the log instead of nowhere at all.

## 1.12.0

### Fixed — buying through an offer granted no access

`EntitlementsBridge` read `config('statamic-payments.products')` directly and thereby bypassed every
resolver another addon has registered with the `Catalogue` — and `statamic-offers` registers one.
Every order through an offer therefore granted **nothing at all**: payment successful, money there,
access never.

As silent as a defect can be. "This product grants nothing" and "I do not know this product" both
came back as the same `null` — no error, no log line, no difference from a product that legitimately
grants nothing.

`slugFor()` and `grantLine()` now go through the catalogue. The same applied to `productName()` in
the Control Panel, where the raw handle `offer:fruehling-upsell` stood instead of a name.

Evidenced against the real `statamic-entitlements`, not against a stand-in: the last time this
bridge was only checked against a double, it had never worked on a single real installation.

## 1.11.0

### What's new

- **Quantity bounds in the catalogue.** The quantity is the only figure a checkout accepts from a
  request — the unit price never is — so a product that offers a *variable* one now says what it
  allows: `min_quantity` and `max_quantity`. That is what makes a donation or a pay-what-you-want
  possible without the rule falling: the unit price stays server-side, and what comes from the
  browser is a bounded integer.

  Opt-in. A product that says nothing behaves exactly as before, capped by a new global
  `max_quantity` (default 1000) that exists only so a mistyped or hostile figure cannot become a
  five-figure charge.

### What's fixed

- **A currency is not always divided by a hundred.** `amount_cent` is minor units and `amount()`
  hard-coded two decimals. The Japanese yen has none and the Tunisian dinar three, so 1.000 ¥ went
  to the provider as either ten times or a hundredth of the price. `Support\Money` knows the
  zero- and three-decimal currencies; two remains the default, because a table of every ISO 4217
  code is one nobody maintains.

- **The return URL is checked against this application.** No shipped code path feeds it from a
  request, so this was never a hole in the addons — it was a trapdoor for hosts: an application
  passing `$request->input('return')` through would build an open redirect, and one with unusually
  good cover, because it sits behind a real and successful payment. An external target is now
  dropped rather than refused: the buyer has paid by then, and failing the checkout over a bad
  return address would take their money and show them an error.

  Approach taken from `thomasvantuycom/statamic-mollie` (MIT, checked at the repository).

## 1.10.0

### What's new

- **Refunds are recorded, and a full one withdraws the access.** Until now the refund happened in the
  provider's dashboard, nothing here heard about it, and somebody who was repaid kept their course
  indefinitely. The sibling has had `revoke()` with a mandatory reason all along — nobody called it.

  `Refunds::record()` notes an **amount and a time**, never a status: an order half repaid is still a
  paid order, and a status forced to choose would be wrong about the other half. Idempotent per the
  provider's refund id, because "the customer was refunded three times" is the kind of number that
  ends up in an annual return.

  A **full** refund revokes every product line of the order. A **partial** one does not: half the
  money back is not half a course, and there is no honest way to withdraw half an access — so it is
  recorded and left to a person.

  Verified against the real entitlements addon, not a stand-in.

- **`payments:prune-unpaid`** deletes checkouts that were started and never paid, after a number of
  days the site names (`prune_unpaid_after_days`, off by default). A paid order carries a retention
  obligation; an abandoned checkout carries the opposite. Deleted rather than anonymised — an
  anonymised record with no purpose is still a record.

  Everything paid, fulfilled, refunded or in a final status is left alone, as is anything inside a
  running reminder sequence: an automation whose trigger vanishes underneath it fails halfway through.

## 1.9.0

### What's new

- **The two facts an invoice needs, recorded while they still exist.** Neither can be reconstructed
  later, which is why they land here rather than in an invoicing addon: every real sale that happens
  before this is a row that can never be invoiced correctly.

  **`payments.country`** and `country_source` — the buyer's country, frozen at checkout, normalised
  to ISO 3166-1 alpha-2. Anything else is dropped rather than stored: a column that holds
  "Deutschland", "DE" and "de" is one nobody can compute a rate from, and a wrong rate looks like an
  answer. Where the checkout has none, fulfilment fills the gap from the provider — which is the
  better evidence anyway, since it comes from the card issuer.

  **`payment_items.discount_cent`** — the share of the discount that fell on each line, distributed
  proportionally to line value. From a single total, a voucher across a 7% line and a 19% line
  cannot be split, and the invoice is then not visibly wrong but indeterminate. Rounding is a named
  rule, not a hope: integer division, leftover cents to the largest lines first, so the parts always
  add up to the whole. A percentage voucher and the amount it produces split identically — which is
  what makes the rule safe to apply after the fact.

  Existing rows keep `null` and `0`. That is the honest state.

## 1.8.0

### What's new

- **A subscription now keeps its entitlement in step.** `SubscriptionRenewed` pushes the window to
  the provider's own `next_payment_at`; `SubscriptionCancelled` and `SubscriptionEnded` close an
  open-ended grant at the end of the paid period. Until now every installation wrote these three
  listeners itself.

  Each rule is deliberately not the obvious one. A renewal calls the sibling's `renew()`, not
  `grant()` — that call refuses to widen an existing window on purpose, so once a month would mean
  twelve grants a year and "does this person have access" would become an aggregation. Cancelling
  **closes** rather than revokes: somebody who cancels has paid for the period they are in. And a
  renewal without a date from the provider changes nothing and logs why — a guessed end is a grant
  that stops too early or too late, and the customer finds out first.

  Requires `statamic-entitlements` 1.1. Against an older sibling the bridge stays quiet rather than
  writing the wrong thing.

  Covered twice: once against a stand-in as strict as the real class, and once **against the sibling
  itself** — three cycles, one entitlement, ending on the third date. The last time this bridge was
  tested only against a stand-in, it had never worked on a single real installation.

## 1.7.0

### What's new

- **Abandoned checkouts.** `payments:sweep-abandoned` announces every checkout that was started and
  left unpaid past a waiting period, as `CheckoutAbandoned`, once each. With `statamic-automations`
  installed the trigger **Checkout Abandoned** appears under Payments and needs no code.

  Once-only is claimed with a conditional update on a new `abandoned_notified_at` column, the same
  way fulfilment and failure already are: the sweep runs on a schedule and may overlap itself, and a
  reminder arriving twice is a support ticket nobody can reproduce. A payment that arrives afterwards
  clears the claim, so a sequence can end on `PaymentPaid`.

  **Off by default, and that is not caution about the code.** The address on an unfinished checkout
  was given to complete a purchase, not to receive advertising.

## 1.6.0 — 2026-08-25

### Fixed — the entitlements bridge had never once worked

The bridge handed the buyer's **email string** to `statamic-entitlements`, which
refuses a bare string on purpose: a grant belongs to a `(type, id)` subject so it
can outlive the record it points at. So every paid order on a real installation
logged *"the entitlements bridge failed"* and granted nothing.

Built, wired, documented, tested — and never working, because the tests bound a
stub that accepted anything. A mock that says yes to everything proves you made
a call, not that the call was accepted. Found by installing both addons side by
side and paying with a real card.

The bridge now passes a `SubjectReference('email', …)`, falling back to the old
string for an older sibling. `statamic-entitlements` is a dev dependency of this
package **because of the test**: a skipped test is what let this through.

### New — the webhook URL is configurable

A provider checks that a webhook URL is reachable from *its* side before it will
create a payment, so a developer on `localhost` cannot check out at all. Mollie
answers 422 and the checkout is refused.

- `webhook_url` as a string overrides the route: a tunnel's address goes there.
- `false` omits it, and the status has to be pulled instead —
  `Fulfilment::handle($providerId)` is the same method the webhook route calls.
  Fine for a demo, **wrong for production**, and the config comment says so.

### Changed

- `$actions` and `$scopes` are no longer declared: core discovers `src/Actions/`
  and `src/Scopes/`, and an explicit list goes stale the moment somebody adds a
  class.

## 1.5.0 — 2026-08-25

### Being charged again, on a rhythm

**One mechanism, three faces.** A subscription runs until somebody stops it, a payment plan stops
counting, and a trial starts late. Not three features: a plan is a subscription with an end, and
building them apart would have meant three cancellation paths and three ways to get the last
instalment wrong.

- `Subscriptions::start()` takes a first payment, and the agreement is created **only after the
  webhook confirms it** — a mandate is what a provider needs, and a payment is what leaves one.
- Every cycle after that is an ordinary `Payment`: same `PaymentPaid`, same one-time claim. A
  subscription therefore grants access every month without any listener knowing subscriptions exist.
- A cycle the provider charged on its own gets a row and a line, built from the **agreement** and
  never from the webhook.
- `SubscriptionStarted`, `SubscriptionRenewed`, `SubscriptionCancelled`, `SubscriptionEnded` and
  `SubscriptionStartFailed`.
- A **Subscriptions** utility screen: both faces in one listing, a read-only detail with the payments
  made against each agreement, and cancelling as a row and bulk action.

**A trial is honest about its trade.** Mollie cannot store a card without charging something — no
SetupIntent, no zero authorisation. So `trial_amount_cent` says what the trial charges, and a site
that sets it to nothing gets no card and a buyer who has to come back.

### Found by a reviewer, and worth naming

- **The provider call was inside a database transaction.** Anything failing after it rolled the local
  row back while the provider kept a running subscription: somebody charged every month, forever,
  with no row here and no alarm — a cycle for an unknown agreement is indistinguishable from a stray
  webhook. Now the row is committed first and the event fires after, the pattern `Checkout` and
  `FollowUp` already follow.
- **`add('1 month')` on 31 January lands on 3 March.** February is skipped and the provider bills on
  the 3rd for ever after. Measured. Months are now clamped to the end of one.
- The provider is asked how an agreement is doing on every cycle, so a suspension after failed
  charges reaches the row.
- A straggler no longer ends a finished plan twice.
- A cycle carries a `PaymentItem`, so reports built over lines stop leaving out all recurring revenue.

### Found by looking at the screen

- **The Control Panel toasts everything green.** A returned value is toasted as success, and a thrown
  exception becomes `success: false`, which is *also* toasted green. A refused cancellation therefore
  arrived with a tick. The action now pushes `Toast::error()` and returns `['message' => false]`.
- Sorting by "next charge" pulled cancelled agreements (NULL) to the top.

## 1.4.0 — 2026-08-25

### What's new

- **A product may cost zero.** The provider is never called; the payment is marked paid and fulfilled
  on the spot, through the same one-time claim and the same `PaymentPaid` event, so a listener that
  grants access cannot tell the difference.
- **`Discount`** — an optional fourth argument to `Checkout::start()`, for a total lower than its
  lines. This addon still knows nothing about coupons: what a code is worth belongs to pricing, and
  pricing lives in `statamic-offers`. What lives here is `discount_code` and `discount_cent` on the
  payment, so an old receipt keeps saying what came off after the coupon has expired or changed.
- The discount is clamped: never more than the total, never negative. A bug upstream should cost a
  wrong price, not a payment the provider rejects.

### Changed

- `Catalogue::find()` now accepts `amount_cent => 0`. A **missing or mistyped** price is still
  refused — `null`, a negative number and `'19,00'` all still return nothing. `0` is a statement;
  those are mistakes, and a mistake must not become a giveaway. The test that asserted zero was
  unsellable has been changed to say so, not deleted.

## 1.3.0

### What's new

- **`Catalogue::extend()`** — a seam another addon can contribute priced things through.
  `goldnead/statamic-offers` uses it so that an upsell with its own price resolves like any other
  product, and every guard in here applies to it unchanged. **The configured catalogue always wins**:
  an addon may add, never reprice what the site has already decided.
- **`Checkout::start(..., $returnUrl)`** — where the provider sends the buyer back to. A funnel
  passes its own page, because a buyer who returns outside the flow they were walking has been
  dropped halfway through a purchase, and whatever was meant to follow the sale never happens.


## 1.2.0

### What's new

- **A payment carries lines, not one product.** An order bump — a checkbox at
  checkout adding a second item — is now one payment with two lines:
  `start(['noten-paket', 'uebungsblaetter'])`, or with quantities
  `start(['noten-paket' => 1, 'uebungsblaetter' => 3])`. The total is their sum,
  each line keeps the name it was sold under, and a line is never a second
  payment.
  **All or none:** a handle that is not in the catalogue refuses the whole
  checkout instead of quietly dropping the line, and two currencies in one
  payment are refused for the same reason.
  Done now rather than later on purpose: the schema change costs nothing while
  the addon has no installs, and would be a migration on other people's servers
  afterwards.
- **Follow-up offers**, off by default. An offer shown after a payment, charged
  without asking for card details a second time. `docs/follow-up-offers.md` is
  the whole story, and most of it is not technical: in Germany a follow-up order
  still needs its own unambiguously labelled button with the essential details
  directly above it. What is saved is the card number, **not** the consent.
- The offer disappears once taken. A second click, a double submit, a reloaded
  confirmation — all of them would otherwise charge again for the same thing. A
  *refused* charge does not count as taken.
- A follow-up is never treated as paid on acceptance. A recurring charge is
  accepted now and settled later; only the webhook decides, exactly as at
  checkout.
- The entitlements bridge grants **every** paid line, not only the first. A bump
  the buyer ticked and paid for is as bought as the thing they came for.

### What's fixed

- A payment's lines are deleted with it even where the database does not enforce
  the foreign key — which on SQLite it quietly does not. Orphaned lines would
  have counted towards every revenue report ever run.


## 1.1.0

### What's new

- **A screen in the Control Panel.** Utilities → Payments: when, what, how much, paid, **fulfilled**,
  and who bought it. Built on core's `Listing`, so it behaves like the rest of the CP.
- The column that earns the screen is `Fulfilled`, and the filter *Paid, not fulfilled* narrows the
  list to the one case worth chasing: money arrived, nothing delivered. Mollie cannot answer that
  question; only the site can.
- Status and fulfilment are real Statamic filters, so they show a badge, survive sorting and paging,
  and can be saved as a view. A query parameter of my own would have been dropped by the listing
  after the first fetch.
- Read-only. Refunds and disputes stay at Mollie, where the record is complete.
- Access is the `access payments utility` permission, registered by core along with the screen.
- CI now rebuilds the committed Control Panel bundle and fails if it differs from the sources.


## 1.0.0

Initial release. Mollie checkout behind a provider-agnostic seam, a webhook that trusts nothing in
the request, fulfilment that runs exactly once, and two events.
