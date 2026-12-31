<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\GetPaginatedPaymentRefundsRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use PHPUnit\Framework\Attributes\Test;

/**
 * A host's own Mollie adapter under its own handle, for accounts that are not
 * this site's (Mollie Connect). Everything the shipped one can do has to work
 * for its rows as well.
 */
class ConnectedMollieTest extends TestCase
{
    private function connect(): MollieGateway
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('mollie/mollie-api-php v2 has no mock client');
        }

        $client = new MockMollieClient([
            GetPaymentRequest::class => MockResponse::ok([
                'resource' => 'payment', 'id' => 'tr_choir', 'mode' => 'test', 'status' => 'paid',
                'amount' => ['value' => '19.00', 'currency' => 'EUR'],
                'amountRefunded' => ['value' => '0.00', 'currency' => 'EUR'],
                '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/payments/tr_choir', 'type' => 'application/hal+json']],
            ]),
            GetPaginatedPaymentRefundsRequest::class => MockResponse::ok(['count' => 1, '_embedded' => ['refunds' => [
                ['resource' => 'refund', 'id' => 're_gone', 'paymentId' => 'tr_choir', 'status' => 'failed', 'amount' => ['value' => '19.00', 'currency' => 'EUR']],
            ]], '_links' => ['self' => ['href' => 'x', 'type' => 'application/hal+json'], 'next' => null, 'previous' => null]]),
        ]);

        $gateway = new class($client) extends MollieGateway
        {
            public function provider(): string
            {
                return 'mollie-connect';
            }
        };

        app(Gateways::class)->register('mollie-connect', fn () => $gateway);

        return $gateway;
    }

    private function payment(string $provider, string $providerId = 'tr_choir'): Payment
    {
        return Payment::query()->create([
            'product' => 'ticket', 'provider' => $provider, 'provider_id' => $providerId, 'status' => Payment::STATUS_PAID,
            'amount_cent' => 1900, 'currency' => 'EUR', 'email' => 'gast@example.com', 'paid_at' => now(),
        ]);
    }

    #[Test]
    public function a_payment_on_a_connected_account_can_be_refunded(): void
    {
        $this->connect();

        $this->assertTrue(app(RefundRequests::class)->enabled($this->payment('mollie-connect')));
    }

    #[Test]
    public function a_provider_nobody_registered_cannot(): void
    {
        $this->assertFalse(app(RefundRequests::class)->enabled($this->payment('somebody-else')));
    }

    #[Test]
    public function a_failed_refund_on_a_connected_account_is_noticed(): void
    {
        $gateway = $this->connect();
        $payment = $this->payment('mollie-connect');
        DB::table('payment_refund_requests')->insert([
            'payment_id' => $payment->id, 'token' => (string) Str::uuid(), 'reference' => 're_gone',
            'created_at' => now(), 'amount_cent' => 1900, 'lines' => '[]',
        ]);

        $this->assertSame(['re_gone'], array_column($gateway->fetch('tr_choir')->failedRefunds, 'id'));
    }
}
