<?php

namespace App\Filament\Provider\Resources\Venues\Tables;

use App\Enums\VenueStatus;
use App\Filament\Provider\Resources\Venues\Schemas\VenueHours;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Support\Fmt;
use App\Models\Venue;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The stores list of the provider panel. */
class VenuesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['city'])->withCount(['activities', 'resources']))
            ->defaultSort('created_at', 'desc')
            ->emptyStateIcon('heroicon-o-building-storefront')
            ->emptyStateHeading(__('provider.venues.empty'))
            ->emptyStateDescription(__('provider.venues.empty_hint'))
            ->emptyStateActions([CreateAction::make()->icon('heroicon-o-plus')])
            ->columns([
                ImageColumn::make('cover_image')->state(fn ($record) => $record->picture())->label('')->disk('public')->imageSize(40)->square(),
                TextColumn::make('name_ar')->formatStateUsing(Fmt::localized('name'))->label(__('provider.fields.name'))->searchable(['name_ar', 'name_en'])->weight('bold')->limit(40)
                    ->description(fn (Venue $r) => $r->name_en),
                TextColumn::make('city.'.Fmt::col('name'))->label(__('provider.fields.city'))->placeholder(fn () => __('provider.no_value'))->toggleable(),
                TextColumn::make('activities_count')->label(__('provider.fields.activities'))->numeric()->sortable(),
                TextColumn::make('resources_count')->label(__('provider.fields.resources'))->numeric()->sortable(),
                TextColumn::make('min_price')->label(__('provider.fields.min_price'))->formatStateUsing(fn ($state) => Fmt::sar($state))->sortable(),
                TextColumn::make('status')->label(__('provider.fields.status'))->badge()
                    ->description(fn (Venue $r) => $r->status === VenueStatus::Rejected ? str($r->rejection_reason)->limit(50) : null),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('provider.fields.status'))->options(VenueStatus::class)->multiple(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), VenueHours::action(), VenueResource::scheduleAction(), VenueResource::submitAction()]);
    }
}
