<?php

namespace Goldnead\StatamicPayments\Tests\Feature;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\RefundLines;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\Refunds;
use Goldnead\StatamicPayments\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CreatePaymentRefundRequest;
use Mollie\Api\Http\Requests\GetPaginatedPaymentRefundsRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/**
 * The Control Panel screen.
 *
 * This one lists who bought what for how much, so who may look at it is the
 * first thing worth a test.
 */
class CpScreenTest extends TestCase
{
    protected function payment(array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'provider' => 'fake',
            'provider_id' => 'tr_'.uniqid(),
            'product' => 'noten-paket',
            'amount_cent' => 1900,
            'currency' => 'EUR',
            'status' => Payment::STATUS_PAID,
            'email' => 'kaeufer@example.com',
            'name' => 'Maria Beispiel',
        ], $overrides));
    }

    protected function user()
    {
        return tap(User::make()->email(uniqid().'@example.com')->makeSuper())->save();
    }

    /**
     * Signed in, may open the Control Panel, may not open this screen.
     *
     * (`makeSuper()` takes no argument. Passing `false` still makes a
     * superuser, which is how this test first proved the opposite of what it
     * claimed.)
     */
    protected function userWithoutPermission()
    {
        $role = tap(Role::make('nur-cp')->addPermission('access cp'))->save();

        return tap(User::make()->email(uniqid().'@example.com')->assignRole($role))->save();
    }

    private function refundBrand(): object
    {
        $context = new class
        {
            public ?int $id = 7;

            public bool $broken = false;

            public function multiBrandEnabled(): bool
            {
                if ($this->broken) {
                    throw new \RuntimeException;
                }

                return true;
            }

            public function hasCurrent(): bool
            {
                return $this->id !== null;
            }

            public function currentId(): ?int
            {
                return $this->id;
            }

            public function runFor($id, $callback)
            {
                return $callback();
            }
        };
        $this->app->instance('brand-context', $context);

        return $context;
    }

    private function brandedPayment(array $attributes): Payment
    {
        $this->refundBrand();

        return $this->payment(['brand_id' => 7] + $attributes);
    }

    private function previewRefund(Payment $payment, array $data): array
    {
        $show = "/cp/utilities/payments/$payment->id";
        $this->from($show)->post("$show/refund", $data, ['X-Inertia' => 'true'])
            ->assertRedirect($show)->assertSessionHasNoErrors()
            ->assertSessionHas("payments.preview.$payment->id");

        return session("payments.preview.$payment->id");
    }

    private function confirmRefund(string $url, array $data): void
    {
        $this->post($url, $data, ['X-Inertia' => 'true'])
            ->assertRedirect(Str::beforeLast($url, '/refund'))
            ->assertSessionHas('success', __('statamic-payments::messages.refund_submitted'));
    }

    private function emptyRefunds(): MockResponse
    {
        return MockResponse::ok(['count' => 0, '_embedded' => ['refunds' => []],
            '_links' => ['self' => ['href' => 'x', 'type' => 'application/hal+json'], 'next' => null, 'previous' => null]]);
    }

    #[Test]
    public function inertia_shows_the_refund_preview_only_on_the_redirect(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake();
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_preview']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $this->actingAs($this->user());
        $quote = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]]);

        $show = "/cp/utilities/payments/$payment->id";
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => ''];
        $this->assertSame('3.00', $quote['amount']);
        $this->get($show, $headers)->assertOk()->assertJsonPath('props.refund.preview', $quote);
        $this->get($show, $headers)->assertOk()->assertJsonPath('props.refund.preview', null);
        $this->assertDatabaseCount('payment_refund_requests', 0);
        Http::assertNothingSent();
    }

    #[Test]
    public function single_brand_refund_needs_no_context(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake(['*/v1/refunds?*' => Http::response(['data' => []]),
            '*/v1/refunds' => Http::response(['id' => 're_single', 'status' => 'succeeded'])]);
        Event::fake([PaymentRefunded::class]);
        $payment = $this->payment(['provider' => 'stripe', 'provider_id' => 'pi_single', 'brand_id' => 0]);
        $this->assertTrue(app(RefundRequests::class)->ownsPayment(new Payment(['brand_id' => null])));
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $token = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]])['token'];
        $this->confirmRefund($url, ['token' => $token, 'confirmed' => true]);
        $this->assertSame(300, $payment->fresh()->refunded_cent);
    }

    #[Test]
    public function unmirrored_dashboard_refund_blocks_the_post(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake(['*/v1/refunds?*' => Http::response(['data' => [['id' => 're_external', 'amount' => 300, 'status' => 'succeeded']]])]);
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_external']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $token = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]])['token'];
        $this->postJson($url, ['token' => $token, 'confirmed' => true])->assertConflict();
        Http::assertSent(fn ($request) => $request['payment_intent'] === 'pi_external');
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->assertDatabaseCount('payment_refund_requests', 0);
    }

    #[Test]
    public function only_an_orphan_without_reference_expires(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake(['*/v1/refunds?*' => Http::response(['data' => []]),
            '*/v1/refunds' => Http::response(['id' => 're_retry', 'status' => 'pending'])]);
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_retry']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $data = ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]];
        DB::table('payment_refund_requests')->insert(['payment_id' => $payment->id, 'token' => (string) Str::uuid(), 'created_at' => now(), 'amount_cent' => 300, 'lines' => '[]']);
        $this->actingAs($this->user())->postJson($url, $data)->assertConflict();
        $this->travel(16)->minutes();
        $token = $this->previewRefund($payment, $data)['token'];
        $this->confirmRefund($url, ['token' => $token, 'confirmed' => true]);
        $this->travel(16)->minutes();
        $this->postJson($url, $data)->assertConflict();
        $this->assertDatabaseHas('payment_refund_requests', ['reference' => 're_retry']);
    }

    #[Test]
    public function a_retry_after_an_unanswered_refund_carries_the_same_key(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake(['*/v1/refunds?*' => Http::response(['data' => []]),
            '*/v1/refunds' => Http::sequence()
                ->push(['error' => ['message' => 'down']], 500)
                ->push(['id' => 're_retry', 'status' => 'pending'])]);
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_retry']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $data = ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]];
        $this->actingAs($this->user());

        $first = $this->previewRefund($payment, $data)['token'];
        $this->postJson($url, ['token' => $first, 'confirmed' => true])->assertStatus(502);
        $this->travel(16)->minutes();
        $second = $this->previewRefund($payment, $data)['token'];
        $this->confirmRefund($url, ['token' => $second, 'confirmed' => true]);

        $keys = Http::recorded(fn ($request) => $request->method() === 'POST')
            ->map(fn (array $pair) => [$pair[0]->header('Idempotency-Key')[0] ?? null, $pair[0]['metadata']['payments_refund'] ?? null])
            ->all();
        $this->assertSame([[$first, $first], [$first, $first]], array_values($keys));
        $this->assertDatabaseHas('payment_refund_requests', ['token' => $first, 'reference' => 're_retry']);
    }

    #[Test]
    public function mollie_failures_with_zero_refunded_release_and_reverse(): void
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('Mollie v2 lacks the mock client');
        }
        $amount = ['value' => '3.00', 'currency' => 'EUR'];
        $client = new MockMollieClient([
            GetPaymentRequest::class => MockResponse::ok([
                'resource' => 'payment', 'id' => 'tr_example', 'mode' => 'test', 'status' => 'paid',
                'amount' => ['value' => '19.00', 'currency' => 'EUR'],
                'amountRefunded' => ['value' => '0.00', 'currency' => 'EUR'],
                '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/payments/tr_example', 'type' => 'application/hal+json']],
            ]),
            GetPaginatedPaymentRefundsRequest::class => MockResponse::ok(['count' => 2, '_embedded' => ['refunds' => [
                ['resource' => 'refund', 'id' => 're_old', 'paymentId' => 'tr_example', 'status' => 'failed', 'amount' => $amount],
                ['resource' => 'refund', 'id' => 're_wait', 'paymentId' => 'tr_example', 'status' => 'canceled', 'amount' => $amount],
            ]], '_links' => ['self' => ['href' => 'x', 'type' => 'application/hal+json'], 'next' => null, 'previous' => null]]),
        ], true);
        $this->app->instance(PaymentGateway::class, new MollieGateway($client));
        Event::fake([PaymentRefunded::class, RefundReversed::class]);
        $payment = $this->brandedPayment(['provider' => 'mollie', 'provider_id' => 'tr_example', 'fulfilled_at' => now()]);
        app(Refunds::class)->record($payment, 300, 're_old');
        DB::table('payment_refund_requests')->insert(['payment_id' => $payment->id, 'token' => (string) Str::uuid(), 'reference' => 're_wait', 'created_at' => now(), 'amount_cent' => 300, 'lines' => '[]']);
        $this->postJson('/!/statamic-payments/webhook', ['id' => 'tr_example'])->assertOk();
        $this->assertDatabaseCount('payment_refund_requests', 0);
        $this->assertSame(0, $payment->fresh()->refunded_cent);
        Event::assertDispatchedTimes(RefundReversed::class, 1);
    }

    #[Test]
    public function reversal_restores_only_the_failed_line(): void
    {
        Event::fake([PaymentRefunded::class, RefundReversed::class]);
        $payment = $this->payment();
        $refunds = app(Refunds::class);
        $allocation = app(RefundLines::class);
        foreach (['cd' => 300, 'shirt' => 1600] as $product => $amount) {
            $item = $payment->items()->create(['product' => $product, 'name' => $product, 'amount_cent' => $amount]);
            $lines = $allocation->quote($payment->fresh(), [['payment_item_id' => $item->id, 'quantity' => 1]]);
            $refunds->record($payment, $amount, 're_'.$product, $lines);
        }
        $refunds->releaseFailed($payment, ['id' => 're_shirt', 'amount' => 1600]);
        $this->assertSame(300, $payment->fresh()->refunded_cent);
        $this->assertNotNull($payment->fresh()->refunded_at);
        $this->assertSame(['re_cd'], $payment->fresh()->meta['refunds']);
        $this->assertSame([$item->id], array_keys($allocation->available($payment->fresh())));
        $id = DB::table('payment_refunds')->where('reference', 're_shirt')->value('id');
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->refundId === $id && $event->lines === $lines);
        Event::assertDispatched(RefundReversed::class, fn ($event) => $event->refundId === $id && $event->amountCent === 1600 && $event->lines === $lines);
    }

    #[Test]
    public function unallocated_money_blocks_new_line_refunds(): void
    {
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_dashboard']);
        foreach (['cd', 'shirt'] as $name) {
            $item = $payment->items()->create(['product' => $name, 'name' => $name, 'amount_cent' => 950]);
        }
        Event::fake([PaymentRefunded::class]);
        app(Refunds::class)->record($payment, 950, 're_external');
        $this->actingAs($this->user())->postJson("/cp/utilities/payments/$payment->id/refund", [
            'lines' => [['payment_item_id' => $item->id, 'quantity' => 1]],
        ])->assertUnprocessable();
    }

    #[Test]
    public function refunds_require_the_owning_brand(): void
    {
        $payment = $this->payment(['provider' => 'stripe', 'provider_id' => 'pi_brand', 'brand_id' => 7]);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $data = ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]];
        $context = $this->refundBrand();
        $this->assertFalse(app(RefundRequests::class)->ownsPayment(new Payment(['brand_id' => 0])));
        $context->id = null;
        $this->postJson($url, $data)->assertNotFound();
        $context->id = 8;
        $this->postJson($url, $data)->assertNotFound();
        $context->id = 7;
        $token = $this->previewRefund($payment, $data)['token'];
        $context->broken = true;
        $this->postJson($url, ['token' => $token, 'confirmed' => true])->assertNotFound();
    }

    #[Test]
    public function mollie_rejection_frees_the_reservation(): void
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('Mollie v2 lacks the mock client');
        }
        $client = new MockMollieClient([GetPaginatedPaymentRefundsRequest::class => $this->emptyRefunds(), CreatePaymentRefundRequest::class => MockResponse::error(422, 'Rejected', 'Amount refused')]);
        $this->app->instance(MollieGateway::class, new MollieGateway($client));
        $payment = $this->brandedPayment(['provider' => 'mollie', 'provider_id' => 'tr_test']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $token = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]])['token'];
        $this->postJson($url, ['token' => $token, 'confirmed' => true])->assertStatus(502);
        $this->assertDatabaseCount('payment_refund_requests', 0);
        $this->assertSame(0, $payment->fresh()->refunded_cent);
    }

    #[Test]
    public function invoice_refund_can_retry_after_stripe_rejection(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake([
            '*/v1/invoices/in_cycle' => Http::response(['payment_intent' => 'pi_cycle']),
            '*/v1/refunds?*' => Http::response(['data' => []]),
            '*/v1/refunds' => Http::sequence()->push([], 400)->push(['id' => 're_cycle', 'status' => 'succeeded']),
        ]);
        Event::fake([PaymentRefunded::class]);
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'in_cycle']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        foreach ([502, 302] as $status) {
            $token = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]])['token'];
            $this->postJson($url, ['token' => $token, 'confirmed' => true])->assertStatus($status);
            $this->assertDatabaseCount('payment_refund_requests', 0);
        }
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['payment_intent'] === 'pi_cycle');
        $this->assertSame(300, $payment->fresh()->refunded_cent);
    }

    #[Test]
    public function reservation_and_booking_roll_back_together_on_listener_failure(): void
    {
        $payment = $this->payment();
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        DB::table('payment_refund_requests')->insert(['payment_id' => $payment->id, 'token' => (string) Str::uuid(), 'reference' => 're_atomic', 'created_at' => now(), 'amount_cent' => 300, 'lines' => json_encode([['payment_item_id' => $item->id, 'quantity' => 1, 'amount_cent' => 300]])]);
        $fail = true;
        Event::listen(PaymentRefunded::class, function (PaymentRefunded $event) use (&$fail) {
            $this->assertSame(DB::table('payment_refunds')->where('reference', 're_atomic')->value('id'), $event->refundId);
            $this->assertDatabaseCount('payment_refund_requests', 0);
            if ($fail) {
                throw new \RuntimeException('retry');
            }
        });
        try {
            app(Refunds::class)->record($payment, 300, 're_atomic');
            $this->fail();
        } catch (\RuntimeException $e) {
            $this->assertSame('retry', $e->getMessage());
        }
        $this->assertDatabaseCount('payment_refund_requests', 1);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertSame(0, $payment->fresh()->refunded_cent);
        $fail = false;
        $this->assertTrue(app(Refunds::class)->record($payment, 300, 're_atomic'));
    }

    #[Test]
    public function mollie_webhook_recovers_lines_after_lost_response(): void
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('Mollie v2 lacks the mock client');
        }
        $metadata = null;
        $client = new MockMollieClient([
            CreatePaymentRefundRequest::class => function ($request) use (&$metadata) {
                $metadata = json_decode((string) $request->payload(), true)['metadata'];
                throw new \RuntimeException('response lost');
            },
            GetPaymentRequest::class => MockResponse::ok([
                'resource' => 'payment', 'id' => 'tr_example', 'mode' => 'test', 'status' => 'paid',
                'amount' => ['value' => '19.00', 'currency' => 'EUR'],
                'amountRefunded' => ['value' => '3.00', 'currency' => 'EUR'],
                '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/payments/tr_example', 'type' => 'application/hal+json']],
            ]),
            GetPaginatedPaymentRefundsRequest::class => function () use (&$metadata) {
                if ($metadata === null) {
                    return $this->emptyRefunds();
                }

                return MockResponse::ok(['count' => 1, '_embedded' => ['refunds' => [[
                    'resource' => 'refund', 'id' => 're_example', 'paymentId' => 'tr_example', 'status' => 'refunded',
                    'amount' => ['value' => '3.00', 'currency' => 'EUR'], 'metadata' => $metadata,
                ]]], '_links' => ['self' => ['href' => 'x', 'type' => 'application/hal+json'], 'next' => null, 'previous' => null]]);
            },
        ], true);
        $this->app->instance(PaymentGateway::class, new MollieGateway($client));
        Event::fake([PaymentRefunded::class]);
        $payment = $this->brandedPayment(['provider' => 'mollie', 'provider_id' => 'tr_example', 'fulfilled_at' => now()]);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $token = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]])['token'];
        $this->postJson($url, ['token' => $token, 'confirmed' => true])->assertStatus(502);
        $this->assertSame(['payments_refund' => $token], $metadata);
        $this->assertDatabaseHas('payment_refund_requests', ['token' => $token, 'reference' => null]);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/!/statamic-payments/webhook', ['id' => 'tr_example'])->assertOk();
        }
        $this->assertSame(300, $payment->fresh()->refunded_cent);
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->lines[0]['payment_item_id'] === $item->id);
        $this->assertDatabaseCount('payment_refund_requests', 0);
    }

    #[Test]
    public function a_stripe_session_refund_survives_a_lost_post_response(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake([
            '*/v1/checkout/sessions/cs_test' => Http::response(['payment_intent' => 'pi_resolved']),
            '*/v1/refunds?*' => Http::response(['data' => []]),
            '*/v1/refunds' => Http::failedConnection(),
        ]);
        Event::fake([PaymentRefunded::class]);
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'cs_test']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 500]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $quote = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]]);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $token = $quote['token'];
        $confirm = ['token' => $token, 'confirmed' => true];
        $this->postJson($url, $confirm)->assertStatus(502);
        $this->postJson($url, $confirm)->assertConflict();
        Event::assertNotDispatched(PaymentRefunded::class);

        $refunds = app(Refunds::class);
        $refunds->fromProvider($payment, ['id' => 're_dashboard', 'amount' => 100]);
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->amountCent === 100 && $event->lines === null);
        $refunds->fromProvider($payment, ['id' => 're_recovered', 'amount' => 500, 'token' => $token]);
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->amountCent === 500 && $event->lines[0]['payment_item_id'] === $item->id);
        $this->assertDatabaseCount('payment_refund_requests', 0);
    }

    #[Test]
    public function viewing_payments_does_not_allow_refunds(): void
    {
        $role = tap(Role::make('viewer')->addPermission('access cp')->addPermission('access payments utility'))->save();
        $user = tap(User::make()->email('viewer@example.com')->assignRole($role))->save();
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_test']);
        Http::fake();
        $this->actingAs($user)->postJson("/cp/utilities/payments/$payment->id/refund", ['confirmed' => true])->assertForbidden();
        Http::assertNothingSent();
    }

    #[Test]
    public function stripe_refunds_shipping_and_discounted_units_once_after_confirmation(): void
    {
        config(['statamic-payments.stripe.key' => 'test']);
        Http::fake(['*/v1/refunds?*' => Http::sequence()->push(['data' => []])->push(['data' => [['id' => 're_test', 'amount' => 1100, 'status' => 'succeeded']]]),
            '*/v1/refunds' => Http::sequence()->push(['id' => 're_test', 'status' => 'succeeded'])->push(['id' => 're_last', 'status' => 'succeeded'])]);
        Event::fake([PaymentRefunded::class]);
        $payment = $this->brandedPayment(['provider' => 'stripe', 'provider_id' => 'pi_test']);
        $cd = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'quantity' => 2, 'amount_cent' => 800, 'discount_cent' => 1]);
        $shipping = $payment->items()->create(['product' => 'shipping', 'name' => 'Versand', 'quantity' => 1, 'amount_cent' => 301]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $role = tap(Role::make('refunds')->addPermission('access cp')->addPermission('access payments utility')->addPermission('refund payments'))->save();
        $this->actingAs(tap(User::make()->email('agent@example.com')->assignRole($role))->save());

        $lines = [['payment_item_id' => $cd->id, 'quantity' => 1], ['payment_item_id' => $shipping->id, 'quantity' => 1]];
        $this->post($url, ['lines' => [$lines[1], $lines[1]]], ['X-Inertia' => 'true'])->assertRedirect()->assertSessionHasErrors('lines.0.payment_item_id');
        $quote = $this->previewRefund($payment, compact('lines'));
        $this->assertSame('11.00', $quote['amount']);
        $token = $quote['token'];
        $this->post($url, compact('token'), ['X-Inertia' => 'true'])->assertRedirect()->assertSessionHasErrors('confirmed');
        Http::assertNothingSent();
        $confirm = ['token' => $token, 'confirmed' => true];
        $this->confirmRefund($url, $confirm);
        $this->postJson($url, $confirm)->assertConflict();
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['payment_intent'] === 'pi_test' && (int) $request['amount'] === 1100 && $request->hasHeader('Idempotency-Key', $token));

        $this->assertFalse(app(Refunds::class)->record($payment, 1100, 're_test'));
        $this->assertSame(1100, $payment->fresh()->refunded_cent);
        $stored = json_decode(DB::table('payment_refunds')->value('lines'), true);
        $this->assertSame([799, 301], array_column($stored, 'amount_cent'));
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->lines == $stored && $event->amountCent === 1100);
        $this->postJson($url, compact('lines'))->assertUnprocessable();
        $last = $this->previewRefund($payment, ['lines' => [$lines[0]]]);
        $this->assertSame('8.00', $last['amount']);
        $this->confirmRefund($url, ['token' => $last['token'], 'confirmed' => true]);
        $this->assertSame(1900, $payment->fresh()->refunded_cent);
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->amountCent === 800 && $event->isFull && $event->lines[0]['amount_cent'] === 800);
    }

    #[Test]
    public function mollie_keeps_lines_until_the_completed_refund_arrives(): void
    {
        if (! class_exists(MockMollieClient::class)) {
            $this->markTestSkipped('Mollie v2 lacks the mock client');
        }
        $client = new MockMollieClient([GetPaginatedPaymentRefundsRequest::class => $this->emptyRefunds(), CreatePaymentRefundRequest::class => MockResponse::ok([
            'resource' => 'refund', 'id' => 're_mollie', 'status' => 'pending', 'paymentId' => 'tr_example',
            'amount' => ['currency' => 'EUR', 'value' => '3.00'],
        ])], true);
        $this->app->instance(MollieGateway::class, new MollieGateway($client));
        Event::fake([PaymentRefunded::class]);
        $payment = $this->brandedPayment(['provider' => 'mollie', 'provider_id' => 'tr_example']);
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        $url = "/cp/utilities/payments/$payment->id/refund";
        $this->actingAs($this->user());
        $quote = $this->previewRefund($payment, ['lines' => [['payment_item_id' => $item->id, 'quantity' => 1]]]);
        $client->assertSentCount(0);
        $confirm = ['token' => $quote['token'], 'confirmed' => true];
        $this->confirmRefund($url, $confirm);
        $this->postJson($url, $confirm)->assertConflict();
        $this->post($url, $confirm, ['X-Inertia' => 'true'])->assertRedirect()
            ->assertSessionHasErrors(['refund' => __('statamic-payments::messages.refund_check')]);
        $this->assertDatabaseCount('payment_refund_requests', 1);
        $client->assertSentCount(2);
        Event::assertNotDispatched(PaymentRefunded::class);

        $refunds = app(Refunds::class);
        $this->assertTrue($refunds->record($payment, 300, 're_mollie'));
        $this->assertFalse($refunds->record($payment, 300, 're_mollie'));
        $this->assertSame(300, $payment->fresh()->refunded_cent);
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
        Event::assertDispatched(PaymentRefunded::class, fn ($event) => $event->lines[0]['payment_item_id'] === $item->id);
        $this->assertDatabaseCount('payment_refund_requests', 0);
    }

    #[Test]
    public function mismatched_line_totals_roll_back_the_claim(): void
    {
        $payment = $this->payment();
        $item = $payment->items()->create(['product' => 'cd', 'name' => 'CD', 'amount_cent' => 300]);
        try {
            app(Refunds::class)->record($payment, 301, 're_wrong', [
                ['payment_item_id' => $item->id, 'quantity' => 1, 'amount_cent' => 300],
            ]);
            $this->fail();
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_refunds', 0);
            $this->assertSame(0, $payment->fresh()->refunded_cent);
        }
    }

    #[Test]
    public function it_is_closed_to_anyone_not_signed_in(): void
    {
        $this->payment();

        $this->get('/cp/utilities/payments')->assertRedirect();
    }

    #[Test]
    public function a_user_without_the_permission_is_refused(): void
    {
        $this->payment();

        $user = $this->userWithoutPermission();

        $this->actingAs($user)
            ->get('/cp/utilities/payments')
            ->assertRedirect(cp_route('index'));

        // The data behind the screen, which is the part that would leak: who
        // bought, their address, and what they paid.
        $json = $this->actingAs($user)->getJson('/cp/utilities/payments');

        $json->assertForbidden();
        $json->assertDontSee('kaeufer@example.com');
        $json->assertDontSee('Maria Beispiel');
    }

    #[Test]
    public function an_inertia_visit_gets_a_page_and_not_a_bare_array(): void
    {
        $this->payment();

        // An Inertia visit asks for JSON too. Answered with the plain listing
        // array, the Control Panel cannot read it and shows "Something went
        // wrong" on every visit, with nothing in any log.
        $response = $this->actingAs($this->user())
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => ''])
            ->getJson('/cp/utilities/payments');

        $response->assertOk();
        $response->assertHeader('x-inertia', 'true');
        $this->assertSame('statamic-payments::Payments/Index', $response->json('component'));
    }

    #[Test]
    public function every_listing_response_carries_its_columns(): void
    {
        $this->payment();

        // The Listing reads `meta.columns` from every response. Missing, it
        // throws inside its own promise: red toast, working screen, no failed
        // request to chase.
        $response = $this->actingAs($this->user())->getJson('/cp/utilities/payments');

        $this->assertIsArray($response->json('meta.columns'));
        $this->assertSame('created_at', $response->json('meta.columns.0.field'));
    }

    #[Test]
    public function the_amount_is_shown_as_money_and_not_as_cents(): void
    {
        $this->payment(['amount_cent' => 1900]);

        // The integer is the truth in the database; the screen must not be the
        // place where somebody divides by a hundred.
        $row = $this->actingAs($this->user())->getJson('/cp/utilities/payments')->json('data.0');

        $this->assertSame('19.00', $row['amount']);
        $this->assertSame('EUR', $row['currency']);
    }

    #[Test]
    public function a_charged_back_payment_carries_its_badge_into_the_listing(): void
    {
        // Der Kreis ist das Einzige, was eine zurueckgebuchte Zahlung von einer
        // bezahlten unterscheidet: der Status bleibt `paid`, weil der Anbieter
        // ihn so fuehrt. Ohne diese Zusicherung faellt eine Umbenennung im
        // Resource lautlos aus und die Liste zeigt wieder nur „Bezahlt".
        $ruhig = $this->payment(['provider_id' => 'tr_ruhig']);
        $zurueck = $this->payment(['provider_id' => 'tr_zurueck', 'charged_back_at' => now()->subDay()]);

        $rows = collect($this->actingAs($this->user())->getJson('/cp/utilities/payments')->json('data'))
            ->keyBy('provider_id');

        $this->assertNull($rows['tr_ruhig']['charged_back_at']);
        $this->assertNotNull($rows['tr_zurueck']['charged_back_at']);
        $this->assertSame('Charged back', $rows['tr_zurueck']['charged_back_label']);
        $this->assertSame(Payment::STATUS_PAID, $rows['tr_zurueck']['status'], 'the provider still calls it paid');
    }

    /** Filters travel as base64-encoded JSON, the way the Listing sends them. */
    protected function filter(array $filters): string
    {
        return base64_encode(json_encode($filters));
    }

    #[Test]
    public function it_can_show_what_was_paid_but_never_fulfilled(): void
    {
        $this->payment(['fulfilled_at' => now(), 'provider_id' => 'tr_erfuellt']);
        $this->payment(['fulfilled_at' => null, 'provider_id' => 'tr_offen']);

        // The one question this screen exists for, and the one the provider
        // cannot answer: money arrived, did the buyer get anything?
        //
        // As a real scope filter, not as a query parameter of my own. The
        // Listing builds its requests from a fixed set of keys and rewrites the
        // address bar from the same set, so `?unfulfilled=1` survived exactly
        // one page load before the component replaced the filtered list with
        // the unfiltered one — while the README advertised the feature.
        $unfulfilled = $this->filter(['payment_fulfilment' => ['fulfilment' => 'unfulfilled']]);

        $response = $this->actingAs($this->user())->getJson('/cp/utilities/payments?filters='.$unfulfilled);

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame('tr_offen', $response->json('data.0.provider_id'));
    }

    #[Test]
    public function payments_cannot_be_edited_or_deleted(): void
    {
        $payment = $this->payment();
        $user = $this->user();

        $this->actingAs($user)->post('/cp/utilities/payments')->assertNotFound();
        $this->actingAs($user)->delete('/cp/utilities/payments/'.$payment->id)->assertNotFound();
        $this->actingAs($user)->patch('/cp/utilities/payments/'.$payment->id)->assertNotFound();

        $this->actingAs($user)->getJson('/cp/utilities/payments')->assertOk();

        $this->assertSame(1, Payment::count());
        $this->assertNull(Payment::first()->fulfilled_at);
        $this->assertSame(1900, Payment::first()->amount_cent);
    }

    #[Test]
    public function a_wildcard_in_the_search_is_not_a_wildcard(): void
    {
        $this->payment(['name' => 'Maria Beispiel']);
        $this->payment(['name' => '50% Rabatt', 'email' => 'rabatt@example.com']);

        $user = $this->user();

        // `%` and `_` are LIKE wildcards. Unescaped, a search for "%" returns
        // everything and reads as a filter that does not work.
        $this->assertSame(1, $this->actingAs($user)->getJson('/cp/utilities/payments?search=50%25')->json('meta.total'));
        $this->assertSame(0, $this->actingAs($user)->getJson('/cp/utilities/payments?search=_aria')->json('meta.total'));

        // And no injection either way: the value is bound, never concatenated.
        $this->assertSame(0, $this->actingAs($user)->getJson("/cp/utilities/payments?search=' OR 1=1 --")->json('meta.total'));
        $this->assertSame(2, Payment::count());
    }

    #[Test]
    public function money_sorts_by_the_integer_and_not_by_the_label(): void
    {
        $this->payment(['amount_cent' => 900, 'provider_id' => 'tr_neun']);
        $this->payment(['amount_cent' => 1900, 'provider_id' => 'tr_neunzehn']);

        // Ordering the formatted string would put "9.00" above "19.00".
        $response = $this->actingAs($this->user())->getJson('/cp/utilities/payments?sort=amount&order=desc');

        $this->assertSame('tr_neunzehn', $response->json('data.0.provider_id'));
    }

    #[Test]
    public function the_column_choice_is_honoured(): void
    {
        $this->payment();

        // Before this, the server answered every request with the same fixed
        // set of visible columns, so the picker sprang back and the saved
        // preference was ignored for ever.
        $visible = collect(
            $this->actingAs($this->user())
                ->getJson('/cp/utilities/payments?columns=status,amount')
                ->json('meta.columns')
        )->where('visible', true)->pluck('field')->all();

        $this->assertSame(['status', 'amount'], $visible);
    }

    #[Test]
    public function it_searches_and_filters(): void
    {
        $this->payment(['email' => 'maria@example.com']);
        $this->payment(['email' => 'jonas@example.com', 'status' => Payment::STATUS_FAILED]);

        $user = $this->user();

        $this->assertSame(1, $this->actingAs($user)->getJson('/cp/utilities/payments?search=jonas')->json('meta.total'));

        $failed = $this->filter(['payment_status' => ['status' => 'failed']]);
        $this->assertSame(1, $this->actingAs($user)->getJson('/cp/utilities/payments?filters='.$failed)->json('meta.total'));

        // An unrecognised status filters nothing rather than everything: an
        // empty list would read as "no payments", a different statement.
        $erfunden = $this->filter(['payment_status' => ['status' => 'erfunden']]);
        $this->assertSame(2, $this->actingAs($user)->getJson('/cp/utilities/payments?filters='.$erfunden)->json('meta.total'));
    }

    #[Test]
    public function it_refuses_to_sort_by_a_column_it_does_not_offer(): void
    {
        // Two rows whose order by `name` is the opposite of their order by
        // `created_at`, so the two possible outcomes differ. Asserting only
        // `assertOk()` proved nothing: it would pass just as happily if `sort`
        // went straight into `orderBy`.
        $alt = $this->payment(['provider_id' => 'tr_alt', 'name' => 'Zacharias']);
        $alt->forceFill(['created_at' => now()->subDays(5)])->save();
        $this->payment(['provider_id' => 'tr_neu', 'name' => 'Anna']);

        $response = $this->actingAs($this->user())
            ->getJson('/cp/utilities/payments?sort=name&order=asc');

        $response->assertOk();

        // `name` is not offered for sorting, so the column falls back to
        // `created_at` while the direction the caller asked for stands: oldest
        // first. Had `name` been used, Anna would lead.
        $this->assertSame('tr_alt', $response->json('data.0.provider_id'));
    }
}
