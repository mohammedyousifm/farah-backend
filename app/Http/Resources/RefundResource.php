<?php

namespace App\Http\Resources;

use App\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Refund */
class RefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'order_id' => $this->order_id,
            'type' => $this->type,
            'amount' => $this->amount,
            // What the customer asked for, when the approved amount differs; keep_bookings = the bookings stayed.
            'requested_amount' => $this->requested_amount,
            'keep_bookings' => (bool) $this->keep_bookings,
            'items' => $this->items,
            'reason' => $this->reason,
            'status' => $this->status?->toArray(),
            'admin_notes' => $this->admin_notes,
            'processed_at' => $this->processed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
