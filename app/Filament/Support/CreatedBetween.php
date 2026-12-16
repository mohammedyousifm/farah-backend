<?php

namespace App\Filament\Support;

use App\Support\LocalTime;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

/** The "created from / to" table filter: whole days in the platform's timezone. */
class CreatedBetween
{
    public static function make(string $fromLabel = 'admin.fields.from', string $toLabel = 'admin.fields.to'): Filter
    {
        return Filter::make('created_at')
            ->schema([
                DatePicker::make('from')->label(__($fromLabel)),
                DatePicker::make('to')->label(__($toLabel)),
            ])
            ->query(fn (Builder $query, array $data) => $query
                ->when($data['from'] ?? null, fn ($q, $day) => $q->where('created_at', '>=', LocalTime::startOfDay($day)))
                ->when($data['to'] ?? null, fn ($q, $day) => $q->where('created_at', '<=', LocalTime::endOfDay($day))));
    }
}
