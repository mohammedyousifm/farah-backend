<?php

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\BusinessException;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Services\Integrations\Contracts\PaymentGateway;
use App\Services\Integrations\Drivers\MoyasarPaymentGateway;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\RefundService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * PAYMENT_DRIVER=moyasar: hosted invoice page, webhook with the shared secret in its body, refunds in halalas.
 * Moyasar itself is faked: no test calls the real service.
 */
class MoyasarGatewayTest extends ServiceTestCase
{
    private const SECRET = 'whsec-test-0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'farah.integrations.payment.driver' => 'moyasar',
            'farah.integrations.payment.webhook_secret' => self::SECRET,
            'farah.integrations.payment.moyasar.secret_key' => 'sk_test_abc',
        ]);
        foreach ([PaymentGateway::class, PaymentService::class, RefundService::class] as $bound) {
            app()->forgetInstance($bound);
        }
        Http::preventStrayRequests();
    }

    /** A Moyasar payment as the API returns it. */
    private function moyasarPayment(Payment $payment, array $with = []): array
    {
        return $with + [
            'id' => 'pay-uuid-1', 'status' => 'paid', 'amount' => MoyasarPaymentGateway::halalas($payment->amount), 'currency' => 'SAR',
            'invoice_id' => $payment->gateway_payment_id, 'refunded' => 0,
            'source' => ['type' => 'creditcard', 'company' => 'mada', 'message' => 'APPROVED'],
        ];
    }

    private function fakeInvoice(string $id = 'inv-uuid-1'): void
    {
        Http::fake(['api.moyasar.com/v1/invoices' => Http::response(['id' => $id, 'status' => 'initiated', 'url' => "https://checkout.moyasar.com/invoices/{$id}?lang=en"], 201)]);
    }

    private function webhook(string $type, array $data, string $eventId = 'evt-1', ?string $secret = self::SECRET): bool
    {
        return app(PaymentService::class)->handleWebhook((string) json_encode([
            'id' => $eventId, 'type' => $type, 'created_at' => now()->toIso8601String(), 'secret_token' => $secret,
            'account_name' => 'Farah', 'live' => false, 'data' => $data,
        ]), null);
    }

    public function test_a_checkout_is_a_moyasar_invoice_in_halalas(): void
    {
        $this->fakeInvoice();

        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);

        $this->assertSame('moyasar', $payment->gateway);
        $this->assertSame('inv-uuid-1', $payment->gateway_payment_id);
        $this->assertSame('https://checkout.moyasar.com/invoices/inv-uuid-1?lang=ar', $payment->checkout_url);

        Http::assertSent(function (Request $request) use ($payment) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.moyasar.com/v1/invoices'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('sk_test_abc:'))
                && $request['amount'] === (int) round($payment->amount * 100)
                && $request['currency'] === 'SAR'
                && str_contains($request['success_url'], '/payments/return/'.$payment->reference.'/')
                && ! empty($request['expired_at']);
        });
    }

    public function test_a_paid_webhook_is_read_back_from_moyasar_and_confirms_the_order(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Http::fake(['api.moyasar.com/v1/payments/pay-uuid-1' => Http::response($this->moyasarPayment($payment))]);

        $this->assertTrue($this->webhook('payment_paid', $this->moyasarPayment($payment)));

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame('pay-uuid-1', $payment->gateway_payment_id); // refunds are made against the payment, not the invoice
        $this->assertSame('mada', $payment->method);
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        // The shared secret is never kept with the event.
        $this->assertArrayNotHasKey('secret_token', WebhookEvent::where('event_id', 'evt-1')->firstOrFail()->payload);
        // The same event again changes nothing.
        $this->assertFalse($this->webhook('payment_paid', $this->moyasarPayment($payment)));
    }

    public function test_a_webhook_with_the_wrong_secret_is_refused_without_calling_moyasar(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Http::fake(['api.moyasar.com/v1/payments/*' => Http::response($this->moyasarPayment($payment))]);

        foreach (['guess', null, ''] as $secret) {
            try {
                $this->webhook('payment_paid', $this->moyasarPayment($payment), 'evt-forged', $secret);
                $this->fail('forged webhook accepted');
            } catch (BusinessException $e) {
                $this->assertSame('invalid_signature', $e->errorCode);
            }
        }

        $this->assertSame(PaymentStatus::Initiated, $payment->fresh()->status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/payments/'));
    }

    public function test_a_paid_webhook_moyasar_does_not_confirm_changes_nothing(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        // The body says "paid", Moyasar itself says the payment failed.
        Http::fake(['api.moyasar.com/v1/payments/pay-uuid-1' => Http::response($this->moyasarPayment($payment, ['status' => 'failed']))]);

        $this->assertTrue($this->webhook('payment_paid', $this->moyasarPayment($payment)));

        $this->assertSame(PaymentStatus::Initiated, $payment->fresh()->status);
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_a_declined_attempt_leaves_the_checkout_open_for_another_try(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);

        $this->assertTrue($this->webhook('payment_failed', $this->moyasarPayment($payment, ['status' => 'failed', 'source' => ['type' => 'creditcard', 'company' => 'mada', 'message' => 'INSUFFICIENT FUNDS']])));
        $this->assertSame(PaymentStatus::Initiated, $payment->fresh()->status);
        // The refusal is kept on the checkout and the customer is told why the order still waits.
        $this->assertSame('declined: INSUFFICIENT FUNDS', $payment->fresh()->failure_reason);

        // The verification notice Moyasar sends to a new webhook address is acknowledged and kept (with its code).
        $this->assertTrue($this->webhook('webhook_verification', ['webhook_id' => 'wh-1', 'verification_code' => '482913'], 'evt-verify'));
        $this->assertSame('482913', WebhookEvent::where('type', 'webhook_verification')->firstOrFail()->payload['data']['verification_code']);
    }

    public function test_a_paid_amount_that_differs_is_not_confirmed(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Http::fake(['api.moyasar.com/v1/payments/pay-uuid-1' => Http::response($this->moyasarPayment($payment, ['amount' => 100]))]);

        try {
            $this->webhook('payment_paid', $this->moyasarPayment($payment, ['amount' => 100]));
            $this->fail('a smaller amount confirmed the order');
        } catch (BusinessException $e) {
            $this->assertSame('amount_mismatch', $e->errorCode);
        }
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_the_return_page_confirms_a_payment_whose_webhook_has_not_arrived(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Http::fake(['api.moyasar.com/v1/invoices/inv-uuid-1' => Http::response([
            'id' => 'inv-uuid-1', 'status' => 'paid', 'payments' => [$this->moyasarPayment($payment, ['status' => 'failed', 'id' => 'pay-0']), $this->moyasarPayment($payment)],
        ])]);

        $this->get('/payments/return/'.$payment->reference.'/wrong-token')->assertForbidden();
        $this->assertSame(PaymentStatus::Initiated, $payment->fresh()->status);

        $this->get(route('payments.return', ['reference' => $payment->reference, 'token' => MoyasarPaymentGateway::returnToken($payment->reference)]).'?id=pay-uuid-1&status=paid&message=APPROVED')
            ->assertOk()->assertSee('تم الدفع بنجاح');

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame('pay-uuid-1', $payment->fresh()->gateway_payment_id);
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
    }

    public function test_an_unpaid_checkout_is_closed_only_after_moyasar_says_it_was_not_paid(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHours(3)]);

        // Moyasar cannot be reached: the checkout is left as it is.
        Http::fake(['api.moyasar.com/v1/invoices/inv-uuid-1' => Http::sequence()
            ->push(['message' => 'down'], 503)
            ->push(['id' => 'inv-uuid-1', 'status' => 'expired', 'payments' => []])]);
        $this->assertSame(0, app(PaymentService::class)->closeAbandoned());
        $this->assertSame(PaymentStatus::Initiated, $payment->fresh()->status);

        // Moyasar answers "not paid": now it is closed.
        $this->assertSame(1, app(PaymentService::class)->closeAbandoned());
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
    }

    public function test_a_refund_goes_to_the_moyasar_payment_in_halalas(): void
    {
        $payment = new Payment(['amount' => 80, 'currency' => 'SAR', 'gateway' => 'moyasar', 'gateway_payment_id' => 'pay-uuid-1']);
        Http::fake(['api.moyasar.com/v1/payments/pay-uuid-1/refund' => Http::sequence()
            ->push(['id' => 'pay-uuid-1', 'status' => 'refunded', 'refunded' => 2550, 'source' => ['refund_reference' => 'RRN123']])
            ->push(['type' => 'invalid_request_error', 'message' => 'Refund amount exceeds'], 400)]);

        $this->assertSame(['id' => 'RRN123', 'status' => 'succeeded'], app(PaymentGateway::class)->refund($payment, 25.50));
        Http::assertSent(fn (Request $request) => $request['amount'] === 2550);

        $this->assertSame('failed', app(PaymentGateway::class)->refund($payment, 500)['status']);
    }

    public function test_a_checkout_closed_here_is_cancelled_at_moyasar_too(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Http::fake(['api.moyasar.com/v1/invoices/inv-uuid-1/cancel' => Http::response(['id' => 'inv-uuid-1', 'status' => 'canceled'])]);

        // Paid another way (wallet, a newer checkout): the old page must stop taking money.
        $this->assertSame(1, app(PaymentService::class)->void([$payment], PaymentService::VOID_ALREADY_PAID));

        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === 'https://api.moyasar.com/v1/invoices/inv-uuid-1/cancel');
    }

    public function test_withdrawing_an_order_cancels_its_invoice_and_survives_moyasar_being_down(): void
    {
        $this->fakeInvoice();
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        Http::fake(['api.moyasar.com/v1/invoices/inv-uuid-1/cancel' => Http::response(['message' => 'down'], 503)]);

        $this->assertTrue(app(OrderService::class)->expire($order, true));

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/invoices/inv-uuid-1/cancel'));
    }
}
