<?php

namespace App\Filament\Provider\Resources\Venues\Schemas;

use App\Filament\Provider\Resources\Venues\Pages\CreateVenue;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Filament\Support\SaudiInput;
use App\Filament\Support\Upload;
use App\Models\City;
use App\Models\Venue;
use App\Rules\ArabicText;
use App\Rules\GoogleMapsLink;
use App\Services\VenueService;
use App\Support\Geo;
use App\Support\MapsLink;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;

/** The store form of the provider panel: its sections (tabs when editing, wizard steps when creating). */
class VenueForm
{
    /** A Google Maps link was pasted: its point, address and city go into the form (or the owner is told to type them). */
    public static function fillFromMapsLink(?string $link, Set $set): void
    {
        if (blank($link)) {
            return;
        }

        $point = MapsLink::resolve($link);
        if (! $point) {
            Notification::make()->warning()->title(__('provider.venues.maps_link_unread'))->send();

            return;
        }

        $set('lat', $point['lat']);
        $set('lng', $point['lng']);
        if ($point['address']) {
            $set('address', $point['address']);
        }
        if ($city = Geo::nearestCity($point['lat'], $point['lng'])) {
            $set('city_id', $city->id);
        }
        Notification::make()->success()->title(__('provider.venues.maps_link_read'))->send();
    }

