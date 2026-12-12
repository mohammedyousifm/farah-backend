<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One customer's flag on one public review.
 *
 * @property int $id
 * @property int $review_id
 * @property int $user_id
 * @property string|null $reason
 */
class ReviewReport extends Model
{
    protected $guarded = ['id'];

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function setReasonAttribute(?string $value): void
    {
        $this->attributes['reason'] = $value === null ? null : (trim(strip_tags($value)) ?: null);
    }
}
