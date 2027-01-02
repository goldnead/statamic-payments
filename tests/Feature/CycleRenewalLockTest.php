<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\Entitlements\Events\EntitlementRenewed;
use Goldnead\Entitlements\Models\Entitlement;
use Goldnead\IdentityContracts\ServiceProvider;
use Goldnead\StatamicPayments\Events\SubscriptionEnded;
use Goldnead\StatamicPayments\Events\SubscriptionPlanCompleted;
use Goldnead\StatamicPayments\Events\SubscriptionRenewed;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\Refunds;
use Goldnead\StatamicPayments\Support\SubscriptionPauses;
use Goldnead\StatamicPayments\Support\Subscriptions;
use Goldnead\StatamicPayments\Support\SubscriptionSwitches;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * A paid cycle renews its access exactly once, database locks included.
 *
 * The cycle comes through the webhook, the access is the real entitlements
 * addon. A lock is an exception with the words the database uses for it.
 */
class CycleRenewalLockTest extends TestCase
{
    /** @var array<string, int> */
    private array $heard = [];

    /** How many more statements matching `$lockOn` fail. */
    private int $locks = 0;

    private string $lockOn = '~^$~';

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

        $app['config']->set('statamic-payments.follow_up.collect_mandate', true);
        $app['config']->set('statamic-payments.entitlements.enabled', true);
        $app['config']->set('statamic-payments.products', [
            'raten' => [
                'name' => 'Raten', 'amount_cent' => 5000, 'interval' => '1 month', 'times' => 3, 'grants' => 'kurs',
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-entitlements/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-brand-context/database/migrations');

        $this->travelTo('2026-12-22 12:00:00');

        foreach ([SubscriptionRenewed::class, SubscriptionEnded::class, SubscriptionPlanCompleted::class] as $event) {
            Event::listen($event, fn () => $this->heard[$event] = $this->heard($event) + 1);
        }

        DB::connection()->beforeExecuting(function (string $sql) {
            $sql = self::comparableSql($sql);
            if ($this->locks > 0 && preg_match($this->lockOn, $sql)) {
                $this->locks--;

                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
            }
        });

        $first = app(Subscriptions::class)->start('raten', ['email' => 'k@example.com', 'name' => 'Kim'])->payment;
        // A product with its own window: its end date survives the last
        // instalment. The open-ended case is PaidOffPlanAccessTest.
        $first->forceFill(['meta' => ($first->meta ?? []) + ['access' => ['days' => 31]]])->save();
        $this->gateway->markPaid($first->provider_id);
        $this->webhook($first->provider_id);
        // The window a cycle has to push.
        Entitlement::sole()->forceFill(['expires_at' => '2027-01-22 12:00:00'])->save();
    }

    private static function comparableSql(string $sql): string
    {
        // MySQL also qualifies the timestamp on the left of SET.
        return str_replace('"payments"."updated_at"', '"updated_at"', str_replace('`', '"', $sql));
    }

    private function heard(string $event): int
    {
        return $this->heard[$event] ?? 0;
    }

    private function webhook(string $id): void
    {
        $this->postJson(route('statamic-payments.webhook'), ['id' => $id])->assertOk();
    }

    private function cycle(string $next): Payment
    {
        $subscription = Subscription::sole();
        $this->gateway->nextPaymentDates[$subscription->provider_id] = $next;
        $id = $this->gateway->arrive('raten', 5000, $subscription->provider_id);
        $this->webhook($id);

        return Payment::query()->where('provider_id', $id)->sole();
    }

    private function lock(string $on, int $times): void
    {
        [$this->lockOn, $this->locks] = [$on, $times];
    }

    /** Writing the new end date fails like a deadlock, the first `$times` times. */
    private function deadlockWhileRenewing(int $times): void
    {
        Event::listen('eloquent.updated: '.Entitlement::class, function () use (&$times) {
            if ($times-- > 0) {
                throw new RuntimeException('Deadlock found when trying to get lock');
            }
        });
    }

    private function catchUp(): void
    {
        $this->artisan('payments:agreement-catch-up')->assertSuccessful();
    }

    private function assertRenewedOnce(Payment $payment, string $until, int $charged = 1): void
    {
        $this->assertSame($until, Entitlement::sole()->expires_at->format('Y-m-d'), 'paid, and the access was not renewed');
        $this->assertSame($charged, Subscription::sole()->times_charged);
        $this->assertSame($charged, $this->heard(SubscriptionRenewed::class));
        $this->assertArrayNotHasKey('renewal_pending', $payment->fresh()->meta ?? []);
        $this->assertArrayNotHasKey('agreement_pending', $payment->fresh()->meta ?? []);

        // Another run and another delivery change nothing.
        $this->catchUp();
        $this->webhook($payment->provider_id);
        $this->assertSame($until, Entitlement::sole()->expires_at->format('Y-m-d'));
        $this->assertSame($charged, Subscription::sole()->times_charged);
    }

    /** Once: a retry is enough. More often: the catch-up has to do it. */
    public static function often(): array
    {
        return ['once' => [1], 'every attempt' => [3]];
    }

    #[Test]
    #[DataProvider('often')]
    public function b1_a_deadlock_while_renewing_costs_no_renewal(int $times): void
    {
        $this->deadlockWhileRenewing($times);

        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    /** Announced once it is committed, and never for a transaction that was undone. */
    #[Test]
    #[DataProvider('often')]
    public function b1b_a_renewal_that_was_rolled_back_is_not_announced(int $times): void
    {
        $outside = DB::transactionLevel();
        $announced = [];
        Event::listen(EntitlementRenewed::class, function (EntitlementRenewed $event) use (&$announced) {
            $announced[] = [DB::transactionLevel(), $event->entitlement->expires_at->format('Y-m-d'), $event->previousExpiresAt->format('Y-m-d')];
        });
        // The last statement of the transaction, after the new date was written.
        $this->lock('~^select exists\(select \* from "payments" where "payments"."id" = ~', $times);

        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->assertSame(0, $this->locks, 'the lock was never hit');
        $this->assertCount($times === 1 ? 1 : 0, $announced);
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-02-22');
        $this->assertSame([[$outside, '2027-02-22', '2027-01-22']], $announced);
    }

    /** The access is already saved then. A broken listener is reported and undoes nothing. */
    #[Test]
    public function b1c_a_listener_that_fails_does_not_cost_the_renewal(): void
    {
        Exceptions::fake();
        Event::listen(EntitlementRenewed::class, fn () => throw new RuntimeException('listener broke'));

        $payment = $this->cycle('2027-02-22 12:00:00');

        $this->assertRenewedOnce($payment, '2027-02-22');
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'listener broke');
    }

    #[Test]
    #[DataProvider('often')]
    public function b2_the_last_instalment_completes_the_plan_and_renews(int $times): void
    {
        $this->cycle('2027-02-22 12:00:00');
        $this->deadlockWhileRenewing($times);

        $payment = $this->cycle('2027-03-22 12:00:00');
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-03-22', 2);
        $this->assertSame(Subscription::STATUS_COMPLETED, Subscription::sole()->status);
        $this->assertSame(1, $this->heard(SubscriptionEnded::class));
        $this->assertSame(1, $this->heard(SubscriptionPlanCompleted::class));
    }

    #[Test]
    #[DataProvider('often')]
    public function b3_a_lock_on_the_payment_row_costs_no_renewal(int $times): void
    {
        $this->lock('~^update "payments" set "updated_at" = ~', $times);

        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->assertSame(0, $this->locks, 'the lock was never hit');
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    /** The claim of the cycle, and the count right after it. */
    public static function counting(): array
    {
        return [
            'claim, once' => ['~^update "payments" set "subscription_id" = ~', 1],
            'claim, every attempt' => ['~^update "payments" set "subscription_id" = ~', 3],
            'count, once' => ['~^update "subscriptions" set "times_charged" = ~', 1],
            'count, every attempt' => ['~^update "subscriptions" set "times_charged" = ~', 3],
        ];
    }

    #[Test]
    #[DataProvider('counting')]
    public function b3b_a_lock_while_counting_loses_neither_the_count_nor_the_renewal(string $on, int $times): void
    {
        $on = str_replace('"subscriptions"', '"'.(new Subscription)->getTable().'"', $on);
        $this->lock($on, $times);

        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->assertSame(0, $this->locks, 'the lock was never hit');
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    /** The second attempt must not count on top of the first. */
    #[Test]
    #[DataProvider('often')]
    public function b3j_a_lock_while_counting_during_a_pause_counts_once(int $times): void
    {
        $subscription = Subscription::sole();
        $subscription->forceFill([
            'status' => Subscription::STATUS_PAUSED, 'paused_at' => now(), 'next_payment_at' => null,
            'meta' => ['pause' => ['mode' => 'restart', 'next_payment_at' => '2027-01-22T12:00:00+00:00']] + ($subscription->meta ?? []),
        ])->save();
        // After the count is written, inside its transaction.
        $this->lock('~^update "payments" set "meta" = .*~', $times);
        $counted = false;
        DB::listen(function ($query) use (&$counted) {
            $counted = $counted || str_contains(self::comparableSql($query->sql), '"times_charged" = ');
        });

        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->assertTrue($counted);
        $this->assertSame(0, $this->locks, 'the lock was never hit');
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-02-22');
        $this->assertSame(1, Subscription::sole()->meta['pause']['paid_during']);
    }

    /** The lock lasts so long that not even the failure can be written down. */
    #[Test]
    public function b3c_a_lock_that_outlasts_the_delivery_still_leaves_something_to_catch_up(): void
    {
        $this->cycle('2027-02-22 12:00:00');
        $locked = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$locked) {
            $sql = self::comparableSql($sql);
            // From the first write after the cycle was counted.
            $locked = $locked || str_starts_with($sql, 'update "payments" set "updated_at" = ');
            if ($locked && $this->locks === -1 && str_starts_with($sql, 'update "payments"')) {
                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
            }
        });
        $this->locks = -1;

        $payment = $this->cycle('2027-03-22 12:00:00');
        $this->assertTrue($locked);
        $this->assertSame('2027-02-22', Entitlement::sole()->expires_at->format('Y-m-d'));
        $this->assertArrayHasKey('renewal_pending', $payment->meta);
        // Still locked: the command says so and keeps the note.
        $this->artisan('payments:agreement-catch-up')->assertFailed();
        $this->assertArrayHasKey('renewal_pending', $payment->fresh()->meta);

        $this->locks = 0;
        // Days later: the period counts from the payment, not from the catch-up.
        Entitlement::sole()->forceFill(['expires_at' => '2027-01-05 12:00:00'])->save();
        $this->travel(10)->days();
        // No date was written down, and the one the provider names is too far
        // away to be this cycle's. Nothing is computed instead.
        $this->artisan('payments:agreement-catch-up')->assertFailed();
        $this->assertSame('2027-01-05', Entitlement::sole()->expires_at->format('Y-m-d'));
        $this->gateway->nextPaymentDates[Subscription::sole()->provider_id] = '2027-01-22 12:00:00';
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-01-22', 2);
        $this->assertSame(Subscription::STATUS_COMPLETED, Subscription::sole()->status);
        $this->assertSame(1, $this->heard(SubscriptionPlanCompleted::class));
    }

    #[Test]
    public function b3d_a_lock_on_completing_the_plan_is_caught_up(): void
    {
        $this->cycle('2027-02-22 12:00:00');
        $this->lock('~^update "'.(new Subscription)->getTable().'" set .*"ended_at" = ~', 1);

        $payment = $this->cycle('2027-03-22 12:00:00');
        $this->assertSame(0, $this->locks, 'the lock was never hit');
        $this->assertSame(0, $this->heard(SubscriptionPlanCompleted::class));
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-03-22', 2);
        $this->assertSame(Subscription::STATUS_COMPLETED, Subscription::sole()->status);
        $this->assertSame(1, $this->heard(SubscriptionPlanCompleted::class));
    }

    #[Test]
    public function b3e_a_cycle_refunded_before_the_catch_up_renews_nothing(): void
    {
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->assertArrayHasKey('renewal_pending', $payment->meta);

        app(Refunds::class)->record($payment, 5000, 're_1');
        $this->catchUp();

        $this->assertSame(0, Entitlement::query()->whereNull('revoked_at')->count());
        $this->assertSame('2027-01-22', Entitlement::sole()->expires_at->format('Y-m-d'));
        $this->assertArrayNotHasKey('renewal_pending', $payment->fresh()->meta ?? []);
    }

    /**
     * On time, the refund of the newer cycle would have closed the access for
     * good. Catching up the older one must not open it again.
     */
    #[Test]
    #[DataProvider('zones')]
    public function b3h_an_access_withdrawn_in_the_meantime_stays_withdrawn(string $zone): void
    {
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);
        $this->deadlockWhileRenewing(3);
        $older = $this->cycle('2027-02-22 12:00:00');
        $newer = $this->cycle('2027-03-22 12:00:00');
        $this->travel(5)->minutes();
        app(Refunds::class)->record($newer, 5000, 're_1');
        $this->assertNotNull(Entitlement::sole()->revoked_at);

        $this->catchUp();

        $this->assertNotNull(Entitlement::sole()->revoked_at);
        $this->assertArrayNotHasKey('renewal_pending', $older->fresh()->meta ?? []);
    }

    public static function zones(): array
    {
        return [['UTC'], ['Europe/Berlin'], ['America/New_York']];
    }

    /** Withdrawn long before: the paid cycle opens a new access, as it does on time. */
    #[Test]
    public function b3i_an_access_withdrawn_before_the_cycle_does_not_stop_the_catch_up(): void
    {
        $first = Payment::query()->orderBy('id')->firstOrFail();
        app(Refunds::class)->record($first, 5000, 're_1');
        $this->assertNotNull(Entitlement::sole()->revoked_at);
        $this->travel(5)->minutes();
        $this->lock('~^update "payments" set "updated_at" = ~', 3);

        $this->cycle('2027-02-22 12:00:00');
        $this->assertSame(1, Entitlement::count());
        $this->catchUp();

        $open = Entitlement::query()->whereNull('revoked_at')->sole();
        $this->assertSame('2027-02-22', $open->expires_at->format('Y-m-d'));
    }

    /** An older cycle caught up late never shortens what a newer one gave. */
    #[Test]
    public function b3f_a_late_catch_up_does_not_shorten_a_newer_cycle(): void
    {
        $this->deadlockWhileRenewing(3);
        $older = $this->cycle('2027-02-22 12:00:00');
        $this->cycle('2027-03-22 12:00:00');
        $this->assertArrayHasKey('renewal_pending', $older->fresh()->meta);

        $this->catchUp();

        $this->assertRenewedOnce($older, '2027-03-22', 2);
    }

    #[Test]
    public function b3g_a_dry_run_lists_the_open_renewal_and_changes_nothing(): void
    {
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');

        $this->artisan('payments:agreement-catch-up', ['--dry-run' => true])
            ->expectsOutputToContain($payment->provider_id)->assertSuccessful();

        $this->assertArrayHasKey('renewal_pending', $payment->fresh()->meta);
        $this->assertSame('2027-01-22', Entitlement::sole()->expires_at->format('Y-m-d'));
    }

    private function end(): ?string
    {
        return Entitlement::query()->where('product_slug', 'kurs')->sole()->expires_at?->format('Y-m-d');
    }

    private function assertStillOpen(Payment $payment, string $end): void
    {
        $this->assertSame($end, $this->end());
        $this->assertArrayHasKey('renewal_pending', $payment->fresh()->meta ?? [], 'paid, not renewed, and nothing says so');
        $this->assertNull($payment->fresh()->meta['renewal_pending']['until'] ?? null, 'a date nobody named was written down');
    }

    private function catchUpFails(): void
    {
        $this->artisan('payments:agreement-catch-up')->assertFailed();
    }

    /** Not a plan: plans are neither paused nor switched. */
    private function endless(): Subscription
    {
        Subscription::sole()->forceFill(['times' => null])->save();

        return Subscription::sole();
    }

    /** The day the cycle falls due, and a clock that runs ahead of it. */
    public static function paidOn(): array
    {
        return ['on the due day' => ['2027-01-22 12:05:00'], 'before the date on the row' => ['2027-01-21 23:30:00']];
    }

    #[Test]
    #[DataProvider('paidOn')]
    public function c1_without_an_answer_from_the_provider_the_renewal_stays_open(string $paid): void
    {
        $this->travelTo($paid);
        $this->gateway->subscriptionsUnavailable = true;
        $payment = $this->cycle('2027-02-22 12:00:00');

        $this->assertStillOpen($payment, '2027-01-22');
        $this->catchUpFails();
        $this->assertStillOpen($payment, '2027-01-22');

        $this->gateway->subscriptionsUnavailable = false;
        $this->travel(2)->days();
        $this->catchUp();
        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    /** The first cycle finds an access without an end. The day it was paid must not become its end. */
    #[Test]
    #[DataProvider('paidOn')]
    public function c1g_without_an_answer_an_access_without_an_end_is_not_closed(string $paid): void
    {
        Entitlement::sole()->forceFill(['expires_at' => null])->save();
        $this->travelTo($paid);
        $this->gateway->subscriptionsUnavailable = true;
        $payment = $this->cycle('2027-02-22 12:00:00');

        $this->assertNull($this->end(), 'paid, and the access ends today');
        $this->assertArrayHasKey('renewal_pending', $payment->fresh()->meta ?? []);
    }

    /** The provider has charged again since: its date is no longer this cycle's. */
    #[Test]
    public function c1b_a_date_of_a_later_cycle_is_not_taken_for_this_one(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $this->gateway->subscriptionsUnavailable = true;
        $payment = $this->cycle('2027-03-22 12:00:00');
        $this->gateway->subscriptionsUnavailable = false;
        $this->travelTo('2027-02-25 12:00:00');

        $this->catchUpFails();

        $this->assertStillOpen($payment, '2027-01-22');
    }

    #[Test]
    public function c1c_a_later_paid_cycle_settles_the_open_one(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $this->gateway->subscriptionsUnavailable = true;
        $older = $this->cycle('2027-02-22 12:00:00');
        $this->gateway->subscriptionsUnavailable = false;
        $this->travelTo('2027-02-22 12:05:00');
        $this->cycle('2027-03-22 12:00:00');

        $this->catchUp();

        $this->assertRenewedOnce($older, '2027-03-22', 2);
    }

    /** Written by the version before: the day of the cycle itself, kept as its end. */
    #[Test]
    public function c1d_an_old_date_in_an_old_note_is_not_used(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $meta = $payment->fresh()->meta;
        $meta['renewal_pending'] = ['since' => now()->toIso8601String(), 'until' => '2027-01-22T12:00:00+00:00'];
        $payment->forceFill(['meta' => $meta])->save();
        $this->gateway->subscriptionsUnavailable = true;

        $this->catchUpFails();
        $this->assertArrayHasKey('renewal_pending', $payment->fresh()->meta);

        $this->gateway->subscriptionsUnavailable = false;
        $this->catchUp();
        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    /** The 28th of February is paid until the 31st of March, not the 28th. */
    #[Test]
    public function c1e_a_date_after_a_short_month_is_this_cycles(): void
    {
        Entitlement::sole()->forceFill(['expires_at' => '2027-02-28 12:00:00'])->save();
        Subscription::sole()->forceFill(['next_payment_at' => '2027-02-28 12:00:00'])->save();
        $this->travelTo('2027-02-28 12:05:00');
        $this->gateway->subscriptionsUnavailable = true;
        $payment = $this->cycle('2027-03-31 12:00:00');
        $this->gateway->subscriptionsUnavailable = false;

        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-03-31');
    }

    /** A sweep may have fetched the new date before the webhook of the cycle. */
    #[Test]
    public function c1f_a_date_the_row_already_knew_still_renews(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        Subscription::sole()->forceFill(['next_payment_at' => '2027-02-22 12:00:00'])->save();

        $payment = $this->cycle('2027-02-22 12:00:00');

        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    #[Test]
    public function c2_the_last_instalment_without_a_date_ends_the_plan_and_stays_open(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-02-22 12:05:00');
        $payment = $this->cycle('');

        $this->assertStillOpen($payment, '2027-02-22');
        $this->catchUpFails();
        $this->assertStillOpen($payment, '2027-02-22');
        $this->assertSame(Subscription::STATUS_COMPLETED, Subscription::sole()->status);

        // What the README tells a person to do.
        $meta = $payment->fresh()->meta;
        $meta['renewal_pending']['until'] = '2027-03-22';
        $payment->fresh()->forceFill(['meta' => $meta])->save();
        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-03-22', 2);
        $this->assertSame(1, $this->heard(SubscriptionEnded::class));
        $this->assertSame(1, $this->heard(SubscriptionPlanCompleted::class));
    }

    #[Test]
    public function c3_a_pause_that_ended_the_access_is_not_undone(): void
    {
        config(['statamic-payments.pause.access' => 'immediate']);
        $this->travelTo('2027-01-22 12:05:00');
        $subscription = $this->endless();
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-01-25 12:00:00');
        $this->assertTrue(app(SubscriptionPauses::class)->pause($subscription->fresh()));
        Entitlement::sole()->forceFill(['expires_at' => now()])->save();

        $this->catchUp();

        $this->assertSame('2027-01-25', $this->end(), 'the catch-up opened a paused access');
        $this->assertArrayNotHasKey('renewal_pending', $payment->fresh()->meta ?? []);

        // The paid period is not lost: it comes back with the agreement.
        $this->assertTrue(app(SubscriptionPauses::class)->resume(Subscription::sole()));
        $this->assertSame('2027-02-22', $this->end());
    }

    #[Test]
    public function c3b_cancelling_out_of_such_a_pause_does_not_open_it_either(): void
    {
        config(['statamic-payments.pause.access' => 'immediate']);
        $this->travelTo('2027-01-22 12:05:00');
        $subscription = $this->endless();
        $this->deadlockWhileRenewing(3);
        $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-01-25 12:00:00');
        app(SubscriptionPauses::class)->pause($subscription->fresh());
        Entitlement::sole()->forceFill(['expires_at' => now()])->save();
        $this->assertTrue(app(Subscriptions::class)->cancel(Subscription::sole()));

        $this->catchUp();

        $this->assertSame('2027-01-25', $this->end());
    }

    /** `period_end` leaves the paid period alone, so the catch-up still owes it. */
    #[Test]
    public function c3c_a_pause_at_the_end_of_the_period_still_gets_its_period(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $subscription = $this->endless();
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-01-25 12:00:00');
        $this->assertTrue(app(SubscriptionPauses::class)->pause($subscription->fresh()));

        $this->catchUp();

        $this->assertRenewedOnce($payment, '2027-02-22');
    }

    /** Down applies from the next charge, up at once. */
    public static function otherProducts(): array
    {
        return ['cheaper' => ['klein', 0], 'dearer' => ['gross', 1]];
    }

    #[Test]
    #[DataProvider('otherProducts')]
    public function c4_after_a_switch_the_paid_product_is_renewed_and_not_the_new_one(string $to, int $grants): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        config([
            'statamic-payments.products.raten.switch_to' => ['klein', 'gross'],
            'statamic-payments.products.klein' => ['name' => 'Klein', 'amount_cent' => 3000, 'interval' => '1 month', 'grants' => 'klein'],
            'statamic-payments.products.gross' => ['name' => 'Gross', 'amount_cent' => 5010, 'interval' => '1 month', 'grants' => 'gross'],
        ]);
        $subscription = $this->endless();
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-01-25 12:00:00');
        $this->assertTrue(app(SubscriptionSwitches::class)->switch($subscription->fresh(), $to));
        $before = Entitlement::query()->where('product_slug', $to)->get()->toArray();
        $this->assertCount($grants, $before);

        $this->catchUp();

        $this->assertSame('2027-02-22', $this->end(), 'the product that was paid for was not renewed');
        $this->assertSame($before, Entitlement::query()->where('product_slug', $to)->get()->toArray());
        $this->assertArrayNotHasKey('renewal_pending', $payment->fresh()->meta ?? []);
    }

    /** The catalogue no longer knows what was paid for: nothing is done, so nothing is settled. */
    #[Test]
    public function c4b_a_paid_product_missing_from_the_catalogue_stays_open(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $products = config('statamic-payments.products');
        config(['statamic-payments.products' => ['noten' => ['name' => 'Noten', 'amount_cent' => 100]]]);

        $this->catchUpFails();
        $this->assertArrayHasKey('renewal_pending', $payment->fresh()->meta);

        config(['statamic-payments.products' => $products]);
        $this->catchUp();
        $this->assertSame('2027-02-22', $this->end());
    }

    #[Test]
    public function c5_an_access_without_an_end_keeps_having_none(): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-02-22 12:05:00');
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-03-22 12:00:00');
        $this->assertSame(Subscription::STATUS_COMPLETED, Subscription::sole()->status);
        Entitlement::sole()->forceFill(['expires_at' => null])->save();

        $this->catchUp();

        $this->assertNull($this->end(), 'the catch-up gave a lasting access an end');
        $this->assertArrayNotHasKey('renewal_pending', $payment->fresh()->meta ?? []);
    }

    public static function endsBefore(): array
    {
        return ['with an end' => ['2027-01-22 12:00:00'], 'without one' => [null]];
    }

    #[Test]
    #[DataProvider('endsBefore')]
    public function c7_a_cancellation_before_the_catch_up_keeps_the_paid_period(?string $end): void
    {
        $this->travelTo('2027-01-22 12:05:00');
        Entitlement::sole()->forceFill(['expires_at' => $end])->save();
        $this->deadlockWhileRenewing(3);
        $payment = $this->cycle('2027-02-22 12:00:00');
        $this->travelTo('2027-01-25 12:00:00');
        $this->assertTrue(app(Subscriptions::class)->cancel(Subscription::sole()));

        $this->catchUp();

        $this->assertSame('2027-02-22', $this->end());
        $this->assertArrayNotHasKey('renewal_pending', $payment->fresh()->meta ?? []);
    }
}