    /**
     * The venue form in clear sections. Edit shows them as tabs; create walks through
     * them as wizard steps (CreateVenue::getSteps()). Working hours are part of the
     * create wizard only; afterwards they are changed with hoursAction().
     *
     * @return array<string, array{label: string, description: string, icon: string, columns: int|null, schema: array}>
     */
    public static function sections(bool $withHours = true): array
    {
        $provider = ProviderAccess::provider();
        // A new store starts where the sign-up link points (read once per form, only when the form is filled).
        $point = null;
        $fromLink = function () use (&$point, $provider): array {
            return $point ??= MapsLink::resolve($provider?->maps_url) ?? [];
        };

        $sections = [
            'details' => [
                'label' => __('provider.tabs.details'),
                'description' => __('provider.venues.steps.details'),
                'icon' => 'heroicon-o-information-circle',
                'columns' => 2,
                'schema' => [
                    // Starts as the business name typed at sign-up (one store per business); it can be changed
                    // when the store trades under another name.
                    TextInput::make('name_ar')->label(__('provider.fields.store_name_ar'))->required()->maxLength(200)->rule(new ArabicText)
                        ->default($provider?->name_ar)->helperText(__('provider.venues.name_hint')),
                    TextInput::make('name_en')->label(__('provider.fields.store_name_en'))->maxLength(200)
                        ->default($provider?->name_en),
                    Textarea::make('summary_ar')->label(__('provider.fields.summary_ar'))->rows(2)->maxLength(500)->helperText(__('provider.venues.summary_hint')),
                    Textarea::make('summary_en')->label(__('provider.fields.summary_en'))->rows(2)->maxLength(500)->helperText(__('provider.venues.english_hint')),
                    // A description saved as HTML (admin editor, older data) opens here as plain text, not as tags.
                    Textarea::make('description_ar')->label(__('provider.fields.description_ar'))->rows(6)->maxLength(20000)
                        ->helperText(__('provider.venues.description_hint'))
                        ->formatStateUsing(fn (?string $state) => VenueResource::plainText($state)),
                    Textarea::make('description_en')->label(__('provider.fields.description_en'))->rows(6)->maxLength(20000)
                        ->formatStateUsing(fn (?string $state) => VenueResource::plainText($state)),
                    // Kept on the business record (one logo for the business), edited here because customers see it.
                    FileUpload::make('logo')->label(__('provider.fields.logo'))->acceptedFileTypes(Upload::IMAGES)->maxSize(4096)
                        ->disk('public')->directory(fn () => 'providers/'.$provider?->id)->helperText(__('provider.venues.logo_hint')),
                    FileUpload::make('cover_image')->label(__('provider.fields.cover'))->acceptedFileTypes(Upload::IMAGES)->maxSize(8192)
                        ->disk('public')->directory(fn () => 'venues/'.$provider?->id)->helperText(__('provider.venues.cover_hint')),
                ],
            ],
            'location' => [
                'label' => __('provider.tabs.location'),
                'description' => __('provider.venues.steps.location'),
                'icon' => 'heroicon-o-map-pin',
                'columns' => 2,
                'schema' => [
                    Select::make('city_id')->label(__('provider.fields.city'))->required()->searchable()
                        ->default(fn () => isset($fromLink()['lat'])
                            ? Geo::nearestCity($fromLink()['lat'], $fromLink()['lng'])?->id ?? $provider?->city_id
                            : $provider?->city_id)
                        ->options(fn () => City::where('is_active', true)->orderBy('sort_order')->pluck(Fmt::col('name'), 'id')),
                    // The number customers call: a mobile, a landline or a unified number (not only 05…).
                    SaudiInput::phone()->label(__('store.venue.phone'))
                        ->default(SaudiInput::localPhone($provider?->phone))
                        ->helperText(__('store.venue.phone_hint')),
                    // The Google Maps link from sign-up fills the point, the address and the city; pasting
                    // another link (the store moved) fills them again. The link itself is not stored on the store.
                    TextInput::make('maps_link')->label(__('provider.fields.maps_url'))->columnSpanFull()->dehydrated(false)
                        ->url()->rule('url:http,https')->rule(new GoogleMapsLink)->maxLength(500)
                        ->default($provider?->maps_url)->placeholder('https://maps.app.goo.gl/...')
                        ->helperText(__('provider.venues.maps_link_hint'))->extraInputAttributes(['dir' => 'ltr'])
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (?string $state, Set $set) => VenueForm::fillFromMapsLink($state, $set)),
                    TextInput::make('address')->label(__('provider.fields.address'))->maxLength(255)->columnSpanFull()
                        ->default(fn () => $fromLink()['address'] ?? null),
                    // Shown to customers who use the app in English; without it they see the Arabic address.
                    TextInput::make('address_en')->label(__('provider.fields.address_en'))->maxLength(255)->columnSpanFull()
                        ->extraInputAttributes(['dir' => 'ltr'])->helperText(__('provider.venues.english_hint')),
                    // The point can also be chosen on a map: a press or a drag of the pin fills the two fields below.
                    View::make('filament.provider.map-picker')->columnSpanFull(),
                    // Needed before the store can be sent for review (VenueService::submit): said under the field,
                    // not only in a toast that disappears.
                    TextInput::make('lat')->label(__('provider.fields.lat'))->numeric()->minValue(-90)->maxValue(90)
                        ->default(fn () => $fromLink()['lat'] ?? null)
                        ->helperText(__('store.venue.point_hint')),
                    TextInput::make('lng')->label(__('provider.fields.lng'))->numeric()->minValue(-180)->maxValue(180)
                        ->default(fn () => $fromLink()['lng'] ?? null),
                ],
            ],
            'hours' => [
                'label' => __('provider.tabs.hours'),
                'description' => __('provider.venues.steps.hours'),
                'icon' => 'heroicon-o-clock',
                'columns' => null,
                'schema' => VenueHours::components(),
            ],
            'booking_rules' => [
                'label' => __('provider.tabs.booking_rules'),
                'description' => __('provider.venues.steps.booking_rules'),
                'icon' => 'heroicon-o-adjustments-horizontal',
                'columns' => 2,
                'schema' => [
                    Select::make('audience')->label(__('provider.fields.audience'))->options(VenueResource::options('audiences', VenueResource::AUDIENCES))
                        ->default('all')->required(),
                    SaudiInput::number(TextInput::make('min_age'))->label(__('provider.fields.min_age'))->minValue(0)->maxValue(99),
                    SaudiInput::number(TextInput::make('advance_booking_days'))->label(__('provider.fields.advance_booking_days'))->minValue(1)->maxValue(365)
                        ->default(14)->required()->helperText(__('provider.venues.advance_hint')),
                ],
            ],
        ];

        if (! $withHours) {
            unset($sections['hours']);
        }

        return $sections;
    }

    /** Takes the logo out of the store's form data and keeps it on the business, removing the file it replaces. */
    public static function saveLogo(array &$data): void
    {
        if (! array_key_exists('logo', $data)) {
            return;
        }
        $logo = $data['logo'];
        unset($data['logo']);

        $provider = ProviderAccess::provider();
        if (! $provider || $provider->logo === $logo) {
            return;
        }
        $old = $provider->logo;
        $provider->update(['logo' => $logo]);
        if ($old && ! str_starts_with($old, 'demo/')) {
            Storage::disk('public')->delete($old);
        }
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make()->columnSpanFull()->persistTabInQueryString()->tabs(
                collect(VenueForm::sections(withHours: false))->map(fn (array $section) => Tab::make($section['label'])
                    ->icon($section['icon'])
                    ->columns($section['columns'])
                    ->schema($section['schema']))->values()->all()
            ),
        ]);
    }
}
