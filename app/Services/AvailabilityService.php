<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\BusinessException;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\Resource;
use App\Models\User;
use App\Models\Venue;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Time slots of a venue's resources.
 *
 * Working hours are wall-clock times in the business timezone (config farah.timezone);
 * everything stored and returned is UTC. A "business day" starts at opens_at and may
 * run past midnight, so 01:00 can belong to the previous day's window.
 */
class AvailabilityService
{
    public static function timezone(): string
    {
        return LocalTime::timezone();
    }

    /**
     * Opening window of the venue for a local calendar date.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null [open, close] in the business timezone
     */
    public function window(Venue $venue, CarbonInterface|string $date): ?array
    {
        $day = CarbonImmutable::parse(is_string($date) ? $date : $date->format('Y-m-d'), self::timezone())->startOfDay();
        $hours = $venue->hours->firstWhere('weekday', $day->dayOfWeek);

        if (! $hours || ! $hours->isOpen()) {
            return null;
        }

        $open = $day->setTimeFromTimeString($hours->opens_at);
        $close = $day->setTimeFromTimeString($hours->closes_at);
        if ($close->lessThanOrEqualTo($open)) {
            $close = $close->addDay();
        }

        return [$open, $close];
    }

    /**
     * Every slot of an activity on a date, per resource, with its state.
     *
     * @return array{date: string, timezone: string, is_open: bool, opens_at: ?string, closes_at: ?string,
     *               slot_minutes: int, slot_price: float, resources: array<int, array{resource: resource, slots: array<int, array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, status: string}>}>}
     */
    public function forDate(Activity $activity, CarbonInterface|string $date, bool $staff = false): array
    {
        // Unpaid holds past their payment window are released first, so they never show as booked
        // (resolved lazily: OrderService depends on this class).
        app(OrderService::class)->expireStale();

        return $this->day($activity, $date, $staff);
    }

    /**
     * forDate() without the release of expired holds: for a request that builds several days or several
     * activities and has released them once itself (OrderService::expireStale()).
     *
     * @param  iterable<BookingSlot>|null  $held  held slots the caller already loaded for these resources, covering at
     *                                            least the whole working day; read from the database when null
     * @return array{date: string, timezone: string, is_open: bool, opens_at: ?string, closes_at: ?string,
     *               slot_minutes: int, slot_price: float, resources: array<int, array{resource: resource, slots: array<int, array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, status: string}>}>}
     */
    public function day(Activity $activity, CarbonInterface|string $date, bool $staff = false, ?iterable $held = null): array
    {
        // $staff (provider schedule): a switched-off resource that still has held time on this day keeps
        // its column, so a paid booking never disappears from the counter's view.
        $venue = $activity->venue;
        $window = $this->window($venue, $date);
        $day = CarbonImmutable::parse(is_string($date) ? $date : $date->format('Y-m-d'), self::timezone())->startOfDay();
        $resources = $activity->resources;

        $result = [
            'date' => $day->format('Y-m-d'),
            'timezone' => self::timezone(),
            'is_open' => $window !== null,
            'opens_at' => $window ? $window[0]->format('H:i') : null,
            'closes_at' => $window ? $window[1]->format('H:i') : null,
            'slot_minutes' => $activity->slot_minutes,
            'slot_price' => $activity->slotPrice(),
            'resources' => [],
        ];

        $starts = $window ? $this->slotStarts($activity, $window) : [];
        $lastDay = CarbonImmutable::now(self::timezone())->startOfDay()->addDays($venue->advance_booking_days);
        $tooFar = $day->greaterThan($lastDay);

        // Held time per resource as [start, end) ranges. A slot is taken when it OVERLAPS a held range,
        // not only when it starts at the same minute: the grid may have changed since the booking was made.
        $taken = [];
        if ($starts !== [] && $resources->isNotEmpty()) {
            $gridFrom = $starts[0];
            $gridTo = end($starts)->addMinutes($activity->slot_minutes);
            $ids = $resources->pluck('id')->all();

            // Loaded by the caller: keep exactly the rows the query below would return.
            $rows = $held === null
                ? $this->overlapping($ids, $gridFrom, $gridTo)->get(['resource_id', 'starts_at', 'ends_at'])
                : collect($held)->filter(fn (BookingSlot $slot) => in_array((int) $slot->resource_id, $ids, true)
                    && $slot->ends_at !== null
                    && $slot->starts_at->getTimestamp() < $gridTo->getTimestamp()
                    && $slot->ends_at->getTimestamp() > $gridFrom->getTimestamp());

            $rows->each(function (BookingSlot $slot) use (&$taken, $activity) {
                $from = $slot->starts_at->getTimestamp();
                $taken[$slot->resource_id][] = [$from, $slot->ends_at?->getTimestamp() ?? $from + 60 * $activity->slot_minutes];
            });
        }

        $resources = $resources->filter(fn (Resource $r) => $r->is_active || ($staff && isset($taken[$r->id])))->values();
        $now = CarbonImmutable::now();
        $length = 60 * $activity->slot_minutes;

        foreach ($resources as $resource) {
            $slots = [];
            foreach ($starts as $start) {
                $from = $start->getTimestamp();
                $held = false;
                foreach ($taken[$resource->id] ?? [] as [$heldFrom, $heldTo]) {
                    if ($heldFrom < $from + $length && $heldTo > $from) {
                        $held = true;
                        break;
                    }
                }
                $status = match (true) {
                    $start->lessThanOrEqualTo($now) => 'past',
                    $held => 'booked',
                    $tooFar, ! $resource->is_active => 'closed',
                    default => 'available',
                };
                $slots[] = [
                    'starts_at' => $start->utc(),
                    'ends_at' => $start->addMinutes($activity->slot_minutes)->utc(),
                    'status' => $status,
                ];
            }
            $result['resources'][] = ['resource' => $resource, 'slots' => $slots];
        }

        return $result;
    }

