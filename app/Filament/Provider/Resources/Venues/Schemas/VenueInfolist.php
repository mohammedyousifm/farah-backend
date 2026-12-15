<?php

namespace App\Filament\Provider\Resources\Venues\Schemas;

use App\Enums\VenueStatus;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Support\Fmt;
use App\Models\Venue;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** The store page of the provider panel. */
class VenueInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpanFull()->columns(4)->schema([
                ImageEntry::make('cover_image')->state(fn ($record) => $record->picture())->label(__('provider.fields.cover'))->hiddenLabel()->disk('public')->imageHeight(90)->placeholder(fn () => __('provider.no_value')),
                Grid::make(1)->columnSpan(2)->schema([
                    TextEntry::make('name_ar')->formatStateUsing(Fmt::localized('name'))->label(__('provider.fields.name'))->hiddenLabel()->weight('bold')->size('lg')->helperText(fn (Venue $r) => $r->name_en),
                    TextEntry::make('address')->label(__('provider.fields.address'))->hiddenLabel()->icon('heroicon-o-map-pin')->placeholder(fn () => __('provider.no_value')),
                ]),
                TextEntry::make('status')->label(__('provider.fields.status'))->badge(),
                TextEntry::make('rejection_reason')->label(__('provider.fields.rejection_reason'))->color('danger')->columnSpanFull()
                    ->visible(fn (Venue $r) => filled($r->rejection_reason) && in_array($r->status, [VenueStatus::Rejected, VenueStatus::Suspended], true)),
            ]),
            // Three cards instead of loose lines: what customers read, the booking rules, the working hours.
            Section::make(__('provider.venues.cards.about'))->icon('heroicon-o-information-circle')->compact()->columnSpan(2)->columns(2)->schema([
                TextEntry::make('city.'.Fmt::col('name'))->label(__('provider.fields.city'))->placeholder(fn () => __('provider.no_value'))->weight('medium'),
                TextEntry::make('phone')->label(__('store.venue.phone'))->formatStateUsing(fn ($state) => Fmt::phone($state))->placeholder(fn () => __('provider.no_value'))->weight('medium'),
                TextEntry::make('summary_ar')->label(__('provider.fields.summary_ar'))->placeholder(fn () => __('provider.no_value'))->columnSpanFull(),
                // Shown as text with its line breaks, whether it was saved as HTML or as plain text (never as raw tags).
                TextEntry::make('description_ar')->label(__('provider.fields.description_ar'))->placeholder(fn () => __('provider.no_value'))->columnSpanFull()
                    ->formatStateUsing(fn (?string $state) => nl2br(e(VenueResource::plainText($state))))->html(),
            ]),
            Section::make(__('provider.tabs.hours'))->icon('heroicon-o-clock')->compact()->columnSpan(1)->schema([
                TextEntry::make('working_hours')->label(__('provider.tabs.hours'))->hiddenLabel()->listWithLineBreaks()
                    ->state(fn (Venue $r) => VenueHours::lines($r))
                    ->helperText(__('provider.venues.hours_timezone')),
            ]),
            Section::make(__('provider.venues.cards.booking'))->icon('heroicon-o-adjustments-horizontal')->compact()->columnSpanFull()->columns(4)->schema([
                TextEntry::make('audience')->label(__('provider.fields.audience'))->formatStateUsing(fn ($state) => __("provider.venues.audiences.{$state}"))->badge()->color('gray'),
                TextEntry::make('min_age')->label(__('provider.fields.min_age'))->placeholder(fn () => __('provider.no_value'))->weight('medium'),
                TextEntry::make('advance_booking_days')->label(__('provider.fields.advance_booking_days'))->weight('medium'),
                TextEntry::make('min_price')->label(__('provider.fields.min_price'))->formatStateUsing(fn ($state) => Fmt::sar($state))->weight('medium'),
                TextEntry::make('views_count')->label(__('provider.fields.views'))->numeric()->weight('medium'),
                TextEntry::make('rating_avg')->label(__('provider.fields.rating'))->weight('medium')
                    ->formatStateUsing(fn ($state, Venue $r) => number_format((float) $state, 1).' ★ ('.$r->rating_count.')'),
                TextEntry::make('submitted_at')->label(__('provider.fields.submitted_at'))->dateTime('Y-m-d H:i')->placeholder(fn () => __('provider.no_value')),
                TextEntry::make('published_at')->label(__('provider.fields.published_at'))->dateTime('Y-m-d H:i')->placeholder(fn () => __('provider.no_value')),
            ]),
        ]);
    }
}
