<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\Entitlements\Events\EntitlementGranted;
use Goldnead\Entitlements\Models\Entitlement;
use Goldnead\IdentityContracts\ServiceProvider;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Integrations\EntitlementsBridge;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Refunds;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * A full Stripe refund that arrives before fulfilment and fails afterwards.
 *
 * Every event goes through the real webhook, and access is the real
 * entitlements addon. Stripe is a small in-memory state behind `Http::fake()`.
 */
class StripeFailedRefundFulfilmentTest extends TestCase
{
    protected string $secret = 'whsec_synthetic';

    /** @var array<string, array{amount:int,status:string}> */
    private array $refunds = [];

    private bool $sessionDown = false;

    private bool $refundListDown = false;

    private bool $sessionMissing = false;

    private string $sessionStatus = 'complete';

    private string $paymentStatus = 'paid';

    private bool $windowHit = false;

    private int $subscriptionsCreated = 0;

    /** @var list<string> */
    private array $log = [];

    private Payment $payment;

    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [
            ServiceProvider::class,
            \Goldnead\BrandContext\ServiceProvider::class,
            \Goldnead\Entitlements\ServiceProvider::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('statamic-payments.stripe.key', 'sk_test_notARealKey');
        $app['config']->set('statamic-payments.stripe.webhook_secret', $this->secret);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-entitlements/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-brand-context/database/migrations');

        config([
            'statamic-payments.entitlements.enabled' => true,
            'statamic-payments.products.noten-paket.grants' => 'noten',
            'statamic-payments.products.raten' => [
                'name' => 'Raten', 'amount_cent' => 1900, 'interval' => '1 month', 'times' => 3, 'grants' => 'noten',
            ],
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->stripe($request));

        Event::listen(PaymentPaid::class, function () {
            $this->log[] = 'paid';
        });
        Event::listen(RefundReversed::class, function (RefundReversed $event) {
            $this->log[] = "reversed:{$event->reference}:{$event->amountCent}";
        });
        Event::listen(PaymentRefunded::class, function (PaymentRefunded $event) {
            $reference = DB::table('payment_refunds')->where('id', $event->refundId)->value('reference');
            $this->log[] = "refunded:{$reference}:{$event->amountCent}".($event->isFull ? ':full' : '');
        });

        $this->payment = $this->order();
    }

    private function order(array $values = []): Payment
    {
        return Payment::create($values + [
            'provider' => 'stripe', 'provider_id' => 'cs_test_1', 'product' => 'noten-paket',
            'amount_cent' => 1900, 'currency' => 'EUR', 'status' => Payment::STATUS_OPEN,
            'email' => 'kaeufer@example.com',
        ]);
    }

    /** What Stripe would answer right now. Null is a stray request and fails the test. */
    private function stripe(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/v1/checkout/sessions/cs_test_1') {
            if ($this->sessionMissing) {
                return Http::response(['error' => ['message' => 'No such checkout session']], 404);
            }

            return $this->sessionDown ? Http::response([], 503) : Http::response([
                'id' => 'cs_test_1', 'status' => $this->sessionStatus, 'payment_status' => $this->paymentStatus,
                'payment_intent' => ['id' => 'pi_test_1', 'payment_method' => ['id' => 'pm_test_1']],
            ]);
        }

        if ($path === '/v1/checkout/sessions') {
            return Http::response(['data' => [['id' => 'cs_test_1']]]);
        }

        if ($path === '/v1/refunds') {
            return $this->refundListDown ? Http::response([], 503) : Http::response([
                'data' => array_map($this->refundObject(...), array_keys($this->refunds)), 'has_more' => false,
            ]);
        }

        if (preg_match('~^/v1/refunds/(re_\d)$~', $path, $m)) {
            return Http::response($this->refundObject($m[1]));
        }

        if ($path === '/v1/products') {
            return Http::response(['id' => 'prod_test_1']);
        }

        if ($path === '/v1/subscriptions' && $request->method() === 'POST') {
            $this->subscriptionsCreated++;

            return Http::response(['id' => 'sub_test_1', 'customer' => 'cus_test_1', 'status' => 'active']);
        }

        return null;
    }

    private function refundObject(string $id): array
    {
        return ['id' => $id, 'charge' => 'ch_test_1', 'payment_intent' => 'pi_test_1'] + $this->refunds[$id];
    }

