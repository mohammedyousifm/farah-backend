<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $venue_id
 * @property int $provider_id
 * @property int|null $order_id
 * @property int $rating
 * @property string|null $comment
 * @property string $status
 * @property string|null $provider_reply
 * @property Carbon|null $replied_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order|null $order
 * @property-read Provider|null $provider
 * @property-read User|null $user
 * @property-read Venue|null $venue
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereComment($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereOrderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereProviderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereProviderReply($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereRating($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereRepliedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Review whereVenueId($value)
 *
 * @mixin \Eloquent
 */
class Review extends Model
{
    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['replied_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saved(fn (Review $r) => $r->refreshAggregates());
        static::deleted(fn (Review $r) => $r->refreshAggregates());
    }

    /** Keep venue/provider rating_avg + rating_count in sync with published reviews. */
    public function refreshAggregates(): void
    {
        foreach ([$this->venue, $this->provider] as $target) {
            if (! $target) {
                continue;
            }
            $stats = $target->reviews()->published()
                ->selectRaw('AVG(rating) as avg_rating, COUNT(*) as cnt')->toBase()->first();
            $target->forceFill([
                'rating_avg' => round((float) $stats->avg_rating, 2),
                'rating_count' => (int) $stats->cnt,
            ])->saveQuietly();
        }
    }

    /**
     * Reviews customers may see. Every customer-facing list, count and average
     * must go through this scope, so a review hidden by moderation never leaks.
     *
     * @param  Builder<Review>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', self::PUBLISHED);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class)->withTrashed();
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class)->withTrashed();
    }

    /** Flags raised by customers who found this review offensive. */
    public function reports(): HasMany
    {
        return $this->hasMany(ReviewReport::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Plain text only: a reply (or a comment) is shown to customers as written, so tags never reach them. */
    public function setProviderReplyAttribute(?string $value): void
    {
        $this->attributes['provider_reply'] = $value === null ? null : trim(strip_tags($value));
    }

    public function setCommentAttribute(?string $value): void
    {
        $this->attributes['comment'] = $value === null ? null : trim(strip_tags($value));
    }
}
