<?php

namespace App\Http\Resources;

use App\Models\City;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin City */
class CityResource extends JsonResource
{
    private const REGIONS_EN = [
        'الرياض' => 'Riyadh', 'مكة المكرمة' => 'Makkah', 'المدينة المنورة' => 'Madinah', 'الشرقية' => 'Eastern Province',
        'المنطقة الشرقية' => 'Eastern Province', 'القصيم' => 'Qassim', 'عسير' => 'Asir', 'تبوك' => 'Tabuk', 'حائل' => 'Hail',
        'الحدود الشمالية' => 'Northern Borders', 'جازان' => 'Jazan', 'نجران' => 'Najran', 'الباحة' => 'Al Bahah', 'الجوف' => 'Al Jawf',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->tr('name'),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            // Regions are stored in Arabic only: the thirteen regions are known, so English readers get their names.
            'region' => app()->getLocale() === 'en' ? (self::REGIONS_EN[trim((string) $this->region)] ?? $this->region) : $this->region,
            'lat' => $this->lat,
            'lng' => $this->lng,
        ];
    }
}
