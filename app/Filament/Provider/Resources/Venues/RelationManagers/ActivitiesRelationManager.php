<?php

namespace App\Filament\Provider\Resources\Venues\RelationManagers;

use App\Enums\BookingStatus;
use App\Enums\VenueStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Concerns\ProviderRelationManager;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Filament\Support\SaudiInput;
use App\Filament\Support\Upload;
use App\Models\Activity;
use App\Models\Category;
use App\Models\Sector;
use App\Rules\ArabicText;
use App\Services\VenueService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What can be played in the venue (billiards, bowling, ...): hourly price and slot rules.
 * The activity type is a sector the provider is approved for (VenueService::assertSectorAllowed).
 */
class ActivitiesRelationManager extends RelationManager
{
    use ProviderRelationManager;

    protected static string $relationship = 'activities';

    protected static string $area = 'venues';

    protected static ?string $managePermission = 'venues.manage';

    /** Booking lengths a provider can pick for a game: shorter than an hour, an hour, or longer. */
    public const SLOT_MINUTES = [15, 20, 30, 45, 60, 90, 120, 180, 240];

    public static function lengthLabel(int|string|null $minutes): string
    {
        $key = 'provider.venues.lengths.'.(int) $minutes;

        return __($key) === $key ? __('provider.venues.minutes', ['count' => (int) $minutes]) : __($key);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('provider.fields.activities');
    }

    protected function canModifyOwner(): bool
    {
        return ! in_array($this->getOwnerRecord()->status, VenueResource::LOCKED, true);
    }

    protected static function getModelLabel(): ?string
    {
        return __('store.labels.activity');
    }

    protected static function getPluralModelLabel(): ?string
    {
        return __('store.labels.activities');
    }

    /** Paid or held bookings of the activity that have not ended yet. */
    private static function upcomingBookings(?Activity $activity): int
    {
        return $activity ? $activity->bookings()->whereIn('status', [BookingStatus::Pending, BookingStatus::Confirmed])
            ->where('ends_at', '>', now())->count() : 0;
    }

