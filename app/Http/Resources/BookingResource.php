<?php

namespace App\Http\Resources;

use App\Models\Booking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One reserved resource for a run of slots. `code` is the unique code the app
 * renders as text/QR; the venue verifies it via POST /provider/bookings/check-in.
 *
 * @mixin Booking
 */
class BookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status?->toArray(),
            'name' => $this->displayName(),
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'slots' => $this->slots,
            'slot_minutes' => $this->slot_minutes,
            'unit_price' => $this->unit_price, // per slot
            'total' => $this->total,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            // A refund request covering this booking is under review: the app hides "ask for a refund".
            'refund_pending' => $this->when($this->relationLoaded('order') && $this->order?->relationLoaded('pendingRefunds'), fn () => $this->order->pendingRefunds
                ->contains(fn ($refund) => empty($refund->items) || in_array($this->id, array_map(fn ($line) => (int) ($line['booking_id'] ?? 0), $refund->items), true))),
            'activity' => $this->whenLoaded('activity', fn () => ['id' => $this->activity_id, 'name' => $this->activity?->tr('name')]),
            'resource' => $this->whenLoaded('resource', fn () => ['id' => $this->resource_id, 'name' => $this->getRelation('resource')?->tr('name')]),
            'venue' => new VenueBriefResource($this->whenLoaded('venue')),
            'order' => $this->whenLoaded('order', fn () => [
                'id' => $this->order->id,
                'number' => $this->order->number,
                'status' => $this->order->status?->toArray(),
                // Enough to open the payment screen from "My bookings": amount and the end of the payment window.
                'total' => $this->order->total,
                'subtotal' => $this->order->subtotal,
                'vat_amount' => $this->order->vat_amount,
                'currency' => $this->order->currency,
                'expires_at' => $this->order->expires_at?->toIso8601String(),
                'refund_pending' => $this->when($this->order->relationLoaded('pendingRefunds'), fn () => $this->order->pendingRefunds->isNotEmpty()),
                'has_review' => $this->when(isset($this->order->reviews_exists), fn () => (bool) $this->order->reviews_exists),
            ]),
        ];
    }

    /** "Billiards - Table 3" in the current locale; the stored snapshot when the activity is not loaded. */
    private function displayName(): string
    {
        if ($this->relationLoaded('activity') && $this->relationLoaded('resource') && $this->activity && $this->getRelation('resource')) {
            return $this->activity->tr('name').' - '.$this->getRelation('resource')->tr('name');
        }

        return $this->name;
    }
}
