<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\Integrations\Contracts\PaymentGateway;
use App\Services\Integrations\IntegrationLogger;
use App\Support\AdminNotifier;
use App\Support\DocNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Full and partial refunds (BR-007). Commission is reversed in proportion
 * to the refunded share of the order; the slots go back on sale.
 *
 * A refund covers the whole order or some of its bookings: items = [{booking_id}].
 *
 * The money goes to the customer's Farah wallet at once, not back to the card. Only a
 * payment that was taken by mistake (slot gone, paid twice) is returned the way it came.
 *
 * Concurrency: every state change locks the order row first, and money that
 * is approved but not yet processed counts as reserved, so two admins (or an
 * admin and a dispute resolution) can never refund more than was paid.
 */
class RefundService
{
    public function __construct(
        private PaymentGateway $gateway,
        private LedgerService $ledger,
        private WalletService $wallet,
    ) {}

    /**
     * Amount the customer is entitled to under the venue's refund policy right now.
     *
     * Each booking is judged on its own start time (a table tonight and a table next week in the same order
     * do not share one percentage), and a booking the customer has already checked in to earns nothing.
     * `percent` is the single percentage when every booking gets the same one, otherwise the effective
     * percentage of the amount asked about; `bookings` carries the figure of each booking.
     */
    public function policyQuote(Order $order, ?array $items = null): array
    {
        $venue = $order->venue;
        $bookings = $this->selectedBookings($order, $items);
        $tiers = config("farah.refund_policies.{$venue->refund_policy}", [0 => 0]);

        $lines = $bookings->map(function ($booking) use ($tiers) {
            $hoursLeft = now()->diffInHours($booking->starts_at, false);
            $percent = 0;

            if ($booking->status !== BookingStatus::CheckedIn && $booking->status !== BookingStatus::Completed) {
                foreach ($tiers as $minHours => $pct) {
                    if ($hoursLeft >= $minHours) {
                        $percent = $pct;
                        break;
                    }
                }
            }

            return [
                'booking_id' => $booking->id,
                'hours_before_start' => max(0, (int) $hoursLeft),
                'percent' => $percent,
                'amount' => round($booking->total * $percent / 100, 2),
                'checked_in' => in_array($booking->status, [BookingStatus::CheckedIn, BookingStatus::Completed], true) && $booking->checked_in_at !== null,
            ];
        })->values();

        $base = round((float) $bookings->sum('total'), 2);
        $amount = round((float) $lines->sum('amount'), 2);
        $refundable = $order->refundableAmount();

        // Part of the order's money already went back without giving up a booking: the rest shrinks with it.
        if (! $items && $base > 0 && $refundable < $base) {
            $amount = round($amount * $refundable / $base, 2);
        }
        $amount = round(max(0, min($amount, $refundable)), 2);

        $percents = $lines->pluck('percent')->unique();

        return [
            'policy' => $venue->refund_policy,
            // The clock of the earliest booking being given up.
            'hours_before_start' => (int) ($lines->min('hours_before_start') ?? 0),
            'percent' => $percents->count() === 1 ? $percents->first() : ($base > 0 ? (int) round($amount / $base * 100) : 0),
            'amount' => $amount,
            'base_amount' => $items ? $base : min($base, $refundable),
            'bookings' => $lines->all(),
        ];
    }

