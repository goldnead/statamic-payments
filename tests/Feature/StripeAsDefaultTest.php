<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicPayments\Tests\Support\FakeGateway;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\Http;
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
}
