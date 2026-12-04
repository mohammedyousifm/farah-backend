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
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

/** The store page of the provider panel. */
class VenueInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columnSpanFull()->columns(4)->schema([
                ImageEntry::make('cover_image')->label(__('provider.fields.cover'))->hiddenLabel()->disk('public')->imageHeight(90)->placeholder('-'),
                Grid::make(1)->columnSpan(2)->schema([
                    TextEntry::make('name_ar')->formatStateUsing(Fmt::localized('name'))->label(__('provider.fields.name'))->hiddenLabel()->weight('bold')->size('lg')->helperText(fn (Venue $r) => $r->name_en),
                    TextEntry::make('address')->label(__('provider.fields.address'))->hiddenLabel()->icon('heroicon-o-map-pin')->placeholder('-'),
                ]),
                TextEntry::make('status')->label(__('provider.fields.status'))->badge(),
                TextEntry::make('rejection_reason')->label(__('provider.fields.rejection_reason'))->color('danger')->columnSpanFull()
                    ->visible(fn (Venue $r) => filled($r->rejection_reason) && in_array($r->status, [VenueStatus::Rejected, VenueStatus::Suspended], true)),
            ]),
            Tabs::make()->columnSpanFull()->tabs([
                Tab::make(__('provider.tabs.details'))->icon('heroicon-o-information-circle')->columns(3)->schema([
                    TextEntry::make('city.'.Fmt::col('name'))->label(__('provider.fields.city'))->placeholder('-'),
                    TextEntry::make('phone')->label(__('store.venue.phone'))->formatStateUsing(fn ($state) => Fmt::phone($state))->placeholder('-'),
                    TextEntry::make('audience')->label(__('provider.fields.audience'))->formatStateUsing(fn ($state) => __("provider.venues.audiences.{$state}")),
                    TextEntry::make('min_age')->label(__('provider.fields.min_age'))->placeholder('-'),
                    TextEntry::make('advance_booking_days')->label(__('provider.fields.advance_booking_days')),
                    TextEntry::make('min_price')->label(__('provider.fields.min_price'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
                    TextEntry::make('views_count')->label(__('provider.fields.views'))->numeric(),
                    TextEntry::make('rating_avg')->label(__('provider.fields.rating'))
                        ->formatStateUsing(fn ($state, Venue $r) => number_format((float) $state, 1).' ★ ('.$r->rating_count.')'),
                    TextEntry::make('submitted_at')->label(__('provider.fields.submitted_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                    TextEntry::make('published_at')->label(__('provider.fields.published_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                    TextEntry::make('summary_ar')->label(__('provider.fields.summary_ar'))->placeholder('-')->columnSpanFull(),
                    // Shown as text with its line breaks, whether it was saved as HTML or as plain text (never as raw tags).
                    TextEntry::make('description_ar')->label(__('provider.fields.description_ar'))->placeholder('-')->columnSpanFull()
                        ->formatStateUsing(fn (?string $state) => nl2br(e(VenueResource::plainText($state))))->html(),
                ]),
                Tab::make(__('provider.tabs.hours'))->icon('heroicon-o-clock')->schema([
                    TextEntry::make('working_hours')->label(__('provider.tabs.hours'))->hiddenLabel()->listWithLineBreaks()
                        ->state(fn (Venue $r) => VenueHours::lines($r))
                        ->helperText(__('provider.venues.hours_timezone')),
                ]),
            ]),
        ]);
    }
}
