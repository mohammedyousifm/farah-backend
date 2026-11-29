<?php

namespace Tests\Feature\Services;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletTransactionType;
use App\Models\LedgerEntry;
use App\Models\Setting;
use App\Models\WalletTransaction;
use App\Services\LedgerService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Services\SettlementService;
use App\Services\WalletService;

/** Money rules added after the QA round: holds, limits, reduced refunds, unpaid holds. */
class MoneyQaFixesTest extends ServiceTestCase
{
    public function test_a_settlement_never_takes_money_still_inside_its_hold_period(): void
    {
        $provider = $this->provider();
        $venue = $this->venue($provider);
        $played = $this->paidOrder($venue, 1, null, $this->slot(1));
        $this->travel(6)->days(); // the first order is past its hold now
        $this->paidOrder($venue, 2, null, $this->slot(2)); // not played yet

        // Whatever date the admin types, even next month.
        $settlement = app(SettlementService::class)->generate($provider, now()->addMonth(), $this->admin(), false);

        $this->assertEquals(90.0, $settlement->net_amount);
        $this->assertSame(0, LedgerEntry::where('settlement_id', $settlement->id)->where('available_at', '>', now())->count());
        $this->assertSame([$played->id], LedgerEntry::where('settlement_id', $settlement->id)->pluck('order_id')->unique()->values()->all());
        $this->assertTrue($settlement->period_to->lte(now('Asia/Riyadh')->endOfDay()));
    }

    public function test_a_refund_on_held_money_waits_with_the_sale_it_takes_back(): void
    {
        $provider = $this->provider();
        $order = $this->paidOrder($this->venue($provider), 1, null, $this->slot(5));
        $admin = $this->admin();

        app(RefundService::class)->createByAdmin($order, $order->total, null, 'venue closed', $admin);

        $balances = app(LedgerService::class)->balances($provider);
        $this->assertEquals(0.0, $balances['pending']);
        $this->assertEquals(0.0, $balances['available']); // not cut by a sale that was never available
    }

    public function test_manual_ledger_adjustments_are_limited_and_need_a_reason(): void
    {
        $provider = $this->provider();
        $ledger = app(LedgerService::class);

        $this->assertBusiness('invalid_amount', fn () => $ledger->adjustment($provider, -99999, 'Penalty for a breach'));
        $this->assertBusiness('invalid_amount', fn () => $ledger->adjustment($provider, 99999999999, 'Typing mistake'));
        $this->assertBusiness('invalid_amount', fn () => $ledger->adjustment($provider, 0, 'Nothing at all'));
        $this->assertBusiness('reason_required', fn () => $ledger->adjustment($provider, 50, '  '));

        $entry = $ledger->adjustment($provider, -50, 'Damaged equipment fee');
        $this->assertEquals(-50.0, $entry->amount);
        $this->assertSame(1, LedgerEntry::where('provider_id', $provider->id)->where('type', 'adjustment')->count());
    }

    public function test_wallet_additions_have_daily_limits_and_can_be_reversed_once(): void
    {
        Setting::put('wallet_daily_grant_per_customer', 300, 'finance');
        Setting::put('wallet_daily_grant_per_staff', 500, 'finance');
        $wallet = app(WalletService::class);
        $admin = $this->admin();
        $one = $this->customer('+966500000101');
        $two = $this->customer('+966500000102');

        $first = $wallet->grant($one, 200, WalletTransactionType::Compensation, 'Late start', $admin);
        $this->assertBusiness('daily_limit_customer', fn () => $wallet->grant($one, 150, WalletTransactionType::Reward, 'More', $admin));
        $wallet->grant($two, 250, WalletTransactionType::Reward, 'Loyal customer', $admin);
        $three = $this->customer('+966500000103');
        $this->assertBusiness('daily_limit_staff', fn () => $wallet->grant($three, 60, WalletTransactionType::Reward, 'Again', $admin));

        // Taking a wrong addition back: one linked negative row, once; the original row is never edited.
        $reversal = $wallet->reverseGrant($first, $admin, 'Added to the wrong customer');
        $this->assertEquals(-200.0, $reversal->amount);
        $this->assertSame($first->id, $reversal->reverses_id);
        $this->assertEquals(0.0, $wallet->balance($one));
        $this->assertEquals(200.0, WalletTransaction::find($first->id)->amount);
        $this->assertBusiness('already_reversed', fn () => $wallet->reverseGrant($first, $admin, 'Twice'));

        // Store owners have no wallet.
        $this->assertBusiness('customers_only', fn () => $wallet->grant($this->provider()->owner, 10, WalletTransactionType::Reward, 'x', $admin));
    }

