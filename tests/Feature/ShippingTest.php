<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicOffers\Offers;
use Goldnead\StatamicPayments\Gateways\StripeGateway;
use Goldnead\StatamicPayments\Http\Resources\Cp\PaymentDetail;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Discount;
use Goldnead\StatamicPayments\Support\PaymentDetails;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

class ShippingTest extends TestCase
{
    private const DETAILS = ['shipping_address' => [
        'name' => 'Anna Rot', 'line1' => 'Tor 2', 'postal_code' => '10115', 'city' => 'Berlin', 'country' => 'DE',
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['statamic-payments.products.cd' => ['type' => 'physical', 'name' => 'CD', 'amount_cent' => 1000]]);
    }

    #[Test]
    public function shipping_is_added_once_after_discount_and_labelled_in_cp(): void
    {
        $checkout = app(Checkout::class);
        $shipping = new Shipping('post', 'Brief', 250);
        $payment = $checkout->start(['cd' => 2], discount: new Discount('SALE', 500), details: self::DETAILS, shipping: $shipping)->payment->fresh();
        $this->assertSame(1750, $payment->amount_cent);
        $this->assertSame('17.50', $this->gateway->lastPayload['amount']['value']);
        $this->assertEquals(['primary' => 500, 'shipping' => 0], $payment->items->pluck('discount_cent', 'kind')->all());
        $item = (new PaymentDetail($payment))->resolve()['items'][1];
        $this->assertSame('shipping', $item['kind']);
        $this->assertSame(__('statamic-payments::messages.item_kind_shipping'), $item['kind_label']);
        $this->assertSame('Brief', $item['name']);

        $full = $checkout->start('cd', discount: new Discount('ALL', 5000), details: self::DETAILS, shipping: $shipping);
        $this->assertSame(250, $full->payment->amount_cent);
        $this->assertSame(1000, $full->payment->discount_cent);
    }

