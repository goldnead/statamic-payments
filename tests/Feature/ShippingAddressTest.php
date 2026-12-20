<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Gateways\StripeGateway;
use Goldnead\StatamicPayments\Http\Resources\Cp\PaymentDetail;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Fulfilment;
use Goldnead\StatamicPayments\Support\InvoiceDocument;
use Goldnead\StatamicPayments\Support\Invoices;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use PHPUnit\Framework\Attributes\Test;

class ShippingAddressTest extends TestCase
{
    private const ADDRESS = [
        'name' => 'Lea Berg', 'line1' => 'Ufer 2', 'line2' => 'Hof',
        'postal_code' => '01067', 'city' => 'Dresden', 'country' => 'DE',
    ];

    #[Test]
    public function long_fields_and_control_characters_fail_before_payment(): void
    {
        foreach ([
            'name' => 100, 'company' => 100, 'city' => 100, 'line1' => 191,
            'line2' => 191, 'postal_code' => 20, 'country' => 2,
        ] as $field => $limit) {
            foreach ([str_repeat('ü', $limit + 1), "Tor\nHaus", "DE\t", "A\0B", "A\u{2028}B"] as $value) {
                try {
                    app(Checkout::class)->start('noten-paket', details: ['shipping_address' => [$field => $value] + self::ADDRESS]);
                    $this->fail("Invalid $field accepted");
                } catch (InvalidArgumentException) {
                    $this->assertSame(0, Payment::count());
                }
            }
        }
        $this->assertSame(0, $this->gateway->created);
    }

    #[Test]
    public function shipping_is_separate_from_invoice_fields_and_visible_in_cp_and_portal(): void
    {
        Event::fake([PaymentPaid::class]);
        config(['statamic-payments.products.noten-paket.type' => 'physical']);
        $payment = app(Checkout::class)->start('noten-paket', ['email' => 'lea@example.test'], details: [
            'meta' => ['address' => ['company' => 'Buchladen', 'line1' => 'Markt 1']],
            'shipping_address' => self::ADDRESS,
        ], shipping: new Shipping('post', 'Brief', 250))->payment;
        $this->gateway->markPaid($payment->provider_id);
        app(Fulfilment::class)->handle($payment->provider_id);
        $payment->refresh();
        $this->assertTrue($payment->isPaid());
        Event::assertDispatched(PaymentPaid::class, function (PaymentPaid $event) {
            $order = $event->payment;
            $this->assertSame('Markt 1', $order->meta['address']);
            $this->assertSame('Buchladen', $order->meta['company']);
            $this->assertSame(self::ADDRESS, $order->meta['shipping_address']);
            $this->assertSame(250, $order->items->sole(fn ($line) => $line->isShipping())->amount_cent);

            return true;
        });
        // Exercise the payments invoice contract with a local invoice source.
        Invoices::forgetSources();
        try {
            Invoices::extend(fn (Payment $order) => new InvoiceDocument(
                'RE-1', $order->paid_at,
                fn () => implode("\n", [$order->meta['company'], $order->meta['address'], $order->itemsTotalCent()]),
                'RE-1.txt', 'text/plain',
            ));
            $invoice = Invoices::forPayment($payment);
            $this->assertNotNull($invoice);
            $this->assertSame("Buchladen\nMarkt 1\n".$payment->amount_cent, $invoice->bytes());
        } finally {
            Invoices::forgetSources();
        }
        $this->assertSame('Markt 1', $payment->meta['address_fields']['line1']);
        $buyer = (new PaymentDetail($payment))->resolve()['buyer'];
        $this->assertSame('Markt 1', $buyer['address']);
        $this->assertSame("Lea Berg\nUfer 2\nHof\n01067 Dresden\nDE", $buyer['shipping_address']);
        $this->view('statamic-payments::portal.order', [
            'payment' => $payment, 'lines' => $payment->items, 'name' => 'Noten', 'invoice' => $invoice,
        ])->assertSee('Markt 1')->assertSee('Ufer 2')->assertSee('RE-1');
    }

    #[Test]
    public function mollie_and_stripe_receive_shipping_with_and_without_mandate(): void
    {
        app(Checkout::class)->start('noten-paket', details: ['shipping_address' => self::ADDRESS]);
        $payload = $this->gateway->lastPayload;
        $this->assertSame([
            'givenName' => 'Lea', 'familyName' => 'Berg', 'streetAndNumber' => 'Ufer 2',
            'streetAdditional' => 'Hof', 'postalCode' => '01067', 'city' => 'Dresden', 'country' => 'DE',
        ], $payload['shippingAddress']);

        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/*' => Http::response(['id' => 'cs_test', 'url' => 'https://example.test'])]);
        $stripe = new StripeGateway('test', 'https://api.stripe.com');
        unset($payload['sequenceType']);
        $stripe->createPayment($payload);
        $stripe->createPayment($payload + ['sequenceType' => 'first']);
        foreach (Http::recorded() as $index => [$request]) {
            parse_str($request->body(), $form);
            $intent = $form['payment_intent_data'];
            $this->assertSame('Lea Berg', $intent['shipping']['name']);
            $this->assertEquals(array_diff_key(self::ADDRESS, ['name' => true]), $intent['shipping']['address']);
            $this->assertSame($index ? 'off_session' : null, $intent['setup_future_usage'] ?? null);
        }
        Http::assertSentCount(2);
    }

    #[Test]
    public function mollie_sdk_serializes_the_shipping_address(): void
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('mollie/mollie-api-php v2 has no mock client');
        }

        app(Checkout::class)->start('noten-paket', details: ['shipping_address' => self::ADDRESS], shipping: new Shipping('post', 'Brief', 250));
        $payload = $this->gateway->lastPayload;
        $client = new MockMollieClient([
            CreatePaymentRequest::class => MockResponse::created([
                'resource' => 'payment', 'id' => 'tr_abc123', 'status' => 'open',
                'amount' => $payload['amount'], 'description' => 'Noten', 'metadata' => null,
                '_links' => ['checkout' => ['href' => 'https://example.test', 'type' => 'text/html']],
            ]),
        ]);
        (new MollieGateway($client))->createPayment($payload);
        $client->assertSent(function ($pending) use ($payload) {
            $body = json_decode((string) $pending->createPsrRequest()->getBody(), true);
            $this->assertEquals($payload['shippingAddress'], $body['shippingAddress']);

            return true;
        });
    }

    #[Test]
    public function invalid_or_smuggled_shipping_fails_before_insert(): void
    {
        foreach (['bad', [], ['city' => ' '], ['country' => 'DEU'], ['country' => 'ZZ'], ['extra' => 'x'], ['name' => []]] as $bad) {
            try {
                $address = is_array($bad) && $bad ? $bad + self::ADDRESS : $bad;
                app(Checkout::class)->start('noten-paket', details: ['shipping_address' => $address]);
                $this->fail('Invalid address accepted');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, Payment::count());
            }
        }
        $this->assertSame(0, $this->gateway->created);
        $this->expectException(InvalidArgumentException::class);
        app(Checkout::class)->start('noten-paket', details: ['meta' => ['shipping_address' => self::ADDRESS]]);
    }
}
