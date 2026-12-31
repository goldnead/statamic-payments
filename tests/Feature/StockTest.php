<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Events\CheckoutAbandoned;
use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\StockUnavailableAfterPayment;
use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Gateways\StripeGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\Abandonment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\CheckoutGuard;
use Goldnead\StatamicPayments\Support\Discount;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\Refunds;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicPayments\Support\Stock;
use Goldnead\StatamicPayments\Support\Subscriptions;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CancelPaymentRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class StockTest extends TestCase
{
    private Checkout $checkout;

    private Shipping $pickup;

    private FakeStock $stock;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'statamic-payments.products.cd' => ['type' => 'physical', 'amount_cent' => 1000],
            'statamic-payments.products.audio' => ['amount_cent' => 200],
            'statamic-payments.products.pack' => ['amount_cent' => 1200, 'products' => ['audio', 'cd']],
            'statamic-payments.abandoned.enabled' => false,
        ]);
        $this->checkout = app(Checkout::class);
        $this->pickup = new Shipping('pickup', 'Abholung', 0, false);
        $this->stock = new FakeStock;
    }

    /** @param  array<string, string>  $buyer */
    private function order(array $buyer = [], string $product = 'cd'): Payment
    {
        return $this->checkout->start($product, $buyer, shipping: $this->pickup)->payment;
    }

    private function pay(Payment $payment): void
    {
        $this->gateway->markPaid($payment->provider_id);
        app(Fulfilment::class)->handle($payment->provider_id);
    }

    private function physicalSubscription(): Subscription
    {
        config([
            'statamic-payments.products.cd.interval' => '1 month',
            'statamic-payments.follow_up.collect_mandate' => true,
        ]);
        $first = app(Subscriptions::class)->start('cd', ['email' => 'buyer@example.com'], shipping: $this->pickup);
        $this->pay($first->payment);
        $this->app->instance(HoldsStock::class, $this->stock);

        return Subscription::sole();
    }

    #[Test]
    public function physical_cycle_books_once_even_on_redelivery(): void
    {
        $subscription = $this->physicalSubscription();
        $id = $this->gateway->arrive('cd', 1000, $subscription->provider_id);
        $payment = app(Fulfilment::class)->handle($id);
        app(Fulfilment::class)->handle($id);

        $this->assertSame([[['handle' => 'cd', 'quantity' => 1]]], $this->stock->requests);
        $this->assertSame('committed', $payment->stock_status);
        $this->assertSame(1, $this->stock->commits);
        $this->assertSame(1, $subscription->fresh()->times_charged);
    }

    #[Test]
    public function physical_cycle_survives_refused_hold(): void
    {
        $this->stock->refuse = true;
        $this->assertUnavailableCycle();
        $this->assertCount(1, $this->stock->requests);
        $this->assertSame(0, $this->stock->commits);
    }

    #[Test]
    public function physical_cycle_survives_refused_commit(): void
    {
        $this->stock->refuseCommit = true;
        $this->assertUnavailableCycle();
        $this->assertSame(1, $this->stock->commits);
    }

    private function assertUnavailableCycle(): void
    {
        $subscription = $this->physicalSubscription();
        Event::fake([StockUnavailableAfterPayment::class, PaymentPaid::class]);
        $id = $this->gateway->arrive('cd', 1000, $subscription->provider_id);
        $payment = app(Fulfilment::class)->handle($id);
        app(Fulfilment::class)->handle($id);

        $this->assertSame('unavailable', $payment->stock_status);
        $this->assertTrue($payment->meta['stock_unavailable']);
        Event::assertDispatchedTimes(StockUnavailableAfterPayment::class, 1);
        Event::assertDispatched(PaymentPaid::class, fn ($event) => $event->payment->meta['stock_unavailable']);
        $this->assertSame(Subscription::STATUS_ACTIVE, $subscription->refresh()->status);
        $this->assertSame(1, $subscription->times_charged);
        $this->assertSame($subscription->id, $payment->subscription_id);
    }

    #[Test]
    public function checkout_preserves_unavailable_webhook_during_provider_call(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $this->gateway->whileCalling = function (array $payload) {
            Stock::release(Payment::findOrFail($payload['metadata']['payment_id']));
            $this->gateway->knows('tr_1', Payment::STATUS_PAID, $payload['metadata']);
            app(Fulfilment::class)->handle('tr_1');
        };

        $payment = $this->order()->refresh();
        $this->assertTrue($payment->meta['stock_unavailable']);
        $this->assertSame('unavailable', $payment->stock_status);
        $this->assertSame(Payment::STATUS_PAID, $payment->status);
        $this->assertSame('https://checkout.example/tr_1', $payment->meta['checkout_url']);
    }

    #[Test]
    public function single_offer_inherits_price_protection(): void
    {
        config([
            'statamic-payments.products.cd.price_bound' => true,
            'statamic-payments.products.offer:cd' => ['type' => 'physical', 'product' => 'cd', 'amount_cent' => 1000],
        ]);
        $payment = $this->checkout->start('offer:cd', discount: new Discount('SAVE', 500), shipping: $this->pickup)->payment;

        $this->assertSame(1000, $payment->amount_cent);
        $this->assertNull($payment->discount_code);
        $this->assertTrue($payment->items()->where('kind', PaymentItem::KIND_PRIMARY)->sole()->meta['price_bound']);
    }

    private function failedListener(): Payment
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();
        Event::listen(PaymentPaid::class, function () {
            throw new \RuntimeException('listener');
        });
        try {
            $this->pay($payment);
            $this->fail('Expected listener failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('listener', $error->getMessage());
        }

        $this->assertNull($payment->refresh()->fulfilled_at);
        $this->assertNotNull($payment->paid_at);

        return $payment;
    }

    #[Test]
    public function provider_failure_after_listener_error_is_announced_once(): void
    {
        $payment = $this->failedListener();
        Event::fake([PaymentFailed::class]);
        $this->gateway->markStatus($payment->provider_id, Payment::STATUS_FAILED);
        app(Fulfilment::class)->handle($payment->provider_id);
        app(Fulfilment::class)->handle($payment->provider_id);

        $this->assertSame(Payment::STATUS_FAILED, $payment->refresh()->status);
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        $this->assertSame('committed', $payment->stock_status);
        $this->assertSame(0, $this->stock->releases);
    }

    #[Test]
    public function successful_retry_resets_paid_at_without_rebooking(): void
    {
        $payment = $this->failedListener();
        Event::fake([PaymentPaid::class]);
        $this->travel(5)->minutes();
        $this->pay($payment);
        $retry = $payment->fresh();
        $this->assertTrue($retry->paid_at->gt($payment->paid_at));
        $this->assertTrue($retry->paid_at->eq($retry->fulfilled_at));
        $this->assertSame(1, $this->stock->commits);
    }

    #[Test]
    public function legacy_live_checkout_override_still_runs(): void
    {
        $checkout = new class($this->gateway, app(Catalogue::class)) extends Checkout
        {
            public bool $called = false;

            protected function liveCheckout(string $checkoutKey): ?Payment
            {
                $this->called = true;

                return parent::liveCheckout($checkoutKey);
            }
        };
        $checkout->start('cd', ['email' => 'buyer@example.com'], shipping: $this->pickup);
        $this->assertTrue($checkout->called);
    }

    #[Test]
    public function offers_share_the_same_variant(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        foreach (['offer:first', 'offer:second'] as $handle) {
            config(['statamic-payments.products.'.$handle => ['amount_cent' => 1000, 'type' => 'physical', 'product' => 'shirt-m']]);
        }
        $this->assertNotNull($this->checkout->start('offer:first', shipping: $this->pickup));
        $this->assertNull($this->checkout->start('offer:second', shipping: $this->pickup));
        $this->assertSame(['shirt-m', 'shirt-m'], array_column(array_merge(...$this->stock->requests), 'handle'));
    }

    #[Test]
    public function expired_resume_transfers_the_last_unit_from_a_descendant(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $a = $this->order();
        $this->travel(61)->minutes();
        $b = $this->checkout->resume($a)->payment;
        $this->travel(61)->minutes();
        $c = $this->checkout->resume($b)->payment;
        $this->travel(61)->minutes();
        $next = $this->checkout->resume($a)->payment;
        $this->assertSame('released', $c->fresh()->stock_status);
        $this->assertSame($next->id, $this->stock->held());
    }

    #[Test]
    public function failed_transfer_restores_the_original_hold(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $a = $this->order();
        $this->travel(61)->minutes();
        $this->stock->refuse = true;
        $this->assertNull($this->checkout->resume($a));
        $this->assertSame('held', $a->fresh()->stock_status);
        $this->assertSame($a->id, $this->stock->held());
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    public function resume_from_sibling_transfers_stock_and_late_payment_is_unavailable(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $a = $this->order();
        $this->travel(61)->minutes();
        $b = $this->checkout->resume($a)->payment;
        $this->travel(61)->minutes();
        $c = $this->checkout->resume($a)->payment;
        $this->assertSame($a->id, $c->meta['resumed_from']);
        $this->assertNotSame($b->id, $c->id);
        $next = $this->checkout->resume($b)->payment;
        $this->assertSame($b->id, $next->meta['resumed_from']);
        $this->assertSame('released', $c->fresh()->stock_status);
        $this->assertCount(4, $this->stock->requests);
        $this->pay($c);
        $this->assertTrue($c->fresh()->meta['stock_unavailable']);
        $this->assertSame($next->id, $this->stock->held());
    }

    private function failedBooking(): Payment
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();
        $this->stock->failCommit = true;
        try {
            $this->pay($payment);
            $this->fail();
        } catch (\RuntimeException $e) {
            $this->assertSame('commit', $e->getMessage());
        }
        $this->stock->failCommit = false;
        $this->assertSame($payment->status, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->paid_at);
        $this->assertNull($payment->fresh()->fulfilled_at);
        $this->assertSame($payment->id, $this->stock->held());

        return $payment;
    }

    #[Test]
    public function commit_failure_rolls_back_claim_and_retry_books_once(): void
    {
        Event::fake([PaymentPaid::class]);
        $payment = $this->failedBooking();
        Event::assertNotDispatched(PaymentPaid::class);
        $this->pay($payment);
        $this->pay($payment);
        $this->assertSame(2, $this->stock->commits);
        $this->assertSame('committed', $payment->fresh()->stock_status);
        Event::assertDispatchedTimes(PaymentPaid::class, 1);
    }

    #[Test]
    public function full_refund_before_retry_leaves_hold_for_sweep(): void
    {
        $payment = $this->failedBooking();
        app(Refunds::class)->record($payment, $payment->amount_cent, 'ref_1');
        $this->pay($payment);
        $this->assertNull($payment->fresh()->fulfilled_at);
        $this->assertSame($payment->id, $this->stock->held());
        app(Abandonment::class)->sweep(now()->addDays(3));
        $this->assertNull($this->stock->held());
        $this->assertSame(1, $this->stock->releases);
    }

    #[Test]
    public function chargeback_before_retry_leaves_hold_for_sweep(): void
    {
        $payment = $this->failedBooking();
        app(Chargebacks::class)->record($payment, 'cb_1');
        $this->pay($payment);
        $this->assertNull($payment->fresh()->fulfilled_at);
        $this->assertSame($payment->id, $this->stock->held());
        app(Abandonment::class)->sweep(now()->addDays(3));
        $this->assertNull($this->stock->held());
        $this->assertSame(1, $this->stock->releases);
    }

    #[Test]
    public function free_commit_failure_leaves_unpaid_hold_for_sweep(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        config(['statamic-payments.products.cd.amount_cent' => 0]);
        $this->stock->failCommit = true;
        try {
            $this->order();
            $this->fail();
        } catch (\RuntimeException $e) {
            $this->assertSame('commit', $e->getMessage());
        }
        $payment = Payment::sole();
        $this->assertSame($payment->id, $this->stock->held());
        $this->assertFalse($payment->isPaid());
        $this->assertNull($payment->paid_at);
        $this->assertNull($payment->fulfilled_at);
        app(Abandonment::class)->sweep($payment->created_at->copy()->addDays(3));
        $this->assertNull($this->stock->held());
    }

    #[Test]
    public function stripe_refusal_leaves_stock_held_until_orphan_timeout(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'invalid']], 400)]);
        $this->checkout = new Checkout(new StripeGateway('test', 'https://api.stripe.com'), app(Catalogue::class));
        try {
            $this->order();
            $this->fail();
        } catch (\RuntimeException) {
            Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key'));
        }

        $payment = Payment::sole();
        $this->assertSame($payment->id, $this->stock->held());
        config(['statamic-payments.stock.orphan_minutes' => 12]);
        app(Abandonment::class)->sweep($payment->created_at->copy()->addMinutes(12));
        $this->assertSame($payment->id, $this->stock->held());
        app(Abandonment::class)->sweep($payment->created_at->copy()->addMinutes(13));
        $this->assertNull($this->stock->held());
    }

    /** @var array{status:string, payment_status:string} What Stripe says about the checkout right now. */
    private array $session = ['status' => 'open', 'payment_status' => 'unpaid'];

    private bool $stripeDown = false;

    /** @param  array<string, string>  $buyer */
    private function stripeOrder(array $buyer = [], string $product = 'cd'): Payment
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($this->stripeDown) {
                return Http::response([], 503);
            }
            if (str_ends_with($request->url(), '/expire')) {
                if ($this->session['status'] !== 'open') {
                    return Http::response(['error' => ['message' => 'This session is not open.']], 400);
                }
                $this->session['status'] = 'expired';
            }

            return Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.test/1'] + $this->session);
        });
        $stripe = new StripeGateway('test', 'https://api.stripe.com');
        $this->app->instance(PaymentGateway::class, $stripe);
        $this->checkout = new Checkout($stripe, app(Catalogue::class));

        return $this->order($buyer, $product);
    }

    /** @return array<string, array{string, string}> */
    public static function submittedAtStripe(): array
    {
        return [
            'paid in the other tab, webhook late' => ['paid', 'already_paid'],
            'a direct debit that is settling' => ['unpaid', 'still_open'],
        ];
    }

    #[Test]
    #[DataProvider('submittedAtStripe')]
    public function a_repeated_order_starts_no_second_payment(string $paymentStatus, string $reason): void
    {
        $buyer = ['email' => 'buyer@example.org'];
        $earlier = $this->stripeOrder($buyer);
        $this->session = ['status' => 'complete', 'payment_status' => $paymentStatus];
        $this->travel(Checkout::REUSE_MINUTES + 1)->minutes();

        $this->assertNull($this->checkout->start('cd', $buyer, shipping: $this->pickup, replaces: [$earlier]));
        $this->assertSame(CheckoutGuard::message($reason), $this->checkout->refusal());
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    #[TestWith(['cd'])]
    #[TestWith(['audio'])]
    public function a_settling_order_stays_one_payment_however_it_is_repeated(string $product): void
    {
        $buyer = ['email' => 'buyer@example.org', 'name' => 'Ada'];
        $this->stripeOrder($buyer, $product);
        $this->session = ['status' => 'complete', 'payment_status' => 'unpaid'];

        // The rows as a shop reads them, fresh for every attempt.
        $repeat = function (array $buyer, ?string $from = null) use ($product): void {
            $this->travel(Checkout::REUSE_MINUTES + 1)->minutes();
            $this->assertNull($this->checkout->start($product, $buyer, shipping: $this->pickup, cancelUrl: $from, replaces: Payment::all()));
            $this->assertSame(CheckoutGuard::message('still_open'), $this->checkout->refusal());
            $this->assertSame(1, Payment::count());
        };

        $repeat($buyer);
        $repeat($buyer);
        $repeat($buyer, '/kasse?von=mail');
        $repeat(['name' => 'Ada Lovelace'] + $buyer);

        // The reservation ends after days, a direct debit can take longer.
        Stock::release(Payment::sole());
        $repeat($buyer);
    }

    #[Test]
    public function an_order_the_provider_keeps_open_leads_back_to_its_checkout_every_time(): void
    {
        $buyer = ['email' => 'buyer@example.org'];
        $first = $this->order($buyer, 'audio');
        $repeat = function (array $buyer, string $from): ?Payment {
            $this->travel(Checkout::REUSE_MINUTES + 1)->minutes();

            return $this->checkout->start('audio', $buyer, shipping: $this->pickup, cancelUrl: $from, replaces: Payment::all())?->payment;
        };

        foreach (['/kasse', '/kasse', '/kasse?von=mail'] as $from) {
            $this->assertSame($first->id, $repeat($buyer, $from)?->id);
        }

        // Nobody can close it, but it can lapse by itself.
        $this->gateway->markStatus($first->provider_id, Payment::STATUS_EXPIRED);
        $second = $repeat($buyer, '/kasse');
        $this->assertNotSame($first->id, $second?->id);

        // A corrected name is frozen on the row, so it is a new purchase.
        $this->assertNotSame($second->id, $repeat(['name' => 'Ada'] + $buyer, '/kasse')?->id);
    }

    #[Test]
    #[TestWith(['cd'])]
    #[TestWith(['audio'])]
    public function an_order_the_provider_never_answered_is_asked_for_anew(string $product): void
    {
        $buyer = ['email' => 'buyer@example.org'];
        $this->stripeDown = true;
        rescue(fn () => $this->stripeOrder($buyer, $product), report: false);
        $first = Payment::sole();
        $this->assertSame(Payment::STATUS_INITIATED, $first->status);
        $this->stripeDown = false;

        // Nobody ever got an address to pay at, so the last copy is free again.
        $this->travel(Checkout::REUSE_MINUTES + 1)->minutes();
        Event::fake([PaymentFailed::class]);
        $again = $this->checkout->start($product, $buyer, shipping: $this->pickup, replaces: Payment::all())?->payment;
        $this->assertNotNull($again, (string) $this->checkout->refusal());
        $this->assertNotSame($first->id, $again->id);
        $this->assertSame($product === 'cd' ? $again->id : null, $this->stock->held());

        // Ended and announced like one that expired: that frees a coupon it holds.
        $this->assertSame(Payment::STATUS_EXPIRED, $first->refresh()->status);
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        Event::assertDispatched(PaymentFailed::class, fn ($event) => $event->payment->is($first));
    }

    #[Test]
    public function a_payment_that_moved_on_meanwhile_is_not_ended_as_unanswered(): void
    {
        $payment = $this->stripeOrder();
        Event::fake([PaymentFailed::class]);
        $stale = (clone $payment)->forceFill(['status' => Payment::STATUS_INITIATED]);

        $this->assertFalse(app(Fulfilment::class)->expireUnanswered($stale));
        $this->assertSame(Payment::STATUS_OPEN, $stale->status);
        $this->assertSame($payment->id, $this->stock->held());
        Event::assertNotDispatched(PaymentFailed::class);
    }

    #[Test]
    public function within_minutes_the_same_order_keeps_its_checkout(): void
    {
        $buyer = ['email' => 'buyer@example.org'];
        $earlier = $this->stripeOrder($buyer);

        $again = $this->checkout->start('cd', $buyer, shipping: $this->pickup, replaces: [$earlier]);
        $this->assertSame($earlier->id, $again->payment->id);
        $this->assertSame('open', $this->session['status']);
    }

    #[Test]
    public function an_attempt_refused_at_the_door_leaves_the_earlier_checkout_open(): void
    {
        $buyer = ['email' => 'buyer@example.org'];
        $earlier = $this->stripeOrder($buyer);
        $this->travel(Checkout::REUSE_MINUTES + 1)->minutes();

        config(['statamic-payments.protection.blocklist.emails' => ['buyer@example.org']]);
        $this->assertNull($this->checkout->start('cd', $buyer, shipping: $this->pickup, replaces: [$earlier]));
        $this->assertSame('open', $this->session['status']);
        $this->assertSame($earlier->id, $this->stock->held());

        // Only the door kept it: past the door it would have been closed.
        $this->assertTrue($this->checkout->close($earlier));
    }

    #[Test]
    public function closing_an_open_checkout_ends_it_at_stripe_and_frees_the_last_unit(): void
    {
        $payment = $this->stripeOrder();
        $this->assertSame($payment->id, $this->stock->held());

        $this->assertTrue($this->checkout->close($payment));

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/checkout/sessions/cs_test_1/expire'));
        $this->assertSame(Payment::STATUS_EXPIRED, $payment->fresh()->status);
        $this->assertSame('released', $payment->fresh()->stock_status);
        $this->assertNull($this->stock->held());
    }

    #[Test]
    public function closing_a_checkout_that_was_paid_meanwhile_fulfils_it_and_frees_nothing(): void
    {
        $payment = $this->stripeOrder();
        $this->session = ['status' => 'complete', 'payment_status' => 'paid'];
        Event::fake([PaymentPaid::class]);

        $this->assertFalse($this->checkout->close($payment));
        $this->assertFalse($this->checkout->close($payment->fresh()));

        Event::assertDispatchedTimes(PaymentPaid::class, 1);
        $this->assertTrue($payment->fresh()->isPaid());
        $this->assertSame('committed', $payment->fresh()->stock_status);
        $this->assertSame(1, $this->stock->commits);
    }

    #[Test]
    public function an_outage_while_closing_frees_nothing(): void
    {
        $payment = $this->stripeOrder();
        $this->stripeDown = true;

        try {
            $this->checkout->close($payment);
            $this->fail();
        } catch (ProviderUnavailable) {
            $this->assertSame($payment->id, $this->stock->held());
            $this->assertSame(Payment::STATUS_OPEN, $payment->fresh()->status);
        }
    }

    #[Test]
    public function a_checkout_no_gateway_can_close_stays_as_it_is(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();

        $this->assertFalse($this->checkout->close($payment));
        $this->assertSame($payment->id, $this->stock->held());
    }

    #[Test]
    public function mollie_decides_whether_a_checkout_can_be_closed(): void
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('Mollie v2 lacks the mock client');
        }
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();
        $payment->forceFill(['provider' => 'mollie', 'provider_id' => 'tr_example'])->save();
        $remote = fn (string $status) => MockResponse::ok([
            'resource' => 'payment', 'id' => 'tr_example', 'mode' => 'test', 'status' => $status,
            'amount' => ['value' => '10.00', 'currency' => 'EUR'],
            '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/payments/tr_example', 'type' => 'application/hal+json']],
        ]);

        // Not cancelable with this method: still payable, so still reserved.
        $this->app->instance(PaymentGateway::class, new MollieGateway(new MockMollieClient([
            CancelPaymentRequest::class => MockResponse::error(422, 'Unprocessable Entity', 'The payment cannot be cancelled'),
            GetPaymentRequest::class => $remote('open'),
        ])));
        $this->assertFalse($this->checkout->close($payment));
        $this->assertSame($payment->id, $this->stock->held());

        $this->app->instance(PaymentGateway::class, new MollieGateway(new MockMollieClient([
            CancelPaymentRequest::class => $remote('canceled'),
            GetPaymentRequest::class => $remote('canceled'),
        ])));
        $this->assertTrue($this->checkout->close($payment));
        $this->assertNull($this->stock->held());
    }

    #[Test]
    public function orphan_sweep_keeps_initiated_payment_with_checkout_url(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();
        $payment->forceFill(['status' => Payment::STATUS_INITIATED])->save();
        app(Abandonment::class)->sweep(now()->addHour());
        $this->assertSame($payment->id, $this->stock->held());
    }

    #[Test]
    public function conflict_and_ambiguous_creation_errors_keep_the_hold(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        foreach ([409, 429, 408, 0, 500] as $code) {
            $this->gateway->whileCalling = fn () => throw new \RuntimeException('creation', $code);
            try {
                $this->order();
                $this->fail();
            } catch (\RuntimeException $error) {
                $this->assertSame($code, $error->getCode());
            }
            $payment = Payment::latest('id')->first();
            $this->assertSame($payment->id, $this->stock->held());
            app(Abandonment::class)->sweep($payment->created_at->copy()->addMinutes(30));
            $this->assertSame($payment->id, $this->stock->held());
            app(Abandonment::class)->sweep($payment->created_at->copy()->addMinutes(31));
            $this->assertNull($this->stock->held());
        }
    }

    #[Test]
    public function sweep_continues_after_release_failure(): void
    {
        Event::fake([CheckoutAbandoned::class]);
        config(['statamic-payments.abandoned.enabled' => true,
            'statamic-payments.abandoned.capture' => 'always',
            'statamic-payments.products.shirt' => ['type' => 'physical', 'amount_cent' => 1000]]);
        $this->app->instance(HoldsStock::class, $this->stock);
        $first = $this->order();
        $second = $this->checkout->start('shirt', shipping: $this->pickup)->payment;
        $this->stock->failRelease = $first->id;
        app(Abandonment::class)->sweep(now()->addDays(4));
        $this->assertSame('held', $first->fresh()->stock_status);
        $this->assertSame('released', $second->fresh()->stock_status);
        Event::assertDispatchedTimes(CheckoutAbandoned::class, 2);
    }

    #[Test]
    public function unavailable_event_retries_until_listener_succeeds(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();
        $this->stock->release($payment);
        $calls = 0;
        Event::listen(StockUnavailableAfterPayment::class, function () use (&$calls) {
            if (++$calls === 1) {
                throw new \RuntimeException('listener');
            }
        });
        try {
            $this->pay($payment);
            $this->fail();
        } catch (\RuntimeException $error) {
            $this->assertSame('listener', $error->getMessage());
        }
        $this->assertTrue($payment->fresh()->meta['stock_event_pending']);
        $this->pay($payment);
        $this->pay($payment);
        $this->assertSame(2, $calls);
        $this->assertSame(1, $this->stock->commits);
        $this->assertArrayNotHasKey('stock_event_pending', $payment->fresh()->meta);
    }

    #[Test]
    public function enabling_stock_invalidates_unreserved_checkouts(): void
    {
        $start = fn () => $this->checkout->start('cd', ['email' => 'a@example.com'], shipping: $this->pickup)->payment;
        $first = $start();
        $this->app->instance(HoldsStock::class, $this->stock);
        $next = $start();
        $this->assertNotSame($first->id, $next->id);
        $this->assertSame('held', $next->stock_status);
        $this->assertSame($next->id, $start()->id);
    }

    #[Test]
    public function reuse_requires_matching_variants_and_active_holds(): void
    {
        $start = fn () => $this->checkout->start('cd', ['email' => 'a@example.com'], shipping: $this->pickup)->payment;
        $original = $start();
        $old = $this->checkout->resume($original)->payment;
        $this->app->instance(HoldsStock::class, $this->stock);
        $held = $this->checkout->resume($original)->payment;
        $this->assertNotSame($old->id, $held->id);
        $this->assertSame('held', $held->stock_status);
        config(['statamic-payments.products.cd.product' => 'other']);
        $this->assertNull($this->checkout->resume($original));
        $other = $start();
        $this->assertSame('held', $other->stock_status);
        config(['statamic-payments.products.cd.product' => 'third']);
        $this->assertNotSame($other->id, $start()->id);
    }

    #[Test]
    public function without_binding_physical_orders_still_work(): void
    {
        $original = $this->order();
        $payment = $this->checkout->resume($original)->payment;
        $this->assertNotSame($original->id, $payment->id);
        $this->assertSame($payment->id, $this->checkout->resume($original)->payment->id);
        $this->pay($payment);
        $this->assertTrue($payment->fresh()->isFulfilled());
        $this->assertNull($payment->fresh()->stock_status);
    }

    #[Test]
    public function last_unit_refuses_second_checkout_without_rows_or_gateway_call(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $this->order();
        $this->assertNull($this->checkout->start('cd', shipping: $this->pickup));
        $this->assertSame(__('statamic-payments::checkout.refused_stock'), $this->checkout->refusal());
        $this->assertStringContainsString('available', __('statamic-payments::checkout.refused_stock', [], 'en'));
        $this->assertStringContainsString('verfügbar', __('statamic-payments::checkout.refused_stock', [], 'de'));
        $this->assertSame(1, Payment::count());
        $this->assertSame(2, PaymentItem::count());
        $this->assertSame(1, $this->gateway->created);
    }

    #[Test]
    public function only_physical_bundle_contents_reach_stock_with_quantity(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $this->checkout->start('audio');
        $this->assertSame([], $this->stock->requests);
        $this->checkout->start(['audio' => 1, 'pack' => 2], shipping: $this->pickup);
        $this->assertSame([[['handle' => 'cd', 'quantity' => 2]]], $this->stock->requests);
    }

    #[Test]
    public function failure_releases_once_before_notification_and_resume_holds_again(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        Event::fake([PaymentFailed::class]);
        $payment = $this->order();
        $this->gateway->markStatus($payment->provider_id, Payment::STATUS_FAILED);
        app(Fulfilment::class)->handle($payment->provider_id);
        app(Fulfilment::class)->handle($payment->provider_id);
        Event::assertDispatched(PaymentFailed::class, fn ($event) => $event->payment->stock_status === 'released');
        $this->assertSame(1, $this->stock->releases);
        $new = $this->checkout->resume($payment->fresh())->payment;
        $this->assertSame($new->id, $this->stock->held());
    }

    #[Test]
    public function resume_transfers_active_hold_and_reuses_the_new_checkout(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $original = $this->order();
        $new = $this->checkout->resume($original)->payment;
        $this->assertSame('released', $original->fresh()->stock_status);
        $this->assertSame($new->id, $this->checkout->resume($original)->payment->id);
        $this->assertSame($new->id, $this->stock->held());
        $this->assertCount(2, $this->stock->requests);
    }

    #[Test]
    public function expiry_works_without_reminders_and_late_payment_cannot_take_another_hold(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        Event::fake([StockUnavailableAfterPayment::class, PaymentPaid::class]);
        $payment = $this->order();
        $sweep = app(Abandonment::class);
        $sweep->sweep($payment->created_at->copy()->addDays(3)->subSecond());
        $this->assertSame(0, $this->stock->releases);
        $sweep->sweep($payment->created_at->copy()->addDays(3));
        $this->assertSame(1, $this->stock->releases);
        $next = $this->order();
        $this->pay($payment);
        $this->pay($payment);
        $this->assertSame($next->id, $this->stock->held());
        $this->assertSame(0, $this->stock->commits);
        Event::assertDispatchedTimes(StockUnavailableAfterPayment::class, 1);
        Event::assertDispatched(PaymentPaid::class, fn ($event) => $event->payment->meta['stock_unavailable'] === true);
    }

    #[Test]
    public function command_respects_custom_duration_with_announcements_disabled(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        config(['statamic-payments.stock.hold_days' => 1]);
        $this->order();
        $this->travel(25)->hours();
        $this->artisan('payments:sweep-abandoned')->assertSuccessful();
        $this->assertSame(1, $this->stock->releases);
    }

    #[Test]
    public function duplicate_webhook_commits_once_before_paid(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        Event::fake([PaymentPaid::class]);
        $payment = $this->order();
        $this->pay($payment);
        $this->pay($payment);
        $this->assertSame(1, $this->stock->commits);
        Event::assertDispatched(PaymentPaid::class, fn ($event) => $event->payment->stock_status === 'committed');
    }

    #[Test]
    public function missing_provider_hold_marks_payment_unavailable(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $payment = $this->order();
        $this->stock->release($payment);
        $this->pay($payment);
        $this->assertTrue($payment->fresh()->meta['stock_unavailable']);
    }
}

