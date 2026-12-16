<?php

namespace App\Filament\Provider\Resources\Venues;

use App\Enums\VenueStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Concerns\ProviderResource;
use App\Filament\Provider\Pages\Schedule;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Resources\Venues\Pages\CreateVenue;
use App\Filament\Provider\Resources\Venues\Pages\EditVenue;
use App\Filament\Provider\Resources\Venues\Pages\ListVenues;
use App\Filament\Provider\Resources\Venues\Pages\ViewVenue;
use App\Filament\Provider\Resources\Venues\RelationManagers\ActivitiesRelationManager;
use App\Filament\Provider\Resources\Venues\RelationManagers\MediaRelationManager;
use App\Filament\Provider\Resources\Venues\RelationManagers\ResourcesRelationManager;
use App\Filament\Provider\Resources\Venues\Schemas\VenueForm;
use App\Filament\Provider\Resources\Venues\Schemas\VenueHours;
use App\Filament\Provider\Resources\Venues\Schemas\VenueInfolist;
use App\Filament\Provider\Resources\Venues\Tables\VenuesTable;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Act;
use App\Models\Venue;
use App\Services\VenueService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/** The provider's own venues. Every state change goes through VenueService. */
class VenueResource extends Resource
{
    use ProviderResource {
        getAuthorizationResponse as protected providerAuthorizationResponse;
    }

    protected static ?string $model = Venue::class;

    protected static string $area = 'venues';

    protected static ?string $viewPermission = 'venues.manage'; // a member without it does not see this area at all

    protected static ?string $managePermission = 'venues.manage';

    protected static string $langKey = 'venues';

    protected static ?string $slug = 'venues';

    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Venues;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name_ar';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name_ar', 'name_en'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var Venue $record */
        return static::title($record);
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Venue $record */
        return array_filter([
            __('provider.fields.address') => $record->address,
            __('provider.fields.status') => $record->status?->getLabel(),
        ]);
    }

    public const AUDIENCES = ['all', 'families', 'men', 'women', 'kids'];

    public const LOCKED = [VenueStatus::Suspended];

    /** One venue per provider (VenueService::create enforces it too): no "add" once it exists. */
    public static function getAuthorizationResponse(string|\UnitEnum $action, ?Model $record = null): Response
    {
        $name = $action instanceof \UnitEnum ? $action->name : $action;

        if ($name === 'create' && ProviderAccess::provider()?->venues()->exists()) {
            return Response::deny();
        }

        return static::providerAuthorizationResponse($action, $record);
    }

    /** "My venue" opens the provider's venue directly; the list is for a provider with none yet (or, on older accounts, several). */
    /** "Activities and games" is a tab of the store page with its own menu item: only one of the two is lit. */
    public static function getNavigationItems(): array
    {
        return array_map(fn ($item) => $item->isActiveWhen(fn () => request()->routeIs(static::getRouteBaseName().'.*')
            && ! (request()->routeIs(static::getRouteBaseName().'.view') && request()->query('relation') === '0')), parent::getNavigationItems());
    }

    public static function getNavigationUrl(): string
    {
        $ids = ProviderAccess::provider()?->venues()->limit(2)->pluck('id') ?? collect();

        return $ids->count() === 1 ? static::getUrl('view', ['record' => $ids->first()]) : static::getUrl();
    }

    /** The activities tab of the provider's store, or null when there is no single store to point at. */
    public static function activitiesUrl(): ?string
    {
        $ids = ProviderAccess::provider()?->venues()->limit(2)->pluck('id') ?? collect();

        return $ids->count() === 1 ? static::getUrl('view', ['record' => $ids->first(), 'relation' => '0']) : null;
    }

    public static function canEdit(Model $record): bool
    {
        return static::canManage() && ! in_array($record->status, self::LOCKED, true);
    }

    public static function canDelete(Model $record): bool
    {
        return static::canManage() && ! $record->orders()->exists();
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function title(Venue $venue): string
    {
        return app()->getLocale() === 'en' && $venue->name_en ? $venue->name_en : $venue->name_ar;
    }

    /** @return array<string, string> */
    public static function options(string $group, array $values): array
    {
        return collect($values)->mapWithKeys(fn ($v) => [$v => __("provider.venues.{$group}.{$v}")])->all();
    }

    /** Run a VenueService call from a form: business errors become a danger toast and stop the save. */
    public static function runService(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (BusinessException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }

        throw (new Halt)->rollBackDatabaseTransaction();
    }

    /**
     * The store form in sections: see VenueForm::sections().
     *
     * @return array<string, array{label: string, description: string, icon: string, columns: int|null, schema: array}>
     */
    public static function formSections(bool $withHours = true): array
    {
        return VenueForm::sections($withHours);
    }

    public static function form(Schema $schema): Schema
    {
        return VenueForm::configure($schema);
    }

    /** Rows for VenueService::syncHours from the form state. */
    public static function hoursRows(array $state): array
    {
        return VenueHours::rows($state);
    }

    /** Working hours are saved on their own (VenueService::syncHours): no review needed, bookings are untouched. */
    public static function hoursAction(): Action
    {
        return VenueHours::action();
    }

    /** A description stored as HTML, as plain text with line breaks (for a textarea). */
    public static function plainText(?string $html): ?string
    {
        if ($html === null || ! str_contains($html, '<')) {
            return $html;
        }

        $text = preg_replace('/<\s*(br\s*\/?|\/p|\/div|\/li|\/h[1-6])\s*>/i', "\n", $html) ?? $html;

        return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    public static function submitAction(): Action
    {
        return Action::make('submit')->label(__('provider.venues.submit'))->icon('heroicon-o-paper-airplane')->color('success')
            // Before the account is approved the store goes with the one request sent from the home page.
            ->visible(fn (Venue $record) => static::canManage() && ProviderAccess::provider()?->isApproved() && in_array($record->status, [VenueStatus::Draft, VenueStatus::Rejected], true))
            ->requiresConfirmation()
            ->modalDescription(__('provider.venues.submit_hint'))
            ->action(fn (Venue $record) => Act::run(fn () => app(VenueService::class)->submit($record), __('provider.venues.submitted')));
    }

    public static function scheduleAction(): Action
    {
        return Action::make('schedule')->label(__('provider.schedule.title'))->icon('heroicon-o-calendar-days')->color('gray')
            ->visible(fn () => Schedule::canAccess())
            ->url(fn (Venue $record) => Schedule::getUrl(['venueId' => $record->id]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return VenueInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return VenuesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [ActivitiesRelationManager::class, ResourcesRelationManager::class, MediaRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVenues::route('/'),
            'create' => CreateVenue::route('/create'),
            'view' => ViewVenue::route('/{record}'),
            'edit' => EditVenue::route('/{record}/edit'),
        ];
    }
}
