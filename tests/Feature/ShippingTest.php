<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicOffers\Offers;
use Goldnead\StatamicPayments\Gateways\StripeGateway;
use Goldnead\StatamicPayments\Http\Resources\Cp\PaymentDetail;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Portal\Display;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\Discount;
use Goldnead\StatamicPayments\Support\PaymentDetails;
use Goldnead\StatamicPayments\Support\Shipping;
use Goldnead\StatamicPayments\Tests\Support\FakeGateway;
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
    public function protected_component_blocks_the_unallocated_bundle_discount(): void
    {
        config(['statamic-payments.products.extra' => ['amount_cent' => 100],
            'statamic-payments.products.cd.price_bound' => true,
            'statamic-payments.products.pack' => ['amount_cent' => 950, 'products' => ['extra', 'cd']]]);
        $payment = app(Checkout::class)->start('pack', discount: new Discount('trial', 500),
            details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250))->payment;
        $this->assertSame(1200, $payment->amount_cent);
        $this->assertNull($payment->discount_code);
    }

    #[Test]
    public function only_the_shirt_gets_the_invoice_discount_even_on_resume(): void
    {
        config([
            'statamic-payments.products.noten' => ['type' => 'physical', 'amount_cent' => 2000, 'price_bound' => true, 'tax_class' => 'reduced'],
            'statamic-payments.products.shirt' => ['type' => 'physical', 'amount_cent' => 2500],
        ]);
        $checkout = app(Checkout::class);
        $shipping = new Shipping('post', 'Brief', 250);
        $payment = $checkout->start(['noten', 'shirt'], discount: new Discount('SALE', 1000), details: self::DETAILS, shipping: $shipping)->payment;

        foreach ([$payment, $checkout->resume($payment)->payment] as $order) {
            $this->assertSame(3750, $order->amount_cent);
            $this->assertSame([0, 1000, 0], $order->items->sortBy('id')->values()->pluck('discount_cent')->all());
            $this->assertSame([2000, 1500, 250], $order->items->sortBy('id')->values()->map->discountedTotalCent()->all());
        }
    }

    #[Test]
    public function discount_is_capped_at_unprotected_merchandise(): void
    {
        config(['statamic-payments.products.cd.price_bound' => true,
            'statamic-payments.products.fee' => ['amount_cent' => 500, 'setup_fee' => true],
            'statamic-payments.products.extra' => ['amount_cent' => 100]]);
        $start = fn ($basket) => app(Checkout::class)->start($basket, discount: new Discount('ALL', 5000),
            details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250))->payment;
        $only = $start('cd');
        $this->assertNull($only->discount_cent);
        $this->assertNull($only->discount_code);
        $payment = $start(['cd', 'fee', 'extra']);
        $this->assertSame(100, $payment->discount_cent);
        $this->assertSame([1000, 500, 0, 250], $payment->items->sortBy('id')->values()->map->discountedTotalCent()->all());
    }

    #[Test]
    public function physical_bundle_parts_require_shipping_on_primary_and_bump_lines(): void
    {
        config([
            'statamic-payments.products.kurs' => ['type' => 'course', 'digital' => false, 'amount_cent' => 100],
            'statamic-payments.products.paket' => ['type' => 'course', 'digital' => false, 'amount_cent' => 200, 'products' => ['kurs', 'cd']],
        ]);
        $checkout = app(Checkout::class);
        foreach (['paket', ['kurs', 'paket']] as $basket) {
            $this->assertNull($checkout->start($basket));
            $this->assertSame(__('statamic-payments::checkout.refused_shipping'), $checkout->refusal());
            $this->assertNull($checkout->start($basket, shipping: new Shipping('post', 'Brief', 250)));
            $this->assertSame(__('statamic-payments::checkout.refused_shipping_address'), $checkout->refusal());
        }
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, $this->gateway->created);
        $this->assertSame(450, $checkout->start('paket', details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250))->payment->amount_cent);
    }

    #[Test]
    public function delivery_cannot_bypass_digital_country_restrictions(): void
    {
        require_once __DIR__.'/../Fakes/offers-facade.php';
        $checkout = app(Checkout::class);
        $shipping = new Shipping('post', 'Brief', 250);
        $buyer = ['country' => 'CH'];
        try {
            Offers::$notIn = ['noten-paket' => ['CH']];
            foreach (['noten-paket', ['cd', 'noten-paket']] as $basket) {
                $this->assertNull($checkout->start($basket, $buyer, details: self::DETAILS, shipping: $shipping));
                $this->assertSame(__('statamic-payments::checkout.refused_country'), $checkout->refusal());
            }
            $this->assertSame(0, Payment::count());
            $this->assertSame(0, $this->gateway->created);
            Offers::$notIn = ['cd' => ['CH'], 'noten-paket' => ['DE']];
            $this->assertNotNull($checkout->start(['cd', 'noten-paket'], $buyer, details: self::DETAILS, shipping: $shipping));
        } finally {
            Offers::$notIn = [];
        }
    }

    #[Test]
    public function stripe_checks_total_with_shipping_after_discount_before_insert(): void
    {
        $gateway = new class extends FakeGateway
        {
            public function provider(): string
            {
                return 'stripe';
            }
        };
        $checkout = new Checkout($gateway, app(Catalogue::class));
        config(['statamic-payments.products.cd.amount_cent' => 99_999_999]);
        $shipping = new Shipping('post', 'Brief', 1);
        try {
            $checkout->start('cd', details: self::DETAILS, shipping: $shipping);
            $this->fail('Stripe overflow accepted');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, Payment::count());
            $this->assertSame(0, $gateway->created);
        }

        $payment = $checkout->start('cd', discount: new Discount('SALE', 1), details: self::DETAILS, shipping: $shipping)->payment;
        $this->assertSame(99_999_999, $payment->amount_cent);
    }

    #[Test]
    public function quantity_must_fit_the_column_even_with_a_higher_catalogue_limit(): void
    {
        config(['statamic-payments.products.cd.max_quantity' => 100_000]);
        $checkout = app(Checkout::class);
        $shipping = new Shipping('post', 'Brief', 1);
        $this->assertNull($checkout->start(['cd' => 65_536], details: self::DETAILS, shipping: $shipping));
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, $this->gateway->created);
        $payment = $checkout->start(['cd' => 65_535], details: self::DETAILS, shipping: $shipping)->payment;
        $this->assertSame(65_535, $payment->items->sole('kind', 'primary')->quantity);
    }

    #[Test]
    public function large_discount_is_split_exactly_without_overflow(): void
    {
        config([
            'statamic-payments.products.cd.amount_cent' => 4_000_000_000,
            'statamic-payments.products.heft' => ['amount_cent' => 1_000_000_000],
        ]);
        $payment = app(Checkout::class)->start(['cd', 'heft'], discount: new Discount('SALE', 3_000_000_001),
            details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250))->payment;
        $this->assertSame(2_000_000_249, $payment->amount_cent);
        $this->assertSame(['primary' => 2_400_000_001, 'bump' => 600_000_000, 'shipping' => 0], $payment->items->pluck('discount_cent', 'kind')->all());
    }

    #[Test]
    public function portal_deducts_the_discount_before_the_total(): void
    {
        $payment = app(Checkout::class)->start(['cd' => 2], discount: new Discount('SALE', 500),
            details: self::DETAILS, shipping: new Shipping('post', 'Brief', 250))->payment;
        $this->gateway->markPaid($payment->provider_id);
        $this->postJson(route('statamic-payments.webhook'), ['id' => $payment->provider_id]);
        $payment->refresh();
        $this->view('statamic-payments::portal.order', [
            'payment' => $payment, 'lines' => $payment->items, 'name' => 'CD', 'invoice' => null,
        ])->assertSeeInOrder([
            Display::money(2000, 'EUR'), Display::money(250, 'EUR'),
            __('statamic-payments::portal.order_discount'), Display::money(-500, 'EUR'), Display::money(1750, 'EUR'),
        ]);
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