final class FakeStock implements HoldsStock
{
    public array $requests = [];

    public int $commits = 0;

    public int $releases = 0;

    public bool $refuse = false;

    public ?int $failRelease = null;

    public bool $refuseCommit = false;

    public bool $failCommit = false;

    public function __construct()
    {
        DB::statement('CREATE TEMPORARY TABLE fake_stock (handle VARCHAR(191) PRIMARY KEY, payment_id INTEGER, sold INTEGER DEFAULT 0)');
    }

    public function held(): ?int
    {
        return DB::table('fake_stock')->where('sold', 0)->value('payment_id');
    }

    public function hold(Payment $payment, array $lines): bool
    {
        $this->requests[] = $lines;
        if ($this->refuse || array_sum(array_column($lines, 'quantity')) > 1) {
            return false;
        }

        return DB::table('fake_stock')->insertOrIgnore(['handle' => $lines[0]['handle'], 'payment_id' => $payment->id]) === 1;
    }

    public function release(Payment $payment): void
    {
        $this->releases++;
        if ($this->failRelease === $payment->id) {
            throw new \RuntimeException('release');
        }
        DB::table('fake_stock')->where('payment_id', $payment->id)->where('sold', 0)->delete();
    }

    public function commit(Payment $payment): bool
    {
        $this->commits++;
        if ($this->refuseCommit) {
            $this->release($payment);

            return false;
        }

        $rows = DB::table('fake_stock')->where('payment_id', $payment->id)->update(['sold' => 1]);
        if ($this->failCommit) {
            throw new \RuntimeException('commit');
        }

        return $rows > 0;
    }
}
