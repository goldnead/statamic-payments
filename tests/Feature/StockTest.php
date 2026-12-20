<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\HoldsStock;
use Goldnead\StatamicPayments\Events\CheckoutAbandoned;
use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\StockUnavailableAfterPayment;
use Goldnead\StatamicPayments\Gateways\StripeGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Support\Abandonment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\CheckoutRejected;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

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

    private function order(): Payment
    {
        return $this->checkout->start('cd', shipping: $this->pickup)->payment;
    }

    private function pay(Payment $payment): void
    {
        $this->gateway->markPaid($payment->provider_id);
        app(Fulfilment::class)->handle($payment->provider_id);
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
    public function active_grandchild_is_reused_from_the_original_link(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $a = $this->order();
        $b = $this->checkout->resume($a)->payment;
        $c = $this->checkout->resume($b);
        $again = $this->checkout->resume($a);
        $this->assertSame($c->payment->id, $again->payment->id);
        $this->assertSame($c->checkoutUrl, $again->checkoutUrl);
        $this->assertSame($c->payment->id, $this->stock->held());
    }

    #[Test]
    public function expired_resume_transfers_the_last_unit_from_a_descendant(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        $a = $this->order();
        $b = $this->checkout->resume($a)->payment;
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
        $this->stock->refuse = true;
        $this->assertNull($this->checkout->resume($a));
        $this->assertSame('held', $a->fresh()->stock_status);
        $this->assertSame($a->id, $this->stock->held());
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    public function commit_failure_preserves_paid_at_across_retry(): void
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
        $paid = $payment->fresh();
        $this->assertNotNull($paid->paid_at);
        $this->assertTrue($paid->isPaid());
        $this->assertTrue($paid->meta['stock_commit_pending']);
        $this->travel(5)->minutes();
        $this->assertNull($payment->fresh()->fulfilled_at);
        $this->assertSame($payment->id, $this->stock->held());
        $this->stock->failCommit = false;
        $this->pay($payment);
        $this->assertEquals($paid->paid_at, $payment->fresh()->paid_at);
        $this->assertArrayNotHasKey('stock_commit_pending', $payment->fresh()->meta);
        $this->assertSame('committed', $payment->fresh()->stock_status);
    }

    #[Test]
    public function sweep_keeps_paid_hold_until_catch_up(): void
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
        app(Abandonment::class)->sweep($payment->created_at->copy()->addDays(3));
        $this->assertSame($payment->id, $this->stock->held());
        $this->stock->failCommit = false;
        $this->artisan('payments:stock-catch-up')->assertSuccessful();
        $this->assertSame('committed', $payment->fresh()->stock_status);
    }

    #[Test]
    public function free_commit_failure_can_be_caught_up(): void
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
        $this->assertTrue($payment->isPaid());
        $this->assertNotNull($payment->paid_at);
        $this->assertTrue($payment->meta['stock_commit_pending']);
        $this->stock->failCommit = false;
        $this->artisan('payments:stock-catch-up --dry-run')->assertSuccessful();
        $this->assertSame(1, $this->stock->commits);
        $this->artisan('payments:stock-catch-up')->assertSuccessful();
        $this->assertSame('committed', $payment->fresh()->stock_status);
        $this->assertNotNull($payment->fresh()->fulfilled_at);
    }

    #[Test]
    public function stripe_conflict_keeps_stock_but_validation_refusal_releases_it(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        Http::fake([
            'api.stripe.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'conflict']], 409)
                ->push(['error' => ['message' => 'invalid']], 400),
        ]);
        $this->checkout = new Checkout(new StripeGateway('test', 'https://api.stripe.com'), app(Catalogue::class));
        foreach (['held', 'released'] as $status) {
            try {
                $this->order();
                $this->fail();
            } catch (\RuntimeException $error) {
                $this->assertSame($status, Payment::latest('id')->first()->stock_status);
            }
            app(Abandonment::class)->sweep(now()->addDays(4));
        }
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
            app(Abandonment::class)->sweep(now()->addDays(4));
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
    public function only_definitive_creation_errors_release_stock(): void
    {
        $this->app->instance(HoldsStock::class, $this->stock);
        foreach (['released' => new CheckoutRejected('validation', 422), 'held' => new ProviderUnavailable] as $status => $error) {
            $this->gateway->whileCalling = fn () => throw $error;
            try {
                $this->order();
                $this->fail();
            } catch (\Throwable $e) {
                $this->assertSame($error, $e);
            }
            $this->assertSame($status, Payment::orderByDesc('id')->first()->stock_status);
        }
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
        $payment = $this->order();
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
        $rows = DB::table('fake_stock')->where('payment_id', $payment->id)->update(['sold' => 1]);
        if ($this->failCommit) {
            throw new \RuntimeException('commit');
        }

        return $rows > 0;
    }
}
