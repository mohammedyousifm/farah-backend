<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Refund;
use Illuminate\Support\Collection;

/**
 * What a refund may cover and how much the customer is entitled to: the venue's refund policy applied to an
 * order's bookings, and the checks made before a request is taken. It reads only; RefundService moves the money.
 */
class RefundPolicy
{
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

        if (! $order->isStanding()) {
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

    /** Bookings still held by the order (not cancelled or expired). */
    public function activeBookings(Order $order): Collection
    {
        return $order->bookings->filter(fn ($b) => $b->isActive())->values();
    }

    /** The active bookings a partial refund is about; all of them when no items are given. */
    public function selectedBookings(Order $order, ?array $items): Collection
    {
        $active = $this->activeBookings($order);

        if (! $items) {
            return $active;
        }

        $ids = array_unique(Refund::bookingIds($items));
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
    public function pendingBlocks(Order $order, ?array $items): bool
    {
        $pending = $order->refunds()->whereIn('status', Refund::PENDING_STATUSES)->get();

        if ($pending->isEmpty()) {
            return false;
        }
        if (! $items || $pending->contains(fn (Refund $r) => empty($r->items))) {
            return true;
        }

        $taken = $pending->flatMap(fn (Refund $r) => Refund::bookingIds($r->items))->all();
        $asked = Refund::bookingIds($items);

        return array_intersect($asked, $taken) !== [];
    }

    public function isFull(Order $order, ?array $items): bool
    {
        return ! $items || $this->selectedBookings($order, $items)->count() >= $this->activeBookings($order)->count();
    }
}