    #[Test]
    public function physical_bump_requires_method_and_delivery_address_before_insert(): void
    {
        $checkout = app(Checkout::class);
        $basket = ['noten-paket', 'cd'];
        $this->assertNull($checkout->start($basket, details: self::DETAILS));
        $this->assertSame(__('statamic-payments::checkout.refused_shipping'), $checkout->refusal());
        $this->assertNull($checkout->start($basket, shipping: new Shipping('post', 'Brief', 250)));
        $this->assertSame(__('statamic-payments::checkout.refused_shipping_address'), $checkout->refusal());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, $this->gateway->created);
    }

    #[Test]
    public function pickup_needs_no_address_and_equal_prices_do_not_merge_methods(): void
    {
        $checkout = app(Checkout::class);
        $buyer = ['email' => 'lea@example.test'];
        $pickup = new Shipping('concert', 'Konzert', 0, requiresAddress: false);
        $first = $checkout->start('cd', $buyer, shipping: $pickup)->payment;
        $this->assertSame($first->id, $checkout->start('cd', $buyer, shipping: $pickup)->payment->id);
        $second = $checkout->start('cd', $buyer, shipping: new Shipping('shop', 'Laden', 0, false))->payment;
        $this->assertNotSame($first->id, $second->id);
        $this->assertArrayNotHasKey('shippingAddress', $this->gateway->lastPayload);
        $this->assertSame(1000, $checkout->resume($first)->payment->amount_cent);
        $this->assertSame('Konzert', Payment::latest('id')->first()->items->firstWhere('kind', 'shipping')->name);
    }

    #[Test]
    public function signed_reminder_restores_shipping_and_address_without_catalogue_lookup(): void
    {
        $payment = app(Checkout::class)->start('cd', ['email' => 'lea@example.test'], discount: new Discount('SALE', 100),
            details: self::DETAILS, shipping: new Shipping('post', 'Paket', 450))->payment;
        $params = ['payPayment' => $payment->id];
        $this->get(URL::temporarySignedRoute('statamic-payments.resume', now()->addHour(), $params))->assertOk()->assertSee('Paket');
        $this->post(URL::temporarySignedRoute('statamic-payments.resume.start', now()->addHour(), $params))->assertRedirect();
        $new = Payment::latest('id')->first();
        $this->assertNotSame($payment->id, $new->id);
        $this->assertNotSame($payment->provider_id, $new->provider_id);
        $this->assertSame(2, $this->gateway->created);
        $this->assertSame(1350, $new->amount_cent);
        $this->assertSame(self::DETAILS['shipping_address'], $new->meta['shipping_address']);
        $this->assertSame('Tor 2', $this->gateway->lastPayload['shippingAddress']['streetAndNumber']);
        $this->assertSame('post', $new->items->sole('kind', 'shipping')->meta['method']);
    }

    #[Test]
    public function discounted_lines_with_remainder_match_stripe_and_payment(): void
    {
        config(['statamic-payments.products.heft' => ['name' => 'Heft', 'amount_cent' => 1000]]);
        $payment = app(Checkout::class)->start(['cd' => 2, 'heft' => 1], discount: new Discount('SALE', 500),
            details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250))->payment->fresh();
        $this->assertSame(2750, $payment->amount_cent);
        $this->assertSame($payment->amount_cent, $payment->itemsTotalCent());
        $this->assertEquals(['primary' => 334, 'bump' => 166, 'shipping' => 0], $payment->items->pluck('discount_cent', 'kind')->all());
        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/*' => Http::response(['id' => 'cs_test', 'url' => 'https://example.test'])]);
        (new StripeGateway('test', 'https://api.stripe.com'))->createPayment($this->gateway->lastPayload);
        Http::assertSentCount(1);
        parse_str(Http::recorded()->first()[0]->body(), $form);
        $this->assertCount(1, $form['line_items']);
        $this->assertSame('1', $form['line_items'][0]['quantity']);
        $this->assertSame((string) $payment->amount_cent, $form['line_items'][0]['price_data']['unit_amount']);
    }

    #[Test]
    public function changed_prices_invalidate_free_shipping_even_on_a_repeat_resume(): void
    {
        $checkout = app(Checkout::class);
        $payment = $checkout->start('cd', details: self::DETAILS, shipping: new Shipping('post', 'Paket', 0))->payment;
        $this->assertNotNull($checkout->resume($payment));
        config(['statamic-payments.products.cd.amount_cent' => 900]);
        $this->assertNull($checkout->resume($payment));
        $this->assertSame(__('statamic-payments::checkout.refused_shipping_changed'), $checkout->refusal());
        $this->assertSame(2, Payment::count());
        $this->assertSame(2, $this->gateway->created);
    }

    #[Test]
    public function delivery_country_controls_availability_but_pickup_discards_shipping_data(): void
    {
        require_once __DIR__.'/../Fakes/offers-facade.php';
        Offers::$notIn = ['cd' => ['CH']];
        try {
            $checkout = app(Checkout::class);
            $details = self::DETAILS;
            $details['shipping_address']['country'] = 'ch';
            $buyer = ['country' => 'DE'];
            $this->assertNull($checkout->start('cd', $buyer, details: $details, shipping: new Shipping('post', 'Brief', 250)));
            $this->assertSame(__('statamic-payments::checkout.refused_country'), $checkout->refusal());
            $this->assertSame(0, Payment::count());
            $this->assertSame(0, $this->gateway->created);
            foreach ([$details, PaymentDetails::from($details)] as $input) {
                $payment = $checkout->start('cd', $buyer, details: $input, shipping: new Shipping('shop', 'Laden', 0, false))->payment->fresh();
                $this->assertArrayNotHasKey('shipping_address', (array) $payment->meta);
                $this->assertArrayNotHasKey('shippingAddress', $this->gateway->lastPayload);
            }
        } finally {
            Offers::$notIn = [];
        }
    }

    #[Test]
    public function shipping_handles_are_reserved_before_insert(): void
    {
        foreach (['shipping:post', 'Shipping:POST'] as $handle) {
            config(['statamic-payments.products.'.$handle => ['amount_cent' => 100]]);
            $this->assertNull(app(Checkout::class)->start(['cd', $handle], details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250)));
        }
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, $this->gateway->created);
    }

    #[Test]
    public function quote_and_order_must_fit_unsigned_int_before_insert(): void
    {
        $checkout = app(Checkout::class);
        foreach ([4294967296, 4294966296] as $amount) {
            try {
                $checkout->start('cd', details: self::DETAILS, shipping: new Shipping('post', 'Brief', $amount));
                $this->fail('Overflow accepted');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, Payment::count());
                $this->assertSame(0, $this->gateway->created);
            }
        }
        $this->assertSame(4294967295, $checkout->start('cd', details: self::DETAILS, shipping: new Shipping('post', 'Brief', 4294966295))->payment->amount_cent);
    }

    #[Test]
    public function a_negative_quote_cannot_reduce_the_price(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Shipping('post', 'Brief', -1);
    }
}