    public function test_approving_less_than_asked_keeps_the_booking_unless_the_admin_says_otherwise(): void
    {
        $venue = $this->venue($this->provider());
        $admin = $this->admin();
        $refunds = app(RefundService::class);

        $order = $this->paidOrder($venue, 2, null, $this->slot(4)); // 200, flexible: 100%
        $request = $refunds->request($order, $order->user, null, 'Changed my mind');
        $this->assertEquals(200.0, $request->amount);

        $this->assertBusiness('reason_required', fn () => $refunds->approve($request, $admin, 50));
        $refunds->approve($request->fresh(), $admin, 50, 'Goodwill only');

        $order->refresh();
        $this->assertSame(OrderStatus::PartiallyRefunded, $order->status);
        $this->assertSame(BookingStatus::Confirmed, $order->bookings()->first()->status); // the customer still plays
        $this->assertTrue($request->fresh()->keep_bookings);
        $this->assertSame('partial', $request->fresh()->type);
        $this->assertEquals(200.0, $request->fresh()->requested_amount);

        // Explicit choice: reduced amount AND the booking is given up.
        $other = $this->paidOrder($venue, 1, null, $this->slot(5));
        $second = $refunds->request($other, $other->user, null, 'Cannot come');
        $refunds->approve($second, $admin, 40, 'Late request', false);
        $this->assertSame(BookingStatus::Cancelled, $other->bookings()->first()->status);
    }

    public function test_a_request_for_one_booking_cannot_be_approved_for_more_than_that_booking(): void
    {
        $venue = $this->venue($this->provider());
        $order = $this->paidLines([$this->line($venue, 1, $this->slot(4)), $this->line($venue, 2, $this->slot(6))]); // 100 + 200
        [$small, $big] = $order->bookings->all();
        $refunds = app(RefundService::class);

        $request = $refunds->request($order, $order->user, [['booking_id' => $small->id]], 'One table less');
        $this->assertBusiness('invalid_amount', fn () => $refunds->approve($request, $this->admin(), 300));

        // Another booking of the same order may be asked about meanwhile; the same one may not.
        $this->assertBusiness('refund_pending', fn () => $refunds->request($order->fresh(['venue', 'bookings']), $order->user, [['booking_id' => $small->id]], 'Again'));
        $this->assertEquals(200.0, $refunds->request($order->fresh(['venue', 'bookings']), $order->user, [['booking_id' => $big->id]], 'This one too')->amount);
    }

    public function test_a_checked_in_booking_is_not_refundable_under_the_policy(): void
    {
        $order = $this->paidOrder($this->venue($this->provider()), 1, null, $this->slot(3));
        $order->bookings()->update(['status' => BookingStatus::CheckedIn, 'checked_in_at' => now()]);
        $order = $order->fresh(['venue', 'bookings']);

        $quote = app(RefundService::class)->quote($order);
        $this->assertFalse($quote['eligible']);
        $this->assertSame('checked_in', $quote['reason']);
        $this->assertEquals(0.0, $quote['amount']);
        $this->assertBusiness('refund_not_eligible', fn () => app(RefundService::class)->request($order, $order->user, null, 'x'));
    }

    public function test_a_customer_can_hold_only_a_few_unpaid_orders_and_expiry_closes_the_checkout(): void
    {
        Setting::put('max_pending_orders_per_customer', 2, 'orders');
        $venue = $this->venue($this->provider());
        $customer = $this->customer('+966500000201');

        [$first, $payment] = $this->checkout($customer, $venue, 1, $this->slot(2));
        $this->checkout($customer, $venue, 1, $this->slot(3));
        $this->assertBusiness('too_many_pending_orders', fn () => app(OrderService::class)->createOnline($customer, [$this->line($venue, 1, $this->slot(4))]));

        // When the payment window ends the hold is released and its checkout page is closed with it.
        $first->update(['expires_at' => now()->subMinute()]);
        app(OrderService::class)->expireStale();

        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        $this->assertSame(PaymentService::VOID_ORDER_EXPIRED, $payment->fresh()->failure_reason);
        $this->assertTrue($customer->notifications()->where('data->key', 'order_expired')->exists());
        app(OrderService::class)->createOnline($customer, [$this->line($venue, 1, $this->slot(4))]); // room again
        $this->assertTrue(true);
    }
}
