<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\ServiceProvider;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Tests\Support\FakeGateway;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

/** A site that sells through Stripe, switched on by the setting alone. */
class StripeAsDefaultTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->forgetInstance(PaymentGateway::class);
        config(['statamic-payments.provider' => 'stripe', 'statamic-payments.stripe.key' => 'sk_test_x']);
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_1', 'url' => 'https://checkout.stripe.com/cs_1'])]);
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function sent(): array
    {
        $request = Http::recorded()->last()[0];

        return [$request->data(), $request->header('Idempotency-Key')[0] ?? ''];
    }

    #[Test]
    public function the_checkout_goes_to_stripe_with_email_and_way_back(): void
    {
        $result = app(Checkout::class)->start('noten-paket', ['email' => 'k@example.com'], cancelUrl: '/kasse');

        $this->assertSame('https://checkout.stripe.com/cs_1', $result->checkoutUrl);
        $this->assertSame('stripe', $result->payment->provider);

        [$form, $key] = $this->sent();
        $this->assertSame('k@example.com', $form['customer_email']);
        $this->assertSame(url('/kasse'), $form['cancel_url']);
        $this->assertNotSame($form['cancel_url'], $form['success_url']);
        $this->assertSame(64, strlen($key));
    }

    #[Test]
    public function a_foreign_way_back_and_a_bad_address_are_left_out(): void
    {
        app(Checkout::class)->start('noten-paket', ['email' => 'keine-adresse'], cancelUrl: 'https://evil.example/x');

        [$form] = $this->sent();
        $this->assertArrayNotHasKey('customer_email', $form);
        $this->assertSame($form['success_url'], $form['cancel_url']);
    }

    #[Test]
    public function the_key_follows_the_request(): void
    {
        $payload = ['amount' => ['currency' => 'EUR', 'value' => '19.00'], 'description' => 'X', 'redirectUrl' => 'https://a.test/1', 'idempotencyKey' => 'k'];
        $keys = [];

        foreach ([$payload, $payload, ['redirectUrl' => 'https://a.test/2'] + $payload] as $attempt) {
            app(PaymentGateway::class)->createPayment($attempt);
            $keys[] = $this->sent()[1];
        }

        $this->assertSame($keys[0], $keys[1]);
        $this->assertNotSame($keys[0], $keys[2]);
    }

    #[Test]
    public function mollies_webhook_still_asks_mollie(): void
    {
        $mollie = new class extends FakeGateway
        {
            public function provider(): string
            {
                return 'mollie';
            }
        };
        app(Gateways::class)->register('mollie', fn () => $mollie);

        $id = $mollie->createPayment(['amount' => ['currency' => 'EUR', 'value' => '19.00']])->providerId;
        $payment = Payment::create([
            'provider' => 'mollie', 'provider_id' => $id, 'product' => 'noten-paket', 'amount_cent' => 1900,
            'currency' => 'EUR', 'status' => Payment::STATUS_OPEN, 'email' => 'k@example.com',
        ]);
        $mollie->markPaid($id);

        $this->post(route('statamic-payments.webhook'), ['id' => $id])->assertOk();

        $this->assertTrue($payment->fresh()->isPaid());
        Http::assertNothingSent();
    }

    #[Test]
    public function an_answer_that_got_lost_is_asked_for_again_with_the_same_request(): void
    {
        config([
            'statamic-payments.checkout.wait_ms' => 0,
            'statamic-payments.follow_up.collect_mandate' => true,
            'statamic-payments.thanks.expires_minutes' => 30,
        ]);

        // Stripe opens the checkout, the line drops. Every attempt creates a new customer.
        $customers = 0;
        $sessions = [];
        Http::swap(new Factory);
        Http::fake([
            '*/v1/customers' => function () use (&$customers) {
                return Http::response(['id' => 'cus_'.++$customers]);
            },
            '*/v1/checkout/sessions' => function ($request) use (&$sessions) {
                $sessions[] = [$request->header('Idempotency-Key')[0], $request->data()];

                return count($sessions) === 1
                    ? throw new ConnectionException('timeout')
                    : Http::response(['id' => 'cs_1', 'url' => 'https://checkout.stripe.com/cs_1']);
            },
        ]);

        $start = fn () => app(Checkout::class)->start('noten-paket', ['email' => 'k@example.com', 'name' => 'Kim']);

        try {
            $start();
            $this->fail('The first answer was lost.');
        } catch (ProviderUnavailable) {
        }

        $this->travel(1)->minutes();
        $payment = $start()->payment->fresh();

        $this->assertSame(1, Payment::count());
        $this->assertSame(2, $customers);
        $this->assertSame($sessions[0], $sessions[1]);
        $this->assertSame('cus_1', $sessions[1][1]['customer']);
        $this->assertSame('cus_1', $payment->customer_reference);
        $this->assertArrayNotHasKey('provider_request', $payment->meta);
    }

    #[Test]
    public function a_checkout_opened_meanwhile_is_not_opened_twice(): void
    {
        $payment = app(Checkout::class)->start('noten-paket', ['email' => 'k@example.com'])->payment;
        $payment->forceFill(['meta' => [], 'customer_reference' => 'cus_first'])->save();
        config(['statamic-payments.checkout.wait_ms' => 0, 'statamic-payments.follow_up.collect_mandate' => true]);

        // The other request gets its answer while this one prepares its own.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/v1/customers' => function () use ($payment) {
            $payment->forceFill(['meta' => ['checkout_url' => 'https://checkout.stripe.com/cs_other']])->save();

            return Http::response(['id' => 'cus_late']);
        }]);

        $second = app(Checkout::class)->start('noten-paket', ['email' => 'k@example.com']);

        $this->assertSame($payment->id, $second->payment->id);
        $this->assertSame('https://checkout.stripe.com/cs_other', $second->checkoutUrl);
        $this->assertSame('cus_first', $second->payment->fresh()->customer_reference);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_payment_number_that_comes_back_is_another_payment(): void
    {
        // A database set up anew counts from 1 again, on the same Stripe
        // account. Stripe would answer with the old checkout, paid long ago.
        $keys = [];

        foreach ([1, 2] as $run) {
            $payment = app(Checkout::class)->start('noten-paket', ['email' => 'k@example.com'])->payment;
            $this->assertSame(1, $payment->id);
            $keys[] = $this->sent()[1];
            $payment->items()->delete();
            Payment::query()->truncate();
        }

        $this->assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function false_is_not_mollie(): void
    {
        config(['statamic-payments.provider' => false]);

        $this->expectException(InvalidArgumentException::class);
        app(PaymentGateway::class);
    }

    #[Test]
    public function a_binding_made_before_the_addon_boots_stays(): void
    {
        $this->app->bind(PaymentGateway::class, FakeGateway::class);
        (new ServiceProvider($this->app))->register();

        $this->assertInstanceOf(FakeGateway::class, app(PaymentGateway::class));
    }
}