    private function deliver(string $event, string $type, array $object): TestResponse
    {
        $body = json_encode(['id' => $event, 'type' => $type, 'data' => ['object' => $object]]);
        $time = now()->getTimestamp();

        return $this->call('POST', '/!/statamic-payments/webhook/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', $time.'.'.$body, $this->secret),
        ], $body);
    }

    private function refund(string $id, string $status = 'succeeded', int $amount = 1900, ?string $event = null): TestResponse
    {
        $this->refunds[$id] = ['amount' => $amount, 'status' => $status];

        return $this->deliver($event ?? "evt_{$id}_{$status}", $status === 'failed' ? 'refund.failed' : 'refund.updated', $this->refundObject($id));
    }

    private function pay(string $event = 'evt_paid'): TestResponse
    {
        return $this->deliver($event, 'checkout.session.completed', ['id' => 'cs_test_1']);
    }

    private function dispute(): TestResponse
    {
        return $this->deliver('evt_dispute', 'charge.dispute.created', [
            'id' => 'dp_test_1', 'charge' => 'ch_test_1', 'payment_intent' => 'pi_test_1', 'amount' => 1900,
        ]);
    }

    private function times(string $entry): int
    {
        return count(array_keys($this->log, $entry, true));
    }

    private function assertFulfilledOnce(): void
    {
        $this->assertNotNull($this->payment->fresh()->fulfilled_at, 'paid, the refund failed, and nothing was delivered');
        $this->assertSame(0, $this->payment->fresh()->refunded_cent);
        $this->assertSame(1, $this->times('paid'));
        $this->assertSame(1, $this->times('reversed:re_1:1900'));
        $this->assertSame(1, Entitlement::count());
        $this->assertNull(Entitlement::first()->revoked_at);
    }

    private function assertNeverDelivered(): void
    {
        $this->assertNull($this->payment->fresh()->fulfilled_at);
        $this->assertSame(0, $this->times('paid'));
        $this->assertSame(0, Entitlement::count());
    }

    #[Test]
    public function t01_the_failed_refund_delivers_what_was_paid_for(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->assertNeverDelivered();

        $this->refund('re_1', 'failed')->assertOk();

        $this->assertFulfilledOnce();
    }

    #[Test]
    public function t02_redeliveries_deliver_nothing_twice(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->refund('re_1', 'failed', event: 'evt_other')->assertOk();
        // Before the new payment event, which would heal the order by itself.
        $this->assertFulfilledOnce();
        $this->pay('evt_paid_again')->assertOk();

        $this->assertFulfilledOnce();
    }

    /** The access went with the refund, the refund came back. Restoring it is a person's call, so somebody has to be told. */
    #[Test]
    public function a_failed_full_refund_after_delivery_says_that_the_access_is_still_withdrawn(): void
    {
        $this->pay()->assertOk();
        $this->refund('re_1')->assertOk();
        $this->assertNotNull(Entitlement::first()->revoked_at);

        Log::spy();
        $this->refund('re_1', 'failed')->assertOk();
        $this->refund('re_1', 'failed', event: 'evt_other')->assertOk();

        $this->assertSame(0, $this->payment->fresh()->refunded_cent);
        $this->assertNotNull(Entitlement::first()->revoked_at);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context = []) => str_contains($message, 'still withdrawn')
            && $context === ['payment_id' => $this->payment->id, 'refund' => 're_1']);
    }

    #[Test]
    public function a_failed_partial_refund_withdrew_nothing_and_says_nothing(): void
    {
        $this->pay()->assertOk();
        $this->refund('re_1', amount: 900)->assertOk();

        Log::spy();
        $this->refund('re_1', 'failed', 900)->assertOk();

        $this->assertNull(Entitlement::first()->revoked_at);
        Log::shouldNotHaveReceived('warning');
    }

    #[Test]
    #[DataProvider('outages')]
    public function t03_an_outage_at_stripe_leaves_the_event_retryable(string $outage): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();

        $this->{$outage} = true;
        $this->refund('re_1', 'failed')->assertStatus(503);
        $this->assertDatabaseMissing('payment_webhook_events', ['event_id' => 'evt_re_1_failed']);
        $this->assertNeverDelivered();

        $this->{$outage} = false;
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertDatabaseHas('payment_webhook_events', ['event_id' => 'evt_re_1_failed']);
        $this->assertFulfilledOnce();
    }

    public static function outages(): array
    {
        return ['session' => ['sessionDown'], 'refund list' => ['refundListDown']];
    }

    #[Test]
    public function t04_a_throwing_listener_leaves_the_event_retryable(): void
    {
        $attempts = 0;
        // Registered after the counting listener and the bridge.
        Event::listen(PaymentPaid::class, function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new RuntimeException('interrupted');
            }
        });
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();

        $this->refund('re_1', 'failed')->assertStatus(500);
        $this->assertNull($this->payment->fresh()->fulfilled_at);
        $this->assertDatabaseMissing('payment_webhook_events', ['event_id' => 'evt_re_1_failed']);

        $this->refund('re_1', 'failed')->assertOk();
        $this->assertNotNull($this->payment->fresh()->fulfilled_at);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $this->times('reversed:re_1:1900'));
        $this->assertSame(1, Entitlement::whereNull('revoked_at')->count());
        $this->assertSame(1, Entitlement::count());
    }

    #[Test]
    public function t05_a_refund_that_fails_before_payment_leaves_delivery_to_the_payment(): void
    {
        $this->refund('re_1')->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertNeverDelivered();
        $this->pay()->assertOk();

        $this->assertFulfilledOnce();
    }

    #[Test]
    public function t06_a_chargeback_in_between_keeps_delivery_shut(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->dispute()->assertOk();
        $this->refund('re_1', 'failed')->assertOk();

        $this->assertSame(0, $this->payment->fresh()->refunded_cent);
        $this->assertNeverDelivered();
    }

    #[Test]
    public function t07_a_later_chargeback_takes_the_access_back(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertFulfilledOnce();

        $this->dispute()->assertOk();
        $this->refund('re_1', 'failed', event: 'evt_late')->assertOk();

        $this->assertSame(1, $this->times('paid'));
        $this->assertNotNull(Entitlement::sole()->revoked_at);
    }

    #[Test]
    public function t08_a_new_full_refund_takes_the_access_back(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertFulfilledOnce();

        $this->refund('re_2')->assertOk();

        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);
        $this->assertSame(1, $this->times('paid'));
        $this->assertSame(1, $this->times('refunded:re_2:1900:full'));
        $this->assertNotNull(Entitlement::sole()->revoked_at);
    }

    #[Test]
    public function t09_a_second_refund_hidden_behind_the_failed_one_still_counts(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_2')->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->refund('re_1', 'failed', event: 'evt_other')->assertOk();
        $this->refund('re_2', event: 'evt_re_2_again')->assertOk();

        $payment = $this->payment->fresh();
        $this->assertSame(1900, $payment->refunded_cent, 'the money is gone, but the books say it is here');
        $this->assertNotNull($payment->refunded_at);
        $this->assertSame(['re_2'], $payment->meta['refunds']);
        $this->assertDatabaseHas('payment_refunds', ['reference' => 're_2', 'booked_cent' => 1900, 'event_pending' => false]);
        $this->assertSame(['refunded:re_1:1900:full', 'reversed:re_1:1900', 'refunded:re_2:1900:full'], $this->log);
        $this->assertNeverDelivered();
    }

    #[Test]
    public function t09b_a_throwing_listener_does_not_lose_the_hidden_refund(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_2')->assertOk();

        $attempts = 0;
        Event::listen(PaymentRefunded::class, function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new RuntimeException('interrupted');
            }
        });

        $this->refund('re_1', 'failed')->assertStatus(500);
        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);
        $this->assertDatabaseHas('payment_refunds', ['reference' => 're_1', 'reversed_at' => null]);
        $this->assertNeverDelivered();

        $this->refund('re_1', 'failed')->assertOk();
        $this->assertSame(2, $attempts);
        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);
        $this->assertDatabaseHas('payment_refunds', ['reference' => 're_2', 'booked_cent' => 1900]);
        $this->assertNeverDelivered();
    }

    #[Test]
    public function t09c_a_partly_hidden_refund_books_only_the_missing_part(): void
    {
        $this->refund('re_1', amount: 1000)->assertOk();
        $this->refund('re_2', amount: 1500)->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_1', 'failed', 1000)->assertOk();

        $this->assertSame(1500, $this->payment->fresh()->refunded_cent);
        $this->assertSame([
            'refunded:re_1:1000', 'refunded:re_2:900:full', 'reversed:re_1:1000', 'refunded:re_2:600', 'paid',
        ], $this->log);
        $this->assertNotNull($this->payment->fresh()->fulfilled_at);
    }

    #[Test]
    public function t09d_a_hidden_refund_that_fails_too_opens_delivery(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_2')->assertOk();
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertNeverDelivered();
        $this->refund('re_2', 'failed')->assertOk();

        $this->assertFulfilledOnce();
        $this->assertSame(1, $this->times('reversed:re_2:1900'));
    }

    #[Test]
    public function t09e_a_full_refund_stripe_has_not_announced_yet_keeps_delivery_shut(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        // Already gone at Stripe, its own event is still on the way.
        $this->refunds['re_2'] = ['amount' => 1900, 'status' => 'succeeded'];
        $this->refund('re_1', 'failed')->assertOk();
        $this->refund('re_2')->assertOk();

        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);
        $this->assertSame(1, $this->times('refunded:re_2:1900:full'));
        $this->assertNeverDelivered();
    }

    /**
     * The reversal lands inside `fulfilOnce()`, after its claim has failed.
     *
     * Before: ahead of the re-read. After: between the re-read and the write.
     */
    #[Test]
    #[DataProvider('windows')]
    public function t10_a_reversal_during_fulfilment_is_not_lost(string $window): void
    {
        $this->refund('re_1')->assertOk();

        $claimSeen = $done = false;
        DB::listen(function ($query) use (&$claimSeen, &$done, $window) {
            if ($done) {
                return;
            }
            $sql = strtolower($query->sql);
            $isClaim = str_starts_with($sql, 'update') && str_contains($sql, 'fulfilled_at') && str_contains($sql, 'paid_at');
            $isRead = $claimSeen && str_starts_with($sql, 'select') && str_contains($sql, 'payments');
            $claimSeen = $claimSeen || $isClaim;
            if ($window === 'before' ? $isClaim : $isRead) {
                $done = true;
                app(Refunds::class)->releaseFailed($this->payment, ['id' => 're_1', 'amount' => 1900]);
            }
        });

        $this->pay()->assertOk();

        $this->assertTrue($done, 'the window was never hit');
        $this->assertFulfilledOnce();
    }

    public static function windows(): array
    {
        return [['before'], ['after']];
    }

    #[Test]
    public function t11_an_instalment_plan_starts_its_agreement_once(): void
    {
        $this->payment->delete();
        $this->payment = $this->order([
            'product' => 'raten', 'customer_reference' => 'cus_test_1',
            'meta' => ['subscription_intent' => ['product' => 'raten']],
        ]);

        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->assertSame(0, Subscription::count());

        $this->refund('re_1', 'failed')->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
        $this->refund('re_1', 'failed', event: 'evt_other')->assertOk();
        $this->pay('evt_paid_again')->assertOk();

        $this->assertFulfilledOnce();
        $this->assertSame(1, $this->subscriptionsCreated);
        $this->assertSame('sub_test_1', Subscription::sole()->provider_id);
    }

    /** Runs once, right after the fulfilment claim is committed and before `PaymentPaid`. */
    private function afterTheClaim(callable $then): void
    {
        $claimSeen = $done = false;
        DB::listen(function ($query) use (&$claimSeen) {
            $sql = strtolower($query->sql);
            $claimSeen = $claimSeen || (str_starts_with($sql, 'update') && str_contains($sql, '"fulfilled_at" = ?') && str_contains($sql, '"paid_at" = ?'));
        });
        Event::listen(TransactionCommitted::class, function () use (&$claimSeen, &$done, $then) {
            if ($claimSeen && ! $done && $this->payment->fresh()->fulfilled_at !== null) {
                $done = $this->windowHit = true;
                $then();
            }
        });
    }

    private function openGrants(): int
    {
        return Entitlement::whereNull('revoked_at')->count();
    }

    public static function takers(): array
    {
        return [
            'A1 refund, after a failed refund' => ['refund', true],
            'A1 refund, plain payment' => ['refund', false],
            'A2 chargeback, after a failed refund' => ['chargeback', true],
            'A2 chargeback, plain payment' => ['chargeback', false],
        ];
    }

    #[Test]
    #[DataProvider('takers')]
    public function a01_a02_money_leaving_between_claim_and_grant_leaves_no_access(string $taker, bool $failedRefundFirst): void
    {
        if ($failedRefundFirst) {
            $this->refund('re_1')->assertOk();
            $this->pay()->assertOk();
        }
        $this->afterTheClaim(function () use ($taker) {
            if ($taker === 'refund') {
                $this->refunds['re_2'] = ['amount' => 1900, 'status' => 'succeeded'];
                app(Refunds::class)->record($this->payment, 1900, 're_2');
            } else {
                app(Chargebacks::class)->record($this->payment, 'dp_test_1', 1900);
            }
        });
        $deliver = fn () => $failedRefundFirst ? $this->refund('re_1', 'failed') : $this->pay();

        $first = $deliver();
        $this->assertTrue($this->windowHit, 'the window was never hit');
        $this->assertSame(0, $this->openGrants(), 'the money is gone and the access is open');
        $first->assertStatus(503);

        // The redelivery finds the payment closed and ends the retries.
        $deliver()->assertOk();
        $this->assertSame(0, Entitlement::count());
        $this->assertNull($this->payment->fresh()->fulfilled_at);
        $this->assertTrue($this->payment->fresh()->isPaid());

        // A refund can still fail later, a chargeback keeps it shut.
        if ($taker === 'refund') {
            $this->refund('re_2', 'failed')->assertOk();
            $this->assertNotNull($this->payment->fresh()->fulfilled_at);
        }
        $this->assertSame($taker === 'refund' ? 1 : 0, $this->openGrants());
        $this->assertSame($taker === 'refund' ? 1 : 0, Entitlement::count());
    }

    #[Test]
    public function a01b_the_check_and_the_grant_share_one_transaction_that_starts_with_a_write(): void
    {
        $inside = [];
        $seen = null;
        DB::listen(function ($query) use (&$inside) {
            if (DB::transactionLevel() > 0) {
                $inside[] = strtolower($query->sql);
            }
            if (str_starts_with(strtolower($query->sql), 'insert into "entitlements"')) {
                $inside[] = 'granted';
            }
        });
        Event::listen('Illuminate\Database\Events\TransactionBeginning', function () use (&$inside) {
            if (DB::transactionLevel() === 1) {
                $inside = [];
            }
        });
        Event::listen(TransactionCommitted::class, function () use (&$inside, &$seen) {
            if (DB::transactionLevel() === 0 && in_array('granted', $inside, true)) {
                $seen = $inside;
            }
        });

        $this->pay()->assertOk();

        // SQLite has no row lock and a transaction opened by a read cannot be
        // upgraded safely, so the write has to come first.
        $this->assertNotNull($seen, 'the grant was written outside a transaction');
        $this->assertStringStartsWith('update "payments"', $seen[0]);
        $this->assertSame(1, $this->openGrants());
    }

    #[Test]
    #[DataProvider('closed')]
    public function a01c_a_cycle_whose_money_left_renews_nothing(array $state): void
    {
        $subscription = Subscription::create([
            'provider' => 'stripe', 'provider_id' => 'sub_test_1', 'customer_reference' => 'cus_test_1',
            'product' => 'noten-paket', 'amount_cent' => 1900, 'currency' => 'EUR', 'interval' => '1 month',
            'times_charged' => 1, 'status' => 'active', 'next_payment_at' => now()->addMonth(), 'email' => 'kaeufer@example.com',
        ]);
        // The caller still holds the row as it was before.
        $stale = $this->payment->fresh();
        $this->payment->forceFill($state)->save();

        app(EntitlementsBridge::class)->renewFor($subscription, $stale);

        $this->assertSame(0, Entitlement::count());
    }

    public static function closed(): array
    {
        return ['refund' => [['refunded_cent' => 1900]], 'chargeback' => [['charged_back_at' => '2026-12-22 12:00:00']]];
    }

    public static function unclearSessions(): array
    {
        return [
            'A3 unpaid' => [['paymentStatus' => 'unpaid']],
            'A3 expired' => [['paymentStatus' => 'unpaid', 'sessionStatus' => 'expired']],
            'A4 not found' => [['sessionMissing' => true]],
        ];
    }

    #[Test]
    #[DataProvider('unclearSessions')]
    public function a03_a04_an_unclear_answer_is_not_a_success(array $answer): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();

        $before = [];
        foreach ($answer as $property => $value) {
            $before[$property] = $this->{$property};
            $this->{$property} = $value;
        }
        // Twice: the first answer must not close the way for the next one.
        foreach ([1, 2] as $attempt) {
            $this->refund('re_1', 'failed')->assertStatus(503);
            $this->assertDatabaseMissing('payment_webhook_events', ['event_id' => 'evt_re_1_failed']);
            $this->assertTrue($this->payment->fresh()->isPaid(), 'a paid order was downgraded');
            $this->assertNull($this->payment->fresh()->failed_notified_at);
            $this->assertNeverDelivered();
        }

        foreach ($before as $property => $value) {
            $this->{$property} = $value;
        }
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertFulfilledOnce();
    }

    #[Test]
    #[DataProvider('unclearRefunds')]
    public function a04b_an_unreadable_refund_is_not_a_success(array $broken): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();

        $this->refunds['re_1'] = $broken + ['amount' => 1900, 'status' => 'failed'];
        $this->deliver('evt_re_1_failed', 'refund.failed', ['id' => 're_1'])->assertStatus(503);
        $this->assertDatabaseMissing('payment_webhook_events', ['event_id' => 'evt_re_1_failed']);
        $this->assertNeverDelivered();

        $this->refund('re_1', 'failed')->assertOk();
        $this->assertFulfilledOnce();
    }

    public static function unclearRefunds(): array
    {
        return ['no amount' => [['amount' => null]], 'no status' => [['status' => null]], 'unknown status' => [['status' => 'new_word']]];
    }

    #[Test]
    public function a04c_an_unreadable_other_refund_keeps_delivery_shut(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();

        $this->refunds['re_2'] = ['amount' => null, 'status' => 'succeeded'];
        $this->refund('re_1', 'failed')->assertStatus(503);
        $this->assertNeverDelivered();

        $this->refunds['re_2']['amount'] = 1900;
        $this->refund('re_1', 'failed')->assertOk();
        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);
        $this->assertNeverDelivered();
    }

    /** The grant now runs in a transaction. An ordinary failure stays logged only, as before. */
    #[Test]
    public function a05_an_ordinary_failure_around_the_grant_still_does_not_stop_delivery(): void
    {
        Event::listen(EntitlementGranted::class, fn () => throw new RuntimeException('mail server down'));

        $this->pay()->assertOk();

        $this->assertNotNull($this->payment->fresh()->fulfilled_at);
        $this->assertSame(1, $this->openGrants());
    }

    /** Fails at the write: since entitlements 1.8.4 its events wait for the commit. */
    #[Test]
    public function a05b_a_deadlock_around_the_grant_is_retried_instead_of_lost(): void
    {
        $attempts = 0;
        Entitlement::creating(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new RuntimeException('Deadlock found when trying to get lock');
            }
        });

        $this->pay()->assertStatus(500);
        $this->assertNull($this->payment->fresh()->fulfilled_at);
        $this->assertSame(0, Entitlement::count());

        $this->pay()->assertOk();
        $this->assertSame(1, $this->openGrants());
    }

    #[Test]
    public function a05c_an_ordinary_failure_while_writing_the_grant_is_only_logged(): void
    {
        Entitlement::creating(fn () => throw new RuntimeException('disk full'));

        $this->pay()->assertOk();

        $this->assertNotNull($this->payment->fresh()->fulfilled_at);
        $this->assertSame(0, Entitlement::count());
    }

    #[Test]
    public function a06_a_twin_delivery_does_not_use_up_the_event_of_the_one_that_fails(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();

        $attempts = 0;
        Event::listen(PaymentPaid::class, function () use (&$attempts) {
            if (++$attempts === 1) {
                // The same event again, while the first run still holds the claim.
                $this->refund('re_1', 'failed')->assertOk();
                throw new RuntimeException('interrupted');
            }
        });

        $this->refund('re_1', 'failed')->assertStatus(500);
        $this->assertNull($this->payment->fresh()->fulfilled_at);

        $this->refund('re_1', 'failed')->assertOk();
        $this->assertNotNull($this->payment->fresh()->fulfilled_at);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, Entitlement::count());
        $this->assertSame(1, $this->openGrants());
    }

    #[Test]
    public function a07_a_rollback_takes_back_what_is_booked_now(): void
    {
        $this->refund('re_1', amount: 1000)->assertOk();

        $throw = true;
        Event::listen(PaymentRefunded::class, function () use (&$throw) {
            if ($throw) {
                $throw = false;
                throw new RuntimeException('interrupted');
            }
        });
        // Between the event's own rollback and the one that undoes the booking.
        $done = false;
        Event::listen(TransactionRolledBack::class, function () use (&$done) {
            if (! $done) {
                $done = true;
                app(Refunds::class)->releaseFailed($this->payment, ['id' => 're_1', 'amount' => 1000]);
            }
        });

        $this->refund('re_2', amount: 1500)->assertStatus(500);
        $this->assertTrue($done);
        $this->assertSame(0, $this->payment->fresh()->refunded_cent);

        $this->refund('re_2', amount: 1500)->assertOk();
        $this->assertSame(1500, $this->payment->fresh()->refunded_cent);
    }

    /**
     * re_1 = 1000 is booked and its listener runs. Stripe takes it back and
     * refunds re_3 instead, of which only the rest fits. Then the listener
     * throws, and the booking that covered re_3 is gone before it can fail.
     */
    private function aRolledBackRefundThatHidAnother(int $other): void
    {
        $throw = true;
        Event::listen(PaymentRefunded::class, function () use (&$throw) {
            if ($throw) {
                $throw = false;
                throw new RuntimeException('interrupted');
            }
        });
        // Between the event's own rollback and the one that undoes the booking.
        Event::listen(TransactionRolledBack::class, function () use ($other) {
            if (! $this->windowHit) {
                $this->windowHit = true;
                $this->refunds['re_1']['status'] = 'failed';
                $this->refund('re_3', amount: $other)->assertOk();
            }
        });

        $this->refund('re_1', amount: 1000)->assertStatus(500);
        $this->assertTrue($this->windowHit, 'the window was never hit');
        $this->assertDatabaseMissing('payment_refunds', ['reference' => 're_1']);
        $this->assertSame(900, $this->payment->fresh()->refunded_cent);

        // Both ways Stripe tells it, and one of them twice.
        $this->refund('re_1', 'failed', 1000)->assertOk();
        $this->refund('re_1', 'failed', 1000, 'evt_re_1_succeeded')->assertOk();
        $this->refund('re_3', amount: $other, event: 'evt_re_3_again')->assertOk();
    }

    #[Test]
    public function b4_a_refund_hidden_by_a_rolled_back_one_keeps_delivery_shut(): void
    {
        // Paid, not delivered yet.
        $this->payment->forceFill(['status' => Payment::STATUS_PAID, 'paid_at' => now()])->save();

        $this->aRolledBackRefundThatHidAnother(1900);
        $this->pay()->assertOk();

        $this->assertSame(1900, $this->payment->fresh()->refunded_cent, 'the money is gone, but the books say it is here');
        $this->assertDatabaseHas('payment_refunds', ['reference' => 're_3', 'booked_cent' => 1900]);
        $this->assertNeverDelivered();
    }

    #[Test]
    public function b5_a_refund_hidden_by_a_rolled_back_one_takes_the_access_back(): void
    {
        $this->pay()->assertOk();
        $this->assertSame(1, $this->openGrants());

        $this->aRolledBackRefundThatHidAnother(1900);

        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);
        $this->assertSame(0, $this->openGrants());
        $this->assertSame(1, Entitlement::count());
        $this->assertSame(1, $this->times('paid'));
    }

    /** Only part of the money is gone: the right amount, and the access stays. */
    #[Test]
    public function b5b_a_partial_refund_hidden_by_a_rolled_back_one_counts_in_full(): void
    {
        $this->payment->forceFill(['status' => Payment::STATUS_PAID, 'paid_at' => now()])->save();

        $this->aRolledBackRefundThatHidAnother(1500);

        $this->assertSame(1500, $this->payment->fresh()->refunded_cent);
        $this->assertSame(1, $this->times('paid'));
        $this->assertSame(1, $this->openGrants());
    }

    /** Both refunds failed in the end: all of the money is here. */
    #[Test]
    public function c8_the_other_refund_failing_too_gives_back_all_of_it(): void
    {
        $this->pay()->assertOk();
        $this->aRolledBackRefundThatHidAnother(1900);
        $this->assertSame(1900, $this->payment->fresh()->refunded_cent);

        $this->refund('re_3', 'failed', 1900, 'evt_re_3_failed')->assertOk();

        $this->assertSame(0, $this->payment->fresh()->refunded_cent);
    }

    #[Test]
    public function t12_a_canceled_refund_counts_like_a_failed_one(): void
    {
        $this->refund('re_1')->assertOk();
        $this->pay()->assertOk();
        $this->refund('re_1', 'canceled')->assertOk();

        $this->assertFulfilledOnce();
    }
}
