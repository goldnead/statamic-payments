<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\Entitlements\Models\Entitlement;
use Goldnead\IdentityContracts\ServiceProvider;
use Goldnead\StatamicPayments\Events\SubscriptionEnded;
use Goldnead\StatamicPayments\Events\SubscriptionPlanCompleted;
use Goldnead\StatamicPayments\Events\SubscriptionRenewed;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\Subscriptions;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;

class CycleCompletionTest extends TestCase
{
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
            'raten' => ['name' => 'Raten', 'amount_cent' => 5000, 'interval' => '1 month', 'times' => 2, 'grants' => 'kurs'],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $vendor = __DIR__.'/../../vendor/goldnead';
        $this->loadMigrationsFrom($vendor.'/statamic-entitlements/database/migrations');
        $this->loadMigrationsFrom($vendor.'/statamic-brand-context/database/migrations');
        $this->travelTo('2026-12-22 12:00:00');
        $first = app(Subscriptions::class)->start('raten', ['email' => 'k@example.com', 'name' => 'Kim'])->payment;
        $this->gateway->markPaid($first->provider_id);
        $this->webhook($first->provider_id);
        Entitlement::sole()->forceFill(['expires_at' => '2027-01-22 12:00:00'])->save();
        $this->travelTo('2027-01-22 12:05:00');
    }

    private function webhook(string $id): void
    {
        $this->postJson(route('statamic-payments.webhook'), ['id' => $id])->assertOk();
    }

    #[Test]
    public function provider_already_reports_completion_on_the_last_charge(): void
    {
        $subscription = Subscription::sole();
        $subscription->forceFill(['times' => 1])->save();
        $this->gateway->subscriptions[$subscription->provider_id]['status'] = Subscription::STATUS_COMPLETED;
        Event::fake([SubscriptionEnded::class, SubscriptionPlanCompleted::class]);
        $id = $this->gateway->arrive('raten', 5000, $subscription->provider_id);
        $this->webhook($id);
        $this->webhook($id);

        $this->assertSame(Subscription::STATUS_COMPLETED, $subscription->fresh()->status);
        Event::assertDispatchedTimes(SubscriptionEnded::class, 1);
        Event::assertDispatchedTimes(SubscriptionPlanCompleted::class, 1);
    }

    #[Test]
    public function a_cancellation_before_completion_is_not_overwritten(): void
    {
        $subscription = Subscription::sole();
        $subscription->forceFill(['times' => 1])->save();
        Event::fake([SubscriptionEnded::class, SubscriptionPlanCompleted::class]);
        Event::listen(SubscriptionRenewed::class, function () use ($subscription) {
            Subscription::query()->whereKey($subscription->getKey())->update(['status' => Subscription::STATUS_CANCELLED]);
        });

        $this->webhook($this->gateway->arrive('raten', 5000, $subscription->provider_id));

        $this->assertSame(Subscription::STATUS_CANCELLED, $subscription->fresh()->status);
        Event::assertNotDispatched(SubscriptionEnded::class);
        Event::assertNotDispatched(SubscriptionPlanCompleted::class);
    }

    /** Der zweite Lauf faellt genau zwischen Lesen und Schreiben des ersten. */
    #[Test]
    public function two_runs_announce_the_end_of_a_plan_once(): void
    {
        $subscription = Subscription::sole();
        $id = $this->gateway->arrive('raten', 5000, $subscription->provider_id);
        $this->webhook($id);
        $payment = Payment::query()->where('provider_id', $id)->sole();
        // Gezaehlt und bezahlt, nur der Abschluss des Plans fehlt.
        $subscription->fresh()->forceFill(['times' => 1, 'status' => 'active', 'ended_at' => null])->save();
        $payment->forceFill(['meta' => ['agreement_pending' => ['since' => now()->toIso8601String()]]])->save();

        $heard = [];
        foreach ([SubscriptionEnded::class, SubscriptionPlanCompleted::class] as $event) {
            Event::listen($event, function () use (&$heard, $event) {
                $heard[$event] = ($heard[$event] ?? 0) + 1;
            });
        }

        $second = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$second, $payment, $subscription) {
            $grammar = DB::connection()->getQueryGrammar();
            if (! $second && str_contains($sql, $grammar->wrap('ended_at').' = ')
                && str_starts_with($sql, 'update '.$grammar->wrapTable($subscription->getTable()))) {
                $second = true;
                $original = DB::getDefaultConnection();
                try {
                    // In-memory SQLite needs the original connection.
                    if (DB::connection()->getDriverName() !== 'sqlite') {
                        config(['database.connections.competitor' => config('database.connections.'.$original)]);
                        DB::setDefaultConnection('competitor');
                        $this->assertNotSame(DB::connection($original)->getPdo(), DB::connection()->getPdo());
                    }
                    app(Subscriptions::class)->recordCycle(Payment::findOrFail($payment->getKey()), $subscription->provider_id);
                } finally {
                    DB::setDefaultConnection($original);
                    DB::purge('competitor');
                }
            }
        });

        $this->artisan('payments:agreement-catch-up');

        $this->assertTrue($second);
        $this->assertSame([SubscriptionEnded::class => 1, SubscriptionPlanCompleted::class => 1], $heard);
    }

    /** Aelteste Zahlung am Abo ist eine Rate mit offenem Vermerk, die naechste Rate scheitert. */
    #[Test]
    public function a_failed_cycle_does_not_inherit_pending_work(): void
    {
        $subscription = Subscription::sole();
        // Uebernommenes Abo: die erste Zahlung haengt nicht daran.
        Payment::query()->update(['subscription_id' => null]);
        Entitlement::sole()->forceFill(['source_ref' => $subscription->provider_id])->save();
        $this->gateway->subscriptionsUnavailable = true;
        $id = $this->gateway->arrive('raten', 5000, $subscription->provider_id);
        $this->webhook($id);
        $this->assertArrayHasKey('renewal_pending', Payment::query()->where('provider_id', $id)->sole()->meta);

        $source = Payment::query()->where('provider_id', $id)->sole();
        $source->forceFill(['meta' => array_merge($source->meta, ['agreement_pending' => ['since' => now()->toIso8601String()]])])->save();

        $this->gateway->markFailedCycle('tr_gescheitert', $subscription->provider_id);
        $this->webhook('tr_gescheitert');

        $failed = Payment::query()->where('provider_id', 'tr_gescheitert')->sole();
        $this->assertSame('failed', $failed->status);
        $this->assertNull($failed->subscription_id);
        $this->assertArrayNotHasKey('renewal_pending', $failed->meta ?? []);
        $this->assertArrayNotHasKey('agreement_pending', $failed->meta ?? []);

        $this->gateway->subscriptionsUnavailable = false;
        $this->gateway->nextPaymentDates[$subscription->provider_id] = '2027-02-22 12:00:00';
        $this->artisan('payments:agreement-catch-up')->assertSuccessful();
        $this->assertArrayNotHasKey('renewal_pending', Payment::query()->where('provider_id', $id)->sole()->meta ?? []);
        $this->assertArrayNotHasKey('renewal_pending', $failed->fresh()->meta ?? []);
        $this->assertSame('2027-02-22', Entitlement::sole()->expires_at->format('Y-m-d'));
    }
}
