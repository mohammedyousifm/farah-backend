<?php

namespace App\Http\Resources;

use App\Models\Venue;
use App\Support\Thumb;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The venue as shown inside a booking or an order: where to go and who to call.
 *
 * @mixin Venue
 */
class VenueBriefResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->tr('name'),
            'cover_url' => Thumb::url($this->picture()), // the business logo (the name is kept for the apps already installed)
            'address' => $this->localizedAddress(),
            'lat' => $this->lat,
            'lng' => $this->lng,
            'city' => $this->whenLoaded('city', fn () => $this->city ? ['id' => $this->city->id, 'name' => $this->city->tr('name')] : null),
        ];
    }
}
