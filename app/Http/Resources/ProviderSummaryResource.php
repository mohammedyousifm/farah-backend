<?php

namespace App\Http\Resources;

use App\Models\Provider;
use App\Support\Thumb;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public, minimal provider card.
 *
 * @mixin Provider
 */
class ProviderSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->displayName(),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug' => $this->slug,
            'type' => $this->type?->toArray(),
            // The logo; without one, the store's picture when the list loaded it (the home row), so no blank icon.
            'logo_url' => Thumb::url($this->logo ?: ($this->resource->getAttributes()['store_picture'] ?? null), Thumb::LOGO),
            'rating_avg' => $this->rating_avg,
            'rating_count' => $this->rating_count,
            'distance_km' => isset($this->distance_km) ? round((float) $this->distance_km, 1) : null,
        ];
    }
}