    /**
     * Check a requested run of consecutive slots against the working hours and return the slot starts (UTC).
     *
     * @param  bool  $walkIn  provider booking for a customer at the counter: the first slot may already be running
     * @return array<int, CarbonImmutable>
     */
    public function assertRun(Activity $activity, CarbonInterface $startsAt, int $slots, bool $walkIn = false, bool $enforceRange = true): array
    {
        if ($slots < 1 || ($enforceRange && ($slots < $activity->min_slots || $slots > $activity->max_slots))) {
            throw new BusinessException(__('api.bookings.slots_range', ['min' => $activity->min_slots, 'max' => $activity->max_slots]), 'slots_range');
        }

        $venue = $activity->venue;
        $start = CarbonImmutable::instance($startsAt)->setTimezone(self::timezone());
        $end = $start->addMinutes($activity->slot_minutes * $slots);
        $now = CarbonImmutable::now(self::timezone());

        $earliest = $walkIn ? $now->subMinutes($activity->slot_minutes) : $now;
        if ($start->lessThanOrEqualTo($earliest)) {
            throw new BusinessException(__('api.bookings.in_the_past'), 'slot_in_past');
        }
        if (! $walkIn && $start->startOfDay()->greaterThan($now->startOfDay()->addDays($venue->advance_booking_days))) {
            throw new BusinessException(__('api.bookings.too_far', ['days' => $venue->advance_booking_days]), 'too_far_ahead');
        }

        // The start may belong to today's window or to yesterday's window running past midnight.
        foreach ([$start->startOfDay(), $start->startOfDay()->subDay()] as $day) {
            $window = $this->window($venue, $day);
            if (! $window || $start->lessThan($window[0]) || $end->greaterThan($window[1])) {
                continue;
            }
            if ($window[0]->diffInMinutes($start) % $activity->slot_minutes !== 0) {
                continue;
            }

            $starts = [];
            for ($i = 0; $i < $slots; $i++) {
                $starts[] = $start->addMinutes($activity->slot_minutes * $i)->utc();
            }

            return $starts;
        }

        throw new BusinessException(__('api.bookings.outside_hours'), 'outside_hours');
    }