    /**
     * The type's categories. One the admin has switched off since stays listed for the activity that already has
     * it, otherwise that activity could not be saved any more.
     *
     * @return array<int, string>
     */
    private static function categoryOptions(int|string|null $sectorId, ?Activity $record): array
    {
        return Category::where('sector_id', $sectorId)
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $record?->category_id))
            ->orderBy('sort_order')->pluck(Fmt::col('name'), 'id')->all();
    }

    private static function hasNoCategory(int|string|null $sectorId, ?Activity $record): bool
    {
        return filled($sectorId) && self::categoryOptions($sectorId, $record) === [];
    }

    public function form(Schema $schema): Schema
    {
        $provider = ProviderAccess::provider();

        return $schema->columns(2)->components([
            // Every activity type, the store's own first ("approved"), then the others ("needs the platform's
            // approval": picking one sends the activity for review, see VenueService::prepareSector).
            Select::make('sector_id')->label(__('provider.fields.activity_type'))->required()->live()->searchable()
                ->options(function (?Activity $record) use ($provider) {
                    $ready = $provider ? app(VenueService::class)->readySectorIds($provider) : [];

                    return Sector::where(fn ($q) => $q->where('is_active', true)->orWhere('id', $record?->sector_id))->orderBy('sort_order')->get()
                        ->sortBy(fn (Sector $s) => in_array($s->id, $ready, true) ? 0 : 1, SORT_REGULAR, false)
                        // Only the name, so a type is not mistaken for an activity already added. A live store is
                        // told which types still need the team's approval; a store being set up has no such split.
                        ->mapWithKeys(fn (Sector $s) => [$s->id => $s->tr('name').($provider?->isApproved() && ! in_array($s->id, $ready, true)
                            ? ' · '.__('provider.venues.sector_needs_approval') : '')]);
                })
                ->afterStateUpdated(fn (Set $set) => $set('category_id', null))
                ->placeholder(__('provider.venues.sector_placeholder'))
                ->helperText(fn () => $provider?->isApproved() ? __('provider.venues.sector_hint') : null),
            Select::make('category_id')->label(__('provider.fields.category'))->searchable()
                ->options(fn (Get $get, ?Activity $record) => self::categoryOptions($get('sector_id'), $record))
                // A type without categories says so and cannot be saved: the admin adds its categories first.
                ->placeholder(fn (Get $get, ?Activity $record) => self::hasNoCategory($get('sector_id'), $record) ? __('provider.venues.no_category') : null)
                ->required(fn (Get $get, ?Activity $record) => self::hasNoCategory($get('sector_id'), $record))
                ->validationMessages(['required' => __('provider.venues.no_category')]),
            TextInput::make('name_ar')->label(__('provider.fields.name_ar'))->required()->maxLength(120)
                // Like the store name: an Arabic name holds Arabic letters (a name saved earlier is left alone).
                ->rule(fn (?Activity $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                    if (! $record || $value !== $record->name_ar) {
                        (new ArabicText)->validate($attribute, $value, $fail);
                    }
                }),
            TextInput::make('name_en')->label(__('provider.fields.name_en'))->maxLength(120),
            TextInput::make('description_ar')->label(__('provider.fields.description_ar'))->maxLength(1000),
            TextInput::make('description_en')->label(__('provider.fields.description_en'))->maxLength(1000),
            // The activity's own picture: what customers see on its card. Asked for with the activity, so the
            // store goes to review complete (one review for the account, the store and its activities).
            // An approved activity from before pictures were asked for can still change its price without one.
            FileUpload::make('image')->label(__('provider.fields.activity_image'))->columnSpanFull()
                ->required(fn (?Activity $record) => ! ($record?->isApproved() && blank($record->image)))
                ->acceptedFileTypes(Upload::IMAGES)->maxSize(4096)->disk('public')
                ->directory(fn () => 'venues/'.$this->getOwnerRecord()->provider_id.'/'.$this->getOwnerRecord()->id.'/activities')
                ->helperText(__('provider.venues.activity_image_hint')),
            // Never free: a typo of 0 would let customers book the table for nothing (the API has the same floor).
            SaudiInput::number(TextInput::make('price_per_hour'), decimal: true)->label(__('provider.fields.price_per_hour'))
                ->minValue(1)->maxValue(100000)->required()->live(onBlur: true)
                ->validationMessages(['min' => __('store.validation.price_min')])
                ->suffix(__('provider.currency'))->helperText(__('provider.venues.price_hint')),
            // Shown as soon as another length is picked while customers already hold bookings on the old grid.
            Text::make(fn (?Activity $record) => __('store.activity.slot_change_warning', ['count' => self::upcomingBookings($record)]))
                ->columnSpanFull()->color('warning')
                ->visible(fn (?Activity $record, Get $get) => $record && (int) $get('slot_minutes') !== $record->slot_minutes
                    && self::upcomingBookings($record) > 0),
            Select::make('slot_minutes')->label(__('provider.fields.slot_minutes'))->required()->default(60)->live()
                // A length saved through the API that is not in the list stays selectable.
                ->options(fn (?Activity $record) => collect(self::SLOT_MINUTES)->push($record?->slot_minutes)->filter()->unique()->sort()
                    ->mapWithKeys(fn ($m) => [$m => self::lengthLabel($m)]))
                ->helperText(fn (Get $get) => is_numeric($get('price_per_hour')) && $get('slot_minutes')
                    ? __('provider.venues.slot_price_hint', ['price' => Fmt::sar(round((float) $get('price_per_hour') * (int) $get('slot_minutes') / 60, 2))])
                    : __('provider.venues.slot_hint')),
            SaudiInput::number(TextInput::make('min_slots'))->label(__('provider.fields.min_slots'))->minValue(1)->maxValue(48)->default(1)->required(),
            SaudiInput::number(TextInput::make('max_slots'))->label(__('provider.fields.max_slots'))->minValue(1)->maxValue(48)->default(4)->required()
                ->gte('min_slots')->helperText(__('provider.venues.slots_hint')),
            SaudiInput::number(TextInput::make('capacity'))->label(__('provider.fields.capacity'))->minValue(1)->maxValue(1000)
                ->helperText(__('provider.venues.capacity_hint')),
            // Only an approved activity can be switched on; a new one in a live store waits for review first.
            Toggle::make('is_active')->label(__('provider.fields.is_active'))->default(true)->inline(false)
                ->visible(fn (?Activity $record) => $record ? $record->isApproved() : $this->getOwnerRecord()->status !== VenueStatus::Published),
            Text::make(__('provider.venues.activity_review_hint'))->columnSpanFull()->color('warning')
                ->visible(fn (?Activity $record) => $record ? ! $record->isApproved() : $this->getOwnerRecord()->status === VenueStatus::Published),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('sector')->withCount('resources'))
            ->reorderable('sort_order', fn () => $this->canWrite())
            ->defaultSort('sort_order')
            ->emptyStateHeading(__('provider.venues.no_activities'))
            ->emptyStateDescription(__('provider.venues.no_activities_hint'))
            ->columns([
                ImageColumn::make('image')->label('')->disk('public')->square()->imageSize(40),
                TextColumn::make('name_ar')->label(__('provider.fields.name'))->weight('bold')
                    ->state(fn (Activity $r) => Fmt::tr($r, 'name')),
                // On a phone only the name, the price, the state and the actions menu stay; the rest shows from "md" up.
                TextColumn::make('sector.'.Fmt::col('name'))->label(__('provider.fields.activity_type'))->badge()->color('gray')->visibleFrom('md'),
                TextColumn::make('price_per_hour')->label(__('provider.fields.price_per_hour'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
                TextColumn::make('slot_minutes')->label(__('provider.fields.slot_minutes'))->visibleFrom('md')
                    ->formatStateUsing(fn ($state) => self::lengthLabel($state))
                    ->description(fn (Activity $r) => Fmt::sar($r->slotPrice())),
                TextColumn::make('slots_range')->label(__('provider.fields.slots_range'))->visibleFrom('2xl')
                    ->state(fn (Activity $r) => $r->min_slots.' - '.$r->max_slots),
                TextColumn::make('resources_count')->label(__('provider.fields.resources'))->numeric()->visibleFrom('md')
                    ->color(fn ($state) => $state ? null : 'danger'),
                // A long refusal note wraps: on one line it pushed the row's menu off the screen.
                TextColumn::make('review_status')->label(__('provider.fields.review_status'))->badge()->wrap()
                    ->formatStateUsing(fn ($state) => __('provider.venues.review.'.($state ?: Activity::APPROVED)))
                    ->color(fn ($state) => match ($state) {
                        Activity::PENDING => 'warning', Activity::REJECTED => 'danger', default => 'success'
                    })
                    ->description(fn (Activity $r) => $r->review_status === Activity::REJECTED ? $r->review_note : null),
                IconColumn::make('is_active')->label(__('provider.fields.is_active'))->boolean(),
            ])
            ->headerActions([
                CreateAction::make()->label(__('provider.venues.add_activity'))
                    ->using(function (array $data) {
                        $venue = $this->getOwnerRecord();
                        $state = $this->prepareSector((int) $data['sector_id']) + app(VenueService::class)->newActivityState($venue);

                        $activity = $venue->activities()->create($state + $data + [
                            'sort_order' => (int) $venue->activities()->max('sort_order') + 1,
                        ]);
                        if ($activity->review_status === Activity::PENDING) {
                            Notification::make()->warning()->title(__('provider.venues.activity_sent_for_review'))->send();
                        }

                        return $activity;
                    })
                    // The first activity has no tables yet: go straight to where they are added.
                    ->after(function () {
                        $venue = $this->getOwnerRecord();
                        if (! $venue->resources()->exists()) {
                            Notification::make()->info()->title(__('provider.venues.now_add_resources'))->send();
                            $this->redirect(VenueResource::getUrl('view', ['record' => $venue, 'relation' => '1']));
                        }
                    }),
            ])
            // One menu button per row: on a phone the three buttons used to sit off-screen with nothing hinting at them.
            ->recordActions([ActionGroup::make([
                Action::make('add_resources')->label(__('provider.venues.add_resources'))->icon('heroicon-o-squares-plus')
                    ->visible(fn () => $this->canWrite())
                    ->modalDescription(__('provider.venues.add_resources_hint'))
                    ->schema(ResourcesRelationManager::bulkSchema())
                    ->action(function (Activity $record, array $data) {
                        $count = ResourcesRelationManager::bulkCreate($record, $data);
                        Notification::make()->success()->title(__('provider.venues.resources_added', ['count' => $count]))->send();
                    }),
                EditAction::make()->using(function (Activity $record, array $data) {
                    $oldLength = $record->slot_minutes;
                    $sectorState = $record->sector_id === (int) $data['sector_id'] ? [] : $this->prepareSector((int) $data['sector_id']);
                    $record->update($sectorState + app(VenueService::class)->activityUpdateState($record, $data));

                    // Bookings made on the old grid keep their time and stay protected (AvailabilityService
                    // compares real time ranges); the owner is told how many there are.
                    if ($record->slot_minutes !== $oldLength && ($count = self::upcomingBookings($record)) > 0) {
                        Notification::make()->warning()->persistent()
                            ->title(__('store.activity.slot_changed_title'))
                            ->body(__('store.activity.slot_changed_body', ['count' => $count]))->send();
                    }

                    return $record;
                }),
                DeleteAction::make()->using(function (Activity $record) {
                    if ($record->bookings()->exists()) {
                        $this->fail(__('provider.venues.activity_has_bookings'));
                    }

                    return $record->delete();
                }),
            ])->tooltip(__('store.labels.actions'))->icon('heroicon-m-ellipsis-vertical')->color('gray')]);
    }

    /** @return array<string, mixed> the review state a type the store is not approved for puts the activity in */
    private function prepareSector(int $sectorId): array
    {
        try {
            return app(VenueService::class)->prepareSector(ProviderAccess::provider(), $sectorId);
        } catch (BusinessException $e) {
            $this->fail($e->getMessage());
        }
    }

    private function fail(string $message): never
    {
        Notification::make()->danger()->title($message)->send();

        throw new Halt;
    }
}
