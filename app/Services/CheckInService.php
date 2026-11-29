<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\BusinessException;
use App\Models\Booking;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Arrival check-in of a booking code at the venue (used by the provider API and the web dashboard). */
class CheckInService
{
    private const WITH = ['activity', 'resource', 'venue.city', 'order'];

    /** How long before the booking starts the customer can be checked in (config farah.checkin.early_minutes). */
    public static function earlyMinutes(): int
    {
        return max(0, (int) config('farah.checkin.early_minutes', 120));
    }

    /** How long after a check-in it can still be undone (config farah.checkin.undo_minutes). */
    public static function undoMinutes(): int
    {
        return max(0, (int) config('farah.checkin.undo_minutes', 30));
    }

    /** The check-in window is open: from "early minutes" before the start until the booking ends. */
    public static function isOpen(Booking $booking): bool
    {
        return $booking->ends_at->isFuture() && now()->greaterThanOrEqualTo($booking->starts_at->copy()->subMinutes(self::earlyMinutes()));
    }

    public static function canUndo(Booking $booking): bool
    {
        return $booking->status === BookingStatus::CheckedIn
            && $booking->checked_in_at !== null
            && $booking->checked_in_at->greaterThan(now()->subMinutes(self::undoMinutes()));
    }

    public function checkIn(Provider $provider, string $code, ?int $venueId, User $by): Booking
    {
        return DB::transaction(function () use ($provider, $code, $venueId, $by) {
            $booking = Booking::where('code', strtoupper(trim($code)))
                ->where('provider_id', $provider->id)
                ->when($venueId, fn ($q, $id) => $q->where('venue_id', $id))
                ->with(self::WITH)
                ->lockForUpdate()
                ->first();

            if (! $booking) {
                throw new BusinessException(__('api.bookings.not_found'), 'booking_not_found', 404);
            }
            $tz = AvailabilityService::timezone();

            if ($booking->status === BookingStatus::CheckedIn) {
                throw new BusinessException(__('api.bookings.already_checked_in', ['time' => $booking->checked_in_at?->timezone($tz)->format('Y-m-d H:i')]), 'booking_used', 409);
            }
            // The state is told first: a cancelled or unpaid booking is not "finished".
            if (in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::Expired, BookingStatus::Pending], true)) {
                throw new BusinessException(__('api.bookings.cancelled'), 'booking_cancelled', 409);
            }
            if ($booking->status === BookingStatus::Completed || $booking->ends_at->isPast()) {
                throw new BusinessException(__('api.bookings.time_passed'), 'booking_finished', 409);
            }
            if ($booking->status !== BookingStatus::Confirmed) {
                throw new BusinessException(__('api.bookings.cancelled'), 'booking_cancelled', 409);
            }
            // A booking for another day (or hours away) is not an arrival: the code was read too early.
            if (! self::isOpen($booking)) {
                throw new BusinessException(__('store.checkin.too_early', [
                    'date' => $booking->starts_at->timezone($tz)->format('Y-m-d'),
                    'time' => $booking->starts_at->timezone($tz)->format('H:i'),
                    'minutes' => self::earlyMinutes(),
                ]), 'checkin_too_early', 409);
            }

            $booking->update(['status' => BookingStatus::CheckedIn, 'checked_in_at' => now(), 'checked_in_by' => $by->id]);

            return $booking->fresh(self::WITH);
        });
    }

    /** A check-in made by mistake is taken back (within a short window): the booking is "confirmed" again. */
    public function undo(Provider $provider, Booking $booking, User $by): Booking
    {
        return DB::transaction(function () use ($provider, $booking) {
            $locked = Booking::whereKey($booking->id)->where('provider_id', $provider->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new BusinessException(__('api.bookings.not_found'), 'booking_not_found', 404);
            }
            if (! self::canUndo($locked)) {
                throw new BusinessException(__('store.checkin.undo_closed', ['minutes' => self::undoMinutes()]), 'undo_closed', 409);
            }

            $locked->update(['status' => BookingStatus::Confirmed, 'checked_in_at' => null, 'checked_in_by' => null]);

            return $locked->fresh(self::WITH);
        });
    }
}
