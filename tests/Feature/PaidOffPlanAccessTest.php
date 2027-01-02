<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\Entitlements\Facades\Entitlements;
use Goldnead\Entitlements\Models\Entitlement;
use Goldnead\Entitlements\Support\SubjectReference;
use Goldnead\IdentityContracts\ServiceProvider;
use Goldnead\StatamicPayments\Integrations\EntitlementsBridge;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\Subscription;
use Goldnead\StatamicPayments\Support\Subscriptions;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;

/**
 * A payment plan dates the access while it runs, so that a plan that stops
 * paying stops giving access. With the last instalment the date has to go.
 */
class PaidOffPlanAccessTest extends TestCase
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
            'raten' => ['name' => 'Raten', 'amount_cent' => 5000, 'interval' => '1 month', 'times' => 3, 'grants' => 'kurs'],
            'abo' => ['name' => 'Abo', 'amount_cent' => 5000, 'interval' => '1 month', 'grants' => 'kurs'],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $vendor = __DIR__.'/../../vendor/goldnead';
        $this->loadMigrationsFrom($vendor.'/statamic-entitlements/database/migrations');
        $this->loadMigrationsFrom($vendor.'/statamic-brand-context/database/migrations');
        $this->travelTo('2026-01-10 12:00:00');
    }

    private function webhook(string $id): void
    {
        $this->postJson(route('statamic-payments.webhook'), ['id' => $id])->assertOk();
    }

    /** @param array<string, mixed>|null $access */
    private function buy(string $product = 'raten', ?array $access = null): Payment
    {
        $first = app(Subscriptions::class)->start($product, ['email' => 'k@example.com', 'name' => 'Kim'])->payment;

        if ($access !== null) {
            $first->forceFill(['meta' => ($first->meta ?? []) + ['access' => $access]])->save();
        }

        $this->gateway->markPaid($first->provider_id);
        $this->webhook($first->provider_id);

        return $first->fresh();
    }

    /** The provider charges the next instalment, a month later. */
    private function charge(string $product = 'raten'): string
    {
        $subscription = Subscription::sole();
        $this->travelTo(Carbon::now()->addMonthNoOverflow());
        $this->gateway->nextPaymentDates[$subscription->provider_id] = Carbon::now()->addMonthNoOverflow()->toDateString();
        $id = $this->gateway->arrive($product, 5000, $subscription->provider_id);
        $this->webhook($id);

        return $id;
    }

    private function until(): ?string
    {
        return Entitlement::query()->where('source', 'statamic-payments')->sole()->expires_at?->toDateString();
    }

    #[Test]
    public function the_last_instalment_makes_the_access_open_ended_again(): void
    {
        $first = $this->buy();
        $this->assertNull($this->until());

        $this->charge();
        $this->assertNotNull($this->until(), 'while the plan runs the access has an end');

        $last = $this->charge();
        $this->assertSame(Subscription::STATUS_COMPLETED, Subscription::sole()->status);
        $this->assertNull($this->until());

        $this->webhook($last);
        $this->webhook($first->provider_id);
        $this->assertNull($this->until());
        $this->assertSame(1, Entitlement::count());
    }

    #[Test]
    public function a_last_instalment_whose_write_failed_is_opened_by_the_catch_up(): void
    {
        $this->buy();
        $this->charge();

        $fail = 1;
        Event::listen('eloquent.updating: '.Entitlement::class, function () use (&$fail) {
            if ($fail-- > 0) {
                throw new \RuntimeException('database is gone');
            }
        });
        $last = $this->charge();
        $this->assertNotNull($this->until());

        $this->artisan('payments:agreement-catch-up')->assertSuccessful();

        $this->assertNull($this->until());
        $this->assertArrayNotHasKey('renewal_pending', Payment::query()->where('provider_id', $last)->sole()->meta ?? []);
    }

    #[Test]
    public function an_access_window_the_product_sets_stays(): void
    {
        $this->buy(access: ['days' => 365]);
        $this->charge();
        $this->charge();

        $this->assertSame('2027-01-10', $this->until());
    }

    #[Test]
    public function a_plan_cancelled_half_way_keeps_its_end(): void
    {
        $this->buy();
        $this->charge();
        app(Subscriptions::class)->cancel(Subscription::sole());

        $this->assertNotNull($this->until());
    }

    #[Test]
    public function an_unlimited_subscription_keeps_being_dated(): void
    {
        $this->buy('abo');
        $this->charge('abo');
        $this->charge('abo');

        $this->assertNotNull($this->until());
    }

    #[Test]
    public function a_last_instalment_that_settles_after_the_cancellation_still_pays_the_plan_off(): void
    {
        $this->buy();
        $this->charge();
        app(Subscriptions::class)->cancel(Subscription::sole());
        $this->charge();

        $this->assertNull($this->until());
    }

    #[Test]
    public function cancelling_a_paid_off_plan_that_was_paused_does_not_date_it_again(): void
    {
        $this->buy();
        $this->charge();
        Subscription::sole()->forceFill(['status' => Subscription::STATUS_PAUSED, 'paused_at' => now()])->save();
        $this->charge();
        app(Subscriptions::class)->cancel(Subscription::sole());

        $this->assertNull($this->until());
    }

    /** The last instalment can settle while a pause is still being set up. */
    #[Test]
    public function a_pause_that_finishes_after_the_last_instalment_does_not_date_the_access(): void
    {
        $this->buy();
        $this->charge();
        $this->charge();

        foreach (['period_end', 'immediate', 'keep'] as $mode) {
            app(EntitlementsBridge::class)->pauseFor(Subscription::sole(), $mode, Carbon::now()->addMonth(), Carbon::now()->addMonths(2));

            $this->assertNull($this->until(), $mode);
        }
    }

    #[Test]
    public function an_access_withdrawn_by_hand_does_not_come_back_with_the_last_instalment(): void
    {
        $this->buy();
        $this->charge();
        Entitlements::revoke(Entitlement::sole(), 'von Hand');
        $this->charge();

        $this->assertSame(0, Entitlement::query()->whereNull('revoked_at')->whereNull('expires_at')->count());
    }

    #[Test]
    public function an_access_withdrawn_earlier_is_not_made_permanent_either(): void
    {
        $this->buy();
        Entitlements::revoke(Entitlement::sole(), 'von Hand');
        $this->charge();
        $this->charge();

        $this->assertSame(0, Entitlement::query()->whereNull('revoked_at')->whereNull('expires_at')->count());
    }

    #[Test]
    public function a_plan_with_an_instalment_that_went_back_is_not_paid_off(): void
    {
        $this->buy();
        $second = $this->charge();
        Payment::query()->where('provider_id', $second)->update(['charged_back_at' => now()]);
        $this->charge();

        $this->assertNotNull($this->until());
    }

    #[Test]
    public function an_access_from_somewhere_else_is_not_touched(): void
    {
        $subject = new SubjectReference('email', 'k@example.com');
        Entitlements::grant($subject, 'kurs', 'manual', 'von-hand', expiresAt: Carbon::parse('2026-02-01'));

        $this->buy();
        $this->charge();
        $this->charge();

        $this->assertSame('2026-02-01', Entitlement::query()->where('source', 'manual')->sole()->expires_at->toDateString());
        $this->assertNull($this->until());
    }
}