    /** Provider takes slots out of sale (maintenance, private use). Returns how many were blocked. */
    public function block(Resource $resource, CarbonInterface $startsAt, int $slots, ?string $reason, User $by): int
    {
        $starts = $this->assertRun($resource->activity, $startsAt, $slots, true, false);

        $minutes = $resource->activity->slot_minutes;

        try {
            return $this->reserving(function () use ($resource, $starts, $reason, $by, $minutes) {
                if (! $this->lockFree($resource->id, $starts[0], end($starts)->addMinutes($minutes))) {
                    throw new BusinessException(__('api.bookings.slot_taken'), 'slot_taken', 409);
                }
                foreach ($starts as $start) {
                    BookingSlot::create([
                        'resource_id' => $resource->id,
                        'starts_at' => $start,
                        'ends_at' => $start->addMinutes($minutes),
                        'block_reason' => $reason ?: 'blocked',
                        'created_by' => $by->id,
                    ]);
                }

                return count($starts);
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessException(__('api.bookings.slot_taken'), 'slot_taken', 409);
        }
    }

    public function unblock(BookingSlot $slot): void
    {
        if ($slot->booking_id !== null) {
            throw new BusinessException(__('api.bookings.slot_taken'), 'slot_taken', 409);
        }

        $slot->delete();
    }

    /**
     * Held slots (bookings and provider blocks) whose time range overlaps [from, to) on the given resources.
     *
     * @param  array<int, int>  $resourceIds
     * @return Builder<BookingSlot>
     */
    public function overlapping(array $resourceIds, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return BookingSlot::whereIn('resource_id', $resourceIds)
            ->where('starts_at', '<', CarbonImmutable::instance($to)->utc())
            ->where('ends_at', '>', CarbonImmutable::instance($from)->utc());
    }

    /**
     * A transaction that decides on free time. It reads what is committed NOW, not a picture taken when it began:
     * with the database's default (repeatable read), a request that waited for the resource lock would check the
     * time against rows from before the wait and miss the booking it had just waited for.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function reserving(Closure $work): mixed
    {
        // Only a transaction that has not started yet can be given its level; it applies to the next one alone.
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return DB::transaction($work);
    }

    /**
     * The booking guard: lock the resource row, then tell whether [from, to) is free of any held time.
     * Must be called inside the reserving() transaction that inserts the slots: the lock is kept until it commits, so two
     * requests for overlapping times on one resource are decided one after the other, whatever grid each one
     * was built on. (The unique (resource_id, starts_at) key stays as a second line of defence.)
     */
    public function lockFree(int $resourceId, CarbonInterface $from, CarbonInterface $to): bool
    {
        Resource::whereKey($resourceId)->lockForUpdate()->value('id');

        return ! $this->overlapping([$resourceId], $from, $to)->exists();
    }

    /**
     * Upcoming bookings of a venue (or one activity) that no longer sit on the selling grid: outside the
     * working hours of their day, or not on a slot boundary. They stay valid and keep their time; the
     * provider is told about them after changing the slot length or the working hours.
     *
     * @return Collection<int, Booking>
     */
    public function offGrid(Venue $venue, ?Activity $only = null): Collection
    {
        $venue->unsetRelation('hours');

        return Booking::where('venue_id', $venue->id)
            ->when($only, fn ($q) => $q->where('activity_id', $only->id))
            ->whereIn('status', [BookingStatus::Pending, BookingStatus::Confirmed])
            ->where('ends_at', '>', now())
            ->with(['activity', 'resource', 'order'])
            ->orderBy('starts_at')
            ->get()
            ->reject(fn (Booking $booking) => $booking->activity && $this->onGrid($venue, $booking->activity, $booking))
            ->values();
    }

    private function onGrid(Venue $venue, Activity $activity, Booking $booking): bool
    {
        $start = CarbonImmutable::instance($booking->starts_at)->setTimezone(self::timezone());
        $end = CarbonImmutable::instance($booking->ends_at)->setTimezone(self::timezone());

        foreach ([$start->startOfDay(), $start->startOfDay()->subDay()] as $day) {
            $window = $this->window($venue, $day);
            if ($window && $start->greaterThanOrEqualTo($window[0]) && $end->lessThanOrEqualTo($window[1])
                && $window[0]->diffInMinutes($start) % $activity->slot_minutes === 0
                && $booking->slot_minutes === $activity->slot_minutes) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $window
     * @return array<int, CarbonImmutable>
     */
    private function slotStarts(Activity $activity, array $window): array
    {
        $starts = [];
        for ($t = $window[0]; $t->addMinutes($activity->slot_minutes)->lessThanOrEqualTo($window[1]); $t = $t->addMinutes($activity->slot_minutes)) {
            $starts[] = $t;
        }

        return $starts;
    }
}