    /**
     * What the app shows before the customer asks: the policy figures plus whether asking is possible right
     * now and, when it is not, why (`reason`): not_refundable | refund_pending | nothing_left | checked_in | policy.
     */
    public function quote(Order $order, ?array $items = null): array
    {
        $order->loadMissing('venue', 'bookings');
        $reason = null;

        if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::PartiallyRefunded, OrderStatus::Completed], true)) {
            $reason = 'not_refundable';
        } elseif ($order->refundableAmount() <= 0 || $this->activeBookings($order)->isEmpty()) {
            $reason = 'nothing_left';
        } elseif ($this->pendingBlocks($order, $items)) {
            $reason = 'refund_pending';
        }

        $quote = $reason === 'not_refundable' || $reason === 'nothing_left'
            ? ['policy' => $order->venue->refund_policy, 'hours_before_start' => 0, 'percent' => 0, 'amount' => 0.0, 'base_amount' => 0.0, 'bookings' => []]
            : $this->policyQuote($order, $items);

        if ($reason === null && $quote['amount'] <= 0) {
            $reason = collect($quote['bookings'])->every(fn ($line) => $line['checked_in']) && $quote['bookings'] !== [] ? 'checked_in' : 'policy';
        }

        return $quote + [
            'refundable_amount' => $order->refundableAmount(),
            'eligible' => $reason === null,
            'reason' => $reason,
            'message' => match ($reason) {
                null => null,
                'refund_pending' => __('api.refunds.already_requested'),
                'nothing_left' => __('api.refunds.nothing_left'),
                'checked_in' => __('api.refunds.checked_in'),
                'policy' => __('api.refunds.not_eligible'),
                default => __('api.refunds.order_not_refundable'),
            },
        ];
    }

    /** Customer asks for a refund; admin reviews it. */
    public function request(Order $order, User $by, ?array $items, ?string $reason): Refund
    {
        $refund = DB::transaction(function () use ($order, $by, $items, $reason) {
            $order = $this->lockOrder($order);
            $this->assertRefundable($order);

            // Another booking of the same order may be asked about while a request is under review;
            // the same booking (or the whole order) may not be asked about twice.
            if ($this->pendingBlocks($order, $items)) {
                throw new BusinessException(__('api.refunds.already_requested'), 'refund_pending');
            }

            // Every booking already given up (e.g. an earlier partial-percentage refund): nothing left to claim.
            if ($this->activeBookings($order)->isEmpty()) {
                throw new BusinessException(__('api.refunds.nothing_left'), 'nothing_left');
            }

            $quote = $this->policyQuote($order, $items);

            if ($quote['amount'] <= 0) {
                $checkedIn = $quote['bookings'] !== [] && collect($quote['bookings'])->every(fn ($line) => $line['checked_in']);

                throw new BusinessException(__($checkedIn ? 'api.refunds.checked_in' : 'api.refunds.not_eligible'), 'refund_not_eligible');
            }

            return Refund::create([
                'number' => DocNumber::make('RF', 'refunds'),
                'order_id' => $order->id,
                'payment_id' => $order->payment_id,
                'user_id' => $order->user_id,
                'type' => $this->isFull($order, $items) ? 'full' : 'partial',
                'amount' => $quote['amount'],
                'requested_amount' => $quote['amount'],
                'items' => $items,
                'reason' => $reason,
                'status' => RefundStatus::Requested,
                'requested_by' => $by->id,
            ]);
        });

        AdminNotifier::send(['finance'], 'admin_refund_requested', ['number' => $order->number, 'amount' => number_format((float) $refund->amount, 2)], ['order_id' => $order->id, 'refund_id' => $refund->id]);

        return $refund;
    }

    /** Admin-initiated refund of any amount (e.g. venue closed, dispute resolved). */
    public function createByAdmin(Order $order, float $amount, ?array $items, ?string $reason, User $by): Refund
    {
        $refund = DB::transaction(function () use ($order, $amount, $items, $reason, $by) {
            $order = $this->lockOrder($order);
            $this->assertRefundable($order);

            $amount = round($amount, 2);
            $available = $this->availableToRefund($order);

            if ($amount <= 0 || $amount > $available + 0.001) {
                throw new BusinessException(__('api.refunds.invalid_amount', ['max' => number_format($available, 2)]), 'invalid_amount');
            }

            // Created already approved (reserving the amount) so no half-created request is left behind.
            return Refund::create([
                'number' => DocNumber::make('RF', 'refunds'),
                'order_id' => $order->id,
                'payment_id' => $order->payment_id,
                'user_id' => $order->user_id,
                'type' => abs($amount - $order->refundableAmount()) < 0.01 ? 'full' : 'partial',
                'amount' => $amount,
                'items' => $items,
                'reason' => $reason,
                'status' => RefundStatus::Approved,
                'requested_by' => $by->id,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
            ]);
        });

        return $this->process($refund);
    }

    /**
     * Approve a customer's request. The amount may be changed, never above what the request is about: the
     * bookings it names (or what is left of the order for a whole-order request).
     *
     * Approving LESS than the customer asked for is an explicit decision with a written reason, and by default
     * it is a partial refund of money only: the bookings stay with the customer. Only when the admin says so
     * ($keepBookings = false) are the bookings still given up for the reduced amount.
     */
    public function approve(Refund $refund, User $by, ?float $amount = null, ?string $notes = null, bool $keepBookings = true): Refund
    {
        $approved = DB::transaction(function () use ($refund, $by, $amount, $notes, $keepBookings) {
            $order = $this->lockOrder($refund->order);
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RefundStatus::Requested) {
                throw new BusinessException(__('api.refunds.not_pending'), 'refund_not_pending');
            }

            $asked = round((float) ($locked->requested_amount ?? $locked->amount), 2);
            $amount = round($amount ?? $locked->amount, 2);
            $max = $this->approvalCap($order, $locked);

            if ($amount <= 0 || $amount > $max + 0.001) {
                throw new BusinessException(__('api.refunds.invalid_amount', ['max' => number_format($max, 2)]), 'invalid_amount');
            }

            $reduced = $amount < $asked - 0.001;
            if ($reduced && blank($notes)) {
                throw new BusinessException(__('api.refunds.reduction_needs_reason'), 'reason_required');
            }

            $locked->update([
                'amount' => $amount,
                'requested_amount' => $asked,
                'keep_bookings' => $reduced && $keepBookings,
                // Money only, the bookings stay: by definition a partial refund.
                'type' => $reduced && $keepBookings ? 'partial' : $locked->type,
                'status' => RefundStatus::Approved,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
                'admin_notes' => $notes,
            ]);

            return $locked;
        });

        return $this->process($approved);
    }

    /** The most that may be approved for this request: its own bookings' value, within what the order has left. */
    public function approvalCap(Order $order, Refund $refund): float
    {
        $available = $this->availableToRefund($order, $refund->id);

        if (! $refund->items) {
            return $available;
        }

        $order->loadMissing('bookings');
        $ids = array_map(fn ($line) => (int) ($line['booking_id'] ?? 0), $refund->items);

        return round(min($available, (float) $order->bookings->whereIn('id', $ids)->sum('total')), 2);
    }

    public function reject(Refund $refund, User $by, string $notes): Refund
    {
        $updated = Refund::whereKey($refund->id)->where('status', RefundStatus::Requested)
            ->update(['status' => RefundStatus::Rejected, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'admin_notes' => $notes]);

        if ($updated === 0) {
            throw new BusinessException(__('api.refunds.not_pending'), 'refund_not_pending');
        }

        $refund->refresh();

        if ($refund->user) {
            SystemNotification::send($refund->user, 'refund_rejected', ['number' => $refund->order->number, 'reason' => $notes], ['order_id' => $refund->order_id, 'refund_id' => $refund->id]);
        }

        return $refund;
    }

    /** Payment captured but the order could not be fulfilled (slot taken / venue gone): refund everything. Idempotent. */
    public function refundUnfulfillable(Order $order): void
    {
        $refund = DB::transaction(function () use ($order) {
            $order = $this->lockOrder($order);

            if ($order->isPaid() || $order->refunds()->where('reason', 'sold_out_after_payment')->whereNot('status', RefundStatus::Failed)->exists()) {
                return null;
            }

            return Refund::create([
                'number' => DocNumber::make('RF', 'refunds'),
                'order_id' => $order->id,
                'payment_id' => $order->payment_id,
                'user_id' => $order->user_id,
                'type' => 'full',
                'amount' => $order->total,
                'reason' => 'sold_out_after_payment',
                'status' => RefundStatus::Approved,
                'reviewed_at' => now(),
            ]);
        });

        if (! $refund) {
            return;
        }

        $payment = $order->payment()->first();
        $this->callGateway($refund, $payment, 'sold out');

        DB::transaction(function () use ($refund, $order, $payment) {
            $refund->update(['status' => RefundStatus::Processed, 'processed_at' => now(), 'gateway_refund_id' => $refund->gateway_refund_id]);
            $this->addToPayment($payment, $refund->amount);
            Order::whereKey($order->id)->update([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancel_reason' => 'sold_out_after_payment',
                'refunded_amount' => $refund->amount,
            ]);
        });

        if ($refund->user) {
            $toWallet = $payment?->gateway === WalletService::GATEWAY;
            SystemNotification::send($refund->user, $toWallet ? 'refund_to_wallet' : 'refund_processed', ['number' => $order->number, 'amount' => number_format($refund->amount, 2)], ['order_id' => $order->id] + ($toWallet ? ['wallet' => true] : []));
        }
    }

    /**
     * A second payment was captured for an order already paid by another one
     * (e.g. two checkout sessions): give the extra money back. The order itself
     * is untouched, so no ledger entries are written.
     */
    public function refundDuplicatePayment(Payment $payment, Order $order): ?Refund
    {
        $refund = DB::transaction(function () use ($payment, $order) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $amount = round(min($order->total, $locked->amount - $locked->refunded_amount), 2);

            if ($amount <= 0 || Refund::where('payment_id', $locked->id)->where('order_id', $order->id)
                ->where('reason', 'duplicate_payment')->whereNot('status', RefundStatus::Failed)->exists()) {
                return null;
            }

            return Refund::create([
                'number' => DocNumber::make('RF', 'refunds'),
                'order_id' => $order->id,
                'payment_id' => $locked->id,
                'user_id' => $locked->user_id,
                'type' => 'full',
                'amount' => $amount,
                'reason' => 'duplicate_payment',
                'status' => RefundStatus::Approved,
                'reviewed_at' => now(),
            ]);
        });

        if (! $refund) {
            return null;
        }

        $this->callGateway($refund, $payment, 'duplicate payment');

        DB::transaction(function () use ($refund, $payment) {
            $refund->update(['status' => RefundStatus::Processed, 'processed_at' => now(), 'gateway_refund_id' => $refund->gateway_refund_id]);
            $this->addToPayment($payment, $refund->amount);
        });

        // The customer is told the extra charge went back: an unexplained double charge reads as a theft.
        if ($refund->user) {
            SystemNotification::send($refund->user, 'duplicate_payment_refunded', ['number' => $order->number, 'amount' => number_format($refund->amount, 2)], ['order_id' => $order->id]);
        }

        return $refund->fresh();
    }

    private function process(Refund $refund): Refund
    {
        $order = $refund->order;

        // 1. Online orders are refunded to the customer's wallet (step 2, same transaction as the books).
        //    Offline sales were paid to the provider at the counter. An online order whose account
        //    is gone has no wallet, so its money goes back through the gateway.
        $toWallet = $order->channel === 'online' && $refund->user;

        if (! $toWallet && $order->channel === 'online' && $order->payment) {
            $this->callGateway($refund, $order->payment, (string) $refund->reason);
        }

        // 2. Books: order, payment, bookings, slots, ledger and wallet, all under the order lock.
        DB::transaction(function () use ($refund, $toWallet) {
            $order = $this->lockOrder($refund->order);
            $locked = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RefundStatus::Approved) {
                return; // processed concurrently
            }

            $refunded = round($order->refunded_amount + $locked->amount, 2);
            $isFull = $refunded >= $order->total - 0.01;

            // Proportional commission reversal; the last refund reverses whatever is left, so the
            // sum of reversals always equals the commission charged (no rounding drift).
            $alreadyReversed = (float) $order->refunds()->where('status', RefundStatus::Processed)->sum('commission_reversed');
            $remainingCommission = round($order->commission_amount - $alreadyReversed, 2);
            $share = $order->total > 0 ? $locked->amount / $order->total : 0;
            $commissionBack = $isFull
                ? $remainingCommission
                : min(round($order->commission_amount * $share, 2), $remainingCommission);
            $commissionBack = max(0.0, $commissionBack);

            $locked->update([
                'status' => RefundStatus::Processed,
                'processed_at' => now(),
                'commission_reversed' => $commissionBack,
                'provider_debit' => round($locked->amount - $commissionBack, 2),
                'gateway_refund_id' => $refund->gateway_refund_id,
            ]);

            $order->update([
                'refunded_amount' => $refunded,
                'status' => $isFull ? OrderStatus::Refunded : OrderStatus::PartiallyRefunded,
            ]);

            if ($order->channel === 'online') {
                $this->addToPayment($order->payment()->first(), $locked->amount);
            }

            // Bookings follow the refund's scope, not the money: a "full" request refunded at a
            // policy percentage (e.g. 50%) still gives up every remaining booking. The exception is a
            // request the admin approved for less than was asked while leaving the bookings in place.
            if ($isFull || ! $locked->keep_bookings) {
                $this->cancelBookings($order, $locked->items, $isFull || ($locked->type === 'full' && ! $locked->items));
            }
            $this->ledger->recordRefund($locked);

            if ($toWallet) {
                $this->wallet->credit($locked->user, $locked->amount, WalletTransactionType::Refund, ['order_id' => $order->id, 'refund_id' => $locked->id]);
            }
        });

        $refund->refresh();

        if ($refund->user && $refund->status === RefundStatus::Processed) {
            SystemNotification::send($refund->user, $toWallet ? 'refund_to_wallet' : 'refund_processed', ['number' => $order->number, 'amount' => number_format($refund->amount, 2)], ['order_id' => $order->id] + ($toWallet ? ['wallet' => true] : []));
        }

        return $refund;
    }

    /**
     * Return the money the way it was paid: to the wallet for a wallet payment, otherwise through
     * the gateway. Any gateway failure marks the refund failed (releasing the reserved amount).
     */
    private function callGateway(Refund $refund, ?Payment $payment, string $reason): void
    {
        if (! $payment) {
            return;
        }

        if ($payment->gateway === WalletService::GATEWAY) {
            if ($refund->user) {
                $transaction = $this->wallet->credit($refund->user, $refund->amount, WalletTransactionType::Refund, ['order_id' => $refund->order_id, 'refund_id' => $refund->id]);
                $refund->gateway_refund_id = 'wallet-'.$transaction->id;
            }

            return;
        }

        try {
            $result = IntegrationLogger::call('payment', 'refund', ['refund' => $refund->number, 'amount' => $refund->amount],
                fn () => $this->gateway->refund($payment, $refund->amount, $reason));
        } catch (\Throwable) {
            $result = null;
        }

        if (($result['status'] ?? null) !== 'succeeded') {
            $refund->update(['status' => RefundStatus::Failed]);
            throw new BusinessException(__('api.refunds.gateway_failed'), 'gateway_failed');
        }

        $refund->gateway_refund_id = $result['id'] ?? null;
    }

    private function addToPayment(?Payment $payment, float $amount): void
    {
        if (! $payment) {
            return;
        }

        $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
        $refunded = round($payment->refunded_amount + $amount, 2);

        $payment->update([
            'refunded_amount' => $refunded,
            'status' => $refunded >= $payment->amount - 0.01 ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
        ]);
    }

    private function cancelBookings(Order $order, ?array $items, bool $isFull): void
    {
        // An amount-only partial refund (goodwill, dispute settlement) gives up no booking.
        if (! $isFull && ! $items) {
            return;
        }

        $bookings = $isFull ? $this->activeBookings($order) : $this->selectedBookings($order, $items);

        app(OrderService::class)->releaseBookings($bookings);
    }

    /** Bookings still held by the order (not cancelled or expired). */
    private function activeBookings(Order $order): Collection
    {
        return $order->bookings->filter(fn ($b) => $b->isActive())->values();
    }

    /** The active bookings a partial refund is about; all of them when no items are given. */
    private function selectedBookings(Order $order, ?array $items): Collection
    {
        $active = $this->activeBookings($order);

        if (! $items) {
            return $active;
        }

        $ids = array_unique(array_map(fn ($line) => (int) ($line['booking_id'] ?? 0), $items));
        $selected = $active->whereIn('id', $ids)->values();

        if ($selected->count() !== count($ids)) {
            throw new BusinessException(__('api.refunds.invalid_items'), 'invalid_items');
        }

        return $selected;
    }

    /**
     * Is a request for these bookings blocked by one still under review? Yes when either of them is about the
     * whole order, or when they share a booking.
     */
    private function pendingBlocks(Order $order, ?array $items): bool
    {
        $pending = $order->refunds()->whereIn('status', [RefundStatus::Requested, RefundStatus::Approved])->get();

        if ($pending->isEmpty()) {
            return false;
        }
        if (! $items || $pending->contains(fn (Refund $r) => empty($r->items))) {
            return true;
        }

        $taken = $pending->flatMap(fn (Refund $r) => array_map(fn ($line) => (int) ($line['booking_id'] ?? 0), $r->items))->all();
        $asked = array_map(fn ($line) => (int) ($line['booking_id'] ?? 0), $items);

        return array_intersect($asked, $taken) !== [];
    }

    private function lockOrder(Order $order): Order
    {
        return Order::whereKey($order->id)->lockForUpdate()->firstOrFail()->load('venue', 'bookings');
    }

    /** Refundable money minus refunds already approved but not processed yet. */
    private function availableToRefund(Order $order, ?int $exceptRefundId = null): float
    {
        $reserved = (float) $order->refunds()
            ->where('status', RefundStatus::Approved)
            ->when($exceptRefundId, fn ($q) => $q->whereKeyNot($exceptRefundId))
            ->sum('amount');

        return max(0.0, round($order->refundableAmount() - $reserved, 2));
    }

    private function assertRefundable(Order $order): void
    {
        if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::PartiallyRefunded, OrderStatus::Completed], true)) {
            throw new BusinessException(__('api.refunds.order_not_refundable'), 'order_not_refundable');
        }
        if ($order->refundableAmount() <= 0) {
            throw new BusinessException(__('api.refunds.nothing_left'), 'nothing_left');
        }
    }

    private function isFull(Order $order, ?array $items): bool
    {
        return ! $items || $this->selectedBookings($order, $items)->count() >= $this->activeBookings($order)->count();
    }
}
