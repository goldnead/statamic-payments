<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\OfferLink;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Antlers;

/** Accepting a follow-up offer: the link and the session it belongs to. */
class OfferLinkTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('statamic-payments.products', [
            'noten-paket' => ['name' => 'Notenpaket', 'amount_cent' => 1900],
            'begleit-cd' => ['name' => 'Begleit-CD', 'amount_cent' => 1200],
            'coaching' => ['name' => 'Coaching', 'amount_cent' => 118000],
        ]);
        $app['config']->set('statamic-payments.follow_up.enabled', true);
    }

    /** Registered before Statamic's catch-all route. */
    protected function defineWebRoutes($router): void
    {
        // A checkout in a real request, so the session is a real one.
        $router->post('/kaufen', fn () => app(Checkout::class)
            ->start('noten-paket', ['email' => 'maria@example.com'])->payment->getKey());

        // The same cart again, after a login gave the session a new id.
        $router->post('/nach-anmeldung', function () {
            session()->regenerate();

            return app(Checkout::class)
                ->start('noten-paket', ['email' => 'maria@example.com'], replaces: Payment::all())->payment->getKey();
        });

        $router->get('/danke', fn () => (string) Antlers::parse(
            '{{ payments:offer :payment="payment" product="begleit-cd" }}{{ if no_results }}none{{ else }}{{ action }}{{ /if }}{{ /payments:offer }}',
            ['payment' => (int) request('payment')],
            true,
        ));
    }

    /** Buys in the current session and lets the provider confirm it. */
    private function buy(): Payment
    {
        $payment = Payment::findOrFail((int) $this->post('/kaufen')->assertOk()->getContent());

        $payment->forceFill([
            'status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now(),
            'customer_reference' => 'cst_maria',
        ])->save();
        $this->gateway->mandates[] = 'cst_maria';

        return $payment->fresh();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherBrowser();
    }

    /** A browser of its own: a new session cookie, and nothing in the session. */
    private function otherBrowser(): void
    {
        $this->flushSession();
        $this->withCookie(config('session.cookie'), Str::random(40));
    }

    #[Test]
    public function a_payment_number_alone_charges_nobody(): void
    {
        $original = $this->buy();
        $this->otherBrowser();

        $this->post(route('statamic-payments.offer.accept'), [
            'payment' => $original->getKey(), 'product' => 'coaching', 'confirmed' => '1',
        ])->assertSessionHasErrors('offer');

        $this->post(route('statamic-payments.offer.accept', ['payPayment' => $original->getKey(), 'payProduct' => 'coaching']), [
            'confirmed' => '1',
        ])->assertSessionHasErrors('offer');

        $this->assertSame(0, $this->gateway->charged);
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    public function even_the_buyers_own_session_needs_the_signed_link(): void
    {
        $original = $this->buy();

        $this->post(route('statamic-payments.offer.accept'), [
            'payment' => $original->getKey(), 'product' => 'begleit-cd', 'confirmed' => '1',
        ])->assertSessionHasErrors('offer');

        $this->assertSame(0, $this->gateway->charged);
    }

    #[Test]
    public function the_buyer_accepts_through_the_link_of_the_page(): void
    {
        $original = $this->buy();
        $link = html_entity_decode($this->get('/danke?payment='.$original->getKey())->getContent());

        $this->post($link, ['confirmed' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->gateway->charged);
        $this->assertSame('begleit-cd', Payment::where('parent_payment_id', $original->id)->sole()->product);
    }

    #[Test]
    public function an_accepted_offer_can_carry_the_next_one(): void
    {
        $original = $this->buy();
        $upsell = Payment::create([
            'provider' => $original->provider, 'provider_id' => 'tr_upsell', 'product' => 'coaching', 'amount_cent' => 118000, 'currency' => 'EUR',
            'status' => Payment::STATUS_PAID, 'paid_at' => now(), 'email' => 'maria@example.com',
            'customer_reference' => 'cst_maria', 'parent_payment_id' => $original->getKey(),
        ]);

        $link = html_entity_decode($this->get('/danke?payment='.$upsell->getKey())->getContent());
        $this->post($link, ['confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->gateway->charged);

        $this->otherBrowser();
        $this->assertSame('none', trim($this->get('/danke?payment='.$upsell->getKey())->getContent()));
    }

    #[Test]
    public function the_page_gives_no_link_to_another_browser(): void
    {
        $original = $this->buy();
        $this->otherBrowser();

        $this->assertSame('none', trim($this->get('/danke?payment='.$original->getKey())->getContent()));
    }

    #[Test]
    public function a_forwarded_link_is_worth_nothing_in_another_browser(): void
    {
        $link = OfferLink::to($this->buy(), 'begleit-cd');
        $this->otherBrowser();

        $this->post($link, ['confirmed' => '1'])->assertSessionHasErrors('offer');

        $this->assertSame(0, $this->gateway->charged);
    }

    #[Test]
    public function the_link_fixes_payment_and_product(): void
    {
        $original = $this->buy();
        $link = OfferLink::to($original, 'begleit-cd');

        // Swapped in the address: the signature breaks.
        $this->post(str_replace('begleit-cd', 'coaching', $link), ['confirmed' => '1'])->assertSessionHasErrors('offer');
        $this->assertSame(0, $this->gateway->charged);

        // Added to the form: ignored.
        $this->post($link, ['confirmed' => '1', 'product' => 'coaching', 'payProduct' => 'coaching', 'payment' => 999]);
        $this->assertSame('begleit-cd', Payment::where('parent_payment_id', $original->id)->sole()->product);
    }

    #[Test]
    public function the_link_expires(): void
    {
        $link = OfferLink::to($this->buy(), 'begleit-cd');
        $this->travel(OfferLink::MINUTES + 1)->minutes();

        $this->post($link, ['confirmed' => '1'])->assertSessionHasErrors('offer');

        $this->assertSame(0, $this->gateway->charged);
    }

    #[Test]
    public function using_the_link_twice_charges_once(): void
    {
        $original = $this->buy();
        $link = OfferLink::to($original, 'begleit-cd');

        $this->post($link, ['confirmed' => '1'])->assertSessionHasNoErrors();
        $this->post($link, ['confirmed' => '1'])->assertSessionHasErrors('offer');

        $this->assertSame(1, $this->gateway->charged);
        $this->assertSame(1, Payment::where('parent_payment_id', $original->id)->count());
    }

    #[Test]
    public function two_browsers_naming_the_same_buyer_do_not_share_a_payment(): void
    {
        $first = (int) $this->post('/kaufen')->getContent();
        $this->assertSame($first, (int) $this->post('/kaufen')->getContent(), 'a double click is still one payment');

        $this->otherBrowser();

        $this->assertNotSame($first, (int) $this->post('/kaufen')->getContent());
    }

    #[Test]
    public function a_login_during_the_checkout_leads_back_to_the_open_payment(): void
    {
        $first = (int) $this->post('/kaufen')->getContent();

        $this->assertSame($first, (int) $this->post('/nach-anmeldung')->assertOk()->getContent());
        $this->assertSame(1, Payment::count(), 'a second payable checkout for the same order');
    }

    #[Test]
    public function an_open_payment_found_through_the_cart_gives_another_browser_no_offer(): void
    {
        $first = (int) $this->post('/kaufen')->getContent();
        $this->otherBrowser();

        $this->assertSame($first, (int) $this->post('/nach-anmeldung')->assertOk()->getContent());

        $this->assertNotContains($first, (array) session(OfferLink::SESSION_KEY, []));
    }
}
