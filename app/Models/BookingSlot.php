<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A held slot of a resource. The unique (resource_id, starts_at) key is what
 * prevents double booking. booking_id null = blocked by the provider.
 *
 * @property int $id
 * @property int $resource_id
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property int|null $booking_id
 * @property string|null $block_reason
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read Booking|null $booking
 * @property-read \App\Models\Resource $resource
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereBlockReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereBookingId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereResourceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookingSlot whereStartsAt($value)
 *
 * @mixin \Eloquent
 */
class BookingSlot extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Every held slot carries its end (the booking's own slot length, or the activity's for a provider
        // block): AvailabilityService compares real time ranges, not only equal slot starts.
        static::creating(function (BookingSlot $slot) {
            if ($slot->ends_at === null && $slot->starts_at !== null) {
                $minutes = $slot->booking_id
                    ? Booking::whereKey($slot->booking_id)->value('slot_minutes')
                    : Activity::whereKey(Resource::whereKey($slot->resource_id)->value('activity_id'))->value('slot_minutes');
                $slot->ends_at = $slot->starts_at->copy()->addMinutes((int) ($minutes ?: 60));
            }
        });
    }

    /**
     * Whether this held time overlaps the grid slot [$from, $to) (Unix seconds). By real time overlap, not by equal
     * start: a booking made on an older grid still marks every slot it covers. A row without an end is one slot long.
     */
    public function overlaps(int $from, int $to): bool
    {
        $start = $this->starts_at->getTimestamp();

        return $start < $to && ($this->ends_at?->getTimestamp() ?? $start + ($to - $from)) > $from;
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
