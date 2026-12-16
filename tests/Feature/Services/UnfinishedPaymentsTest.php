<?php

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\WalletService;
use RuntimeException;

/** Money taken, then the process broke off before the order was confirmed. */
class UnfinishedPaymentsTest extends ServiceTestCase
{
    public function test_a_wallet_payment_that_broke_off_is_finished_by_the_minute_job(): void
    {
        [$user, $order] = $this->brokenWalletPayment();

        // Neither the timeout nor the customer can close an order whose money is already taken.
        $this->travel(20)->minutes();
        app(OrderService::class)->expireStale();
        $this->assertFalse(app(OrderService::class)->expire($order->fresh(), byCustomer: true));
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);

        $this->assertSame(1, app(PaymentService::class)->finishPaid());
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        $this->assertSame(1, $this->debits($user));
        $this->assertSame(0, app(PaymentService::class)->finishPaid());
    }

    public function test_paying_again_after_a_broken_wallet_payment_takes_nothing_more(): void
    {
        [$user, $order] = $this->brokenWalletPayment();
        $before = app(WalletService::class)->balance($user);

        app(WalletService::class)->pay($user, $order->fresh(), app(PaymentService::class));

        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        $this->assertSame($before, app(WalletService::class)->balance($user));
        $this->assertSame(1, $this->debits($user));
    }

    public function test_no_card_checkout_opens_for_an_order_the_wallet_already_paid(): void
    {
        [$user, $order] = $this->brokenWalletPayment();

        try {
            app(PaymentService::class)->checkout($user, collect([$order->fresh()]));
            $this->fail('A second payment was opened.');
        } catch (BusinessException $e) {
            $this->assertSame('order_not_payable', $e->errorCode);
        }
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        $this->assertSame(1, Payment::where('user_id', $user->id)->count());
    }

    public function test_a_card_payment_for_a_withdrawn_order_is_never_kept_without_a_booking(): void
    {
        [$order, $payment] = $this->checkout($this->customer(), $this->venue($this->provider()), 1);
        app(OrderService::class)->expire($order, byCustomer: true);
        $this->paidButNotConfirmed($payment);

        app(PaymentService::class)->finishPaid();

        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
    }

    public function test_the_money_goes_back_when_the_table_is_gone(): void
    {
        $venue = $this->venue($this->provider());
        [$order, $payment] = $this->checkout($this->customer(), $venue, 1);
        app(OrderService::class)->expire($order);
        $venue->update(['status' => 'draft']); // nothing can be booked there any more
        $this->paidButNotConfirmed($payment);

        app(PaymentService::class)->finishPaid();

        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(1, Refund::where('order_id', $order->id)->count());
        $this->assertSame(0, app(PaymentService::class)->finishPaid());
    }

    public function test_a_refund_the_gateway_refuses_is_not_tried_every_minute(): void
    {
        $this->failingRefunds();
        $venue = $this->venue($this->provider());
        [$order, $payment] = $this->checkout($this->customer(), $venue, 1);
        app(OrderService::class)->expire($order);
        $venue->update(['status' => 'draft']);
        $this->paidButNotConfirmed($payment);

        app(PaymentService::class)->finishPaid();
        app(PaymentService::class)->finishPaid();

        $this->assertSame(1, Refund::where('order_id', $order->id)->count());
    }

    /** @return array{0: User, 1: Order} */
    private function brokenWalletPayment(): array
    {
        $user = $this->customer();
        $order = app(OrderService::class)->createOnline($user, [$this->line($this->venue($this->provider()), 1)]);
        app(WalletService::class)->credit($user, $order->total * 3, WalletTransactionType::Refund, ['note' => 'test']);

        $broken = new class(app(PaymentService::class)) extends PaymentService
        {
            public function __construct(PaymentService $real) {}

            public function markPaid(Payment $payment, ?string $gatewayId = null, ?string $method = null): void
            {
                throw new RuntimeException('the process died');
            }
        };

        try {
            app(WalletService::class)->pay($user, $order, $broken);
        } catch (RuntimeException) {
        }
        $this->assertSame(1, $this->debits($user));
        $this->travel(2)->minutes();

        return [$user, $order->fresh()];
    }

    private function paidButNotConfirmed(Payment $payment): void
    {
        $payment->update(['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $this->travel(2)->minutes();
    }

    private function debits(User $user): int
    {
        return WalletTransaction::where('user_id', $user->id)->where('amount', '<', 0)->count();
    }
}
