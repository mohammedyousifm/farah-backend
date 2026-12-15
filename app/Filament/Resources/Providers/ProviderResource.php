<?php

namespace App\Filament\Resources\Providers;

use App\Enums\InternalRating;
use App\Enums\ProviderStatus;
use App\Enums\ProviderType;
use App\Enums\UserType;
use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\Providers\Pages\CreateProvider;
use App\Filament\Resources\Providers\Pages\EditProvider;
use App\Filament\Resources\Providers\Pages\ListProviders;
use App\Filament\Resources\Providers\Pages\ViewProvider;
use App\Filament\Resources\Providers\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Providers\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Providers\RelationManagers\OrdersRelationManager;
use App\Filament\Resources\Providers\RelationManagers\SectorsRelationManager;
use App\Filament\Resources\Providers\RelationManagers\SettlementsRelationManager;
use App\Filament\Resources\Providers\RelationManagers\VenuesRelationManager;
use App\Filament\Resources\Venues\VenueResource;
use App\Filament\Support\Fmt;
use App\Filament\Support\SaudiInput;
use App\Filament\Support\Upload;
use App\Models\Bank;
use App\Models\City;
use App\Models\Provider;
use App\Models\User;
use App\Services\OtpService;
use App\Rules\CommercialRegister;
use App\Rules\GoogleMapsLink;
use App\Rules\VatNumber;
use App\Services\KpiService;
use App\Services\LedgerService;
use App\Support\Like;
use App\Support\PhoneSearch;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ProviderResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = Provider::class;

    protected static string $permissionModule = 'providers';

    protected static string $langKey = 'providers';

    protected static string|\UnitEnum|null $navigationGroup = null;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name_ar';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name_ar', 'name_en', 'cr_number', 'phone', 'email'];
    }

    /** Bank details decide where payouts go: changing them takes the right to manage settlements. */
    public static function canEditBank(): bool
    {
        return (bool) auth()->user()?->can('settlements.manage');
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var Provider $record */
        return $record->displayName();
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Provider $record */
        return array_filter([
            __('admin.fields.status') => $record->status?->getLabel(),
            __('admin.fields.cr_number') => $record->cr_number,
            __('admin.fields.phone') => $record->phone,
        ]);
    }

    public static function getNavigationBadge(): ?string
    {
        // Companies waiting for approval plus stores waiting for review: both are handled from this one page.
        $queue = app(KpiService::class)->queue();
        $count = $queue['providers'] + $queue['venues'];

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function form(Schema $schema): Schema
    {
        // Adding a provider is only the first step, as on the sign-up page: the owner's account and the name of the
        // business. Everything else (store, logo, hours, activities, documents, bank) is filled afterwards, by the
        // owner or by the admin from inside the provider's dashboard ("enter the dashboard" on the provider page).
        if ($schema->getOperation() === 'create') {
            return $schema->components([
                Section::make(__('admin.providers.owner_account'))->icon('heroicon-o-user')->columns(2)->columnSpanFull()->schema([
                    TextInput::make('owner_name')->label(__('admin.providers.owner_name'))->required()->minLength(3)->maxLength(150)
                        ->rule('regex:/\p{L}{2,}/u'),
                    TextInput::make('owner_email')->label(__('admin.providers.owner_email'))->email()->required()->maxLength(190)
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail): void {
                            if ($value && User::withTrashed()->where('email', strtolower(trim((string) $value)))->exists()) {
                                $fail(__('admin.providers.owner_email_taken'));
                            }
                        }),
                    SaudiInput::mobile('owner_phone')->label(__('admin.providers.owner_phone'))->required()
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail): void {
                            if ($value && User::withTrashed()->where('phone', OtpService::normalize((string) $value))->exists()) {
                                $fail(__('admin.providers.owner_phone_taken'));
                            }
                        }),
                    TextInput::make('owner_password')->label(__('admin.providers.owner_password'))->password()->revealable()->required()
                        ->rule(\Illuminate\Validation\Rules\Password::default())->autocomplete('new-password')
                        ->helperText(__('admin.providers.owner_password_hint')),
                ]),
                Section::make(__('admin.providers.business'))->icon('heroicon-o-building-storefront')->columns(2)->columnSpanFull()->schema([
                    Hidden::make('type')->default(ProviderType::Establishment->value),
                    TextInput::make('name_ar')->label(__('admin.fields.name_ar'))->required()->maxLength(255),
                    TextInput::make('name_en')->label(__('admin.fields.name_en'))->maxLength(255),
                    SaudiInput::digits('cr_number', 10)->label(__('admin.fields.cr_number'))->rule(new CommercialRegister),
                    Select::make('city_id')->label(__('admin.fields.city'))->options(fn () => City::orderBy('sort_order')->pluck('name_ar', 'id'))->searchable(),
                ]),
            ]);
        }

        return $schema->components([
            Tabs::make()->columnSpanFull()->tabs([
                Tab::make(__('admin.tabs.profile'))->icon('heroicon-o-identification')->columns(2)->schema([
                    Hidden::make('type')->default(ProviderType::Establishment->value),
                    TextInput::make('name_ar')->label(__('admin.fields.name_ar'))->required()->maxLength(255),
                    TextInput::make('name_en')->label(__('admin.fields.name_en'))->maxLength(255),
                    Textarea::make('bio_ar')->label(__('admin.fields.bio_ar'))->rows(3),
                    Textarea::make('bio_en')->label(__('admin.fields.bio_en'))->rows(3),
                    FileUpload::make('logo')->label(__('admin.fields.logo'))->acceptedFileTypes(Upload::IMAGES)->maxSize(4096)->disk('public')->directory('providers'),
                ]),
                Tab::make(__('admin.tabs.contact'))->icon('heroicon-o-phone')->columns(2)->schema([
                    SaudiInput::mobile()->label(__('admin.fields.phone')),
                    TextInput::make('email')->label(__('admin.fields.email'))->email(),
                    TextInput::make('website')->label(__('admin.fields.website'))->url()->rule('url:http,https')->maxLength(200),
                    TextInput::make('maps_url')->label(__('admin.fields.maps_url'))->url()->rule('url:http,https')->maxLength(500)->rule(new GoogleMapsLink),
                    Select::make('city_id')->label(__('admin.fields.city'))->options(fn () => City::orderBy('sort_order')->pluck('name_ar', 'id'))->searchable(),
                    TextInput::make('address')->label(__('admin.fields.address'))->columnSpanFull(),
                    TextInput::make('lat')->label(__('admin.fields.lat'))->numeric()->minValue(-90)->maxValue(90),
                    TextInput::make('lng')->label(__('admin.fields.lng'))->numeric()->minValue(-180)->maxValue(180),
                ]),
                Tab::make(__('admin.tabs.legal'))->icon('heroicon-o-scale')->columns(2)->schema([
                    // 10 digits (Arabic digits become 0-9), not a filler, not another live business's number.
                    // A value that was already stored is not re-checked, so an old record can still be edited.
                    SaudiInput::digits('cr_number', 10)->label(__('admin.fields.cr_number'))
                        ->rule(fn (?Provider $record) => new CommercialRegister($record?->id), fn (?Provider $record, $state) => CommercialRegister::clean((string) $state) !== (string) $record?->cr_number),
                    TextInput::make('legal_name')->label(__('admin.fields.legal_name')),
                    SaudiInput::digits('vat_number', 15)->label(__('admin.fields.vat_number'))
                        ->rule(new VatNumber, fn (?Provider $record, $state) => CommercialRegister::clean((string) $state) !== (string) $record?->vat_number),
                ]),
                // Where payouts go: only someone who may manage settlements (finance, super admin) changes it.
                // A disabled field is never saved, so this holds on the server too.
                Tab::make(__('admin.tabs.bank'))->icon('heroicon-o-building-library')->columns(2)->schema([
                    Select::make('bank_name')->label(__('admin.fields.bank_name'))->searchable()
                        ->options(fn (?Provider $record) => Bank::options($record?->bank_name))->disabled(fn () => ! static::canEditBank()),
                    TextInput::make('account_holder')->label(__('admin.fields.account_holder'))->maxLength(150)->disabled(fn () => ! static::canEditBank()),
                    SaudiInput::iban()->label(__('admin.fields.iban'))->disabled(fn () => ! static::canEditBank())
                        ->helperText(fn () => static::canEditBank() ? __('admin.hints.iban') : __('admin.hints.bank_locked')),
                ]),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(4)->components([
            Section::make()->columnSpanFull()->columns(4)->schema([
                ImageEntry::make('logo')->label(__('admin.fields.logo'))->hiddenLabel()->disk('public')->circular()->imageSize(72)
                    ->visible(fn (Provider $r) => filled($r->logo)),
                Grid::make(1)->columnSpan(fn (Provider $r) => filled($r->logo) ? 2 : 3)->schema([
                    TextEntry::make('name_ar')->formatStateUsing(Fmt::localized('name'))->label(__('admin.fields.name'))->hiddenLabel()->weight('bold')->size('lg')
                        ->helperText(fn (Provider $r) => $r->name_en),
                ]),
                TextEntry::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn ($state, Provider $record) => $record->isDraft() ? __('admin.providers.draft') : $state->getLabel())
                    ->color(fn ($state, Provider $record) => $record->isDraft() ? 'gray' : $state->getColor())
                    ->helperText(fn (Provider $record) => $record->isDraft() ? __('admin.providers.draft_hint') : null),
            ]),
            // Cards instead of loose rows; a line with nothing in it is left out rather than shown as a dash.
            Section::make(__('admin.tabs.overview'))->icon('heroicon-o-identification')->compact()->columnSpan(2)->columns(2)->schema([
                TextEntry::make('owner.name')->label(__('admin.fields.owner'))->weight('medium'),
                TextEntry::make('phone')->label(__('admin.fields.phone'))->placeholder(fn () => __('admin.no_value'))->formatStateUsing(fn ($state) => Fmt::phone($state))->copyable()->weight('medium'),
                TextEntry::make('email')->label(__('admin.fields.email'))->placeholder(fn () => __('admin.no_value'))->copyable(),
                TextEntry::make('city.name_ar')->formatStateUsing(Fmt::localized('city.name'))->label(__('admin.fields.city'))->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('maps_url')->label(__('admin.fields.maps_url'))->icon('heroicon-o-map-pin')
                    ->formatStateUsing(fn () => __('admin.actions.open_map'))->url(fn ($state) => $state, true)->color('primary')
                    ->visible(fn (Provider $r) => filled($r->maps_url)),
                TextEntry::make('website')->label(__('admin.fields.website'))->url(fn ($state) => $state, true)->color('primary')
                    ->visible(fn (Provider $r) => filled($r->website)),
                TextEntry::make('address')->label(__('admin.fields.address'))->columnSpanFull()
                    ->visible(fn (Provider $r) => filled($r->address)),
            ]),
            Section::make(__('admin.tabs.legal'))->icon('heroicon-o-scale')->compact()->schema([
                TextEntry::make('cr_number')->label(__('admin.fields.cr_number'))->placeholder(fn () => __('admin.no_value'))->copyable()->weight('medium')
                    // The same register number on another live business is said here, before anything is approved (ADM1-15).
                    ->helperText(fn ($record) => ($other = CommercialRegister::holder($record->cr_number, $record->id)) ? __('store.validation.cr_duplicate_admin', ['name' => $other->name_ar, 'id' => $other->id]) : null)
                    ->color(fn ($record) => CommercialRegister::holder($record->cr_number, $record->id) ? 'danger' : null),
                TextEntry::make('legal_name')->label(__('admin.fields.legal_name'))->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('vat_number')->label(__('admin.fields.vat_number'))->placeholder(fn () => __('admin.no_value'))->copyable(),
            ]),
            Section::make(__('admin.tabs.bank'))->icon('heroicon-o-building-library')->compact()->schema([
                TextEntry::make('bank_name')->label(__('admin.fields.bank_name'))->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('account_holder')->label(__('admin.fields.account_holder'))->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('iban')->label(__('admin.fields.iban'))->placeholder(fn () => __('admin.no_value'))->fontFamily('mono')
                    // In full for finance only; everyone else sees the last four characters.
                    ->formatStateUsing(fn (?string $state) => static::seesIban() ? $state : Fmt::maskIban($state))
                    ->copyable(fn () => static::seesIban()),
            ]),
            Section::make(__('admin.tabs.balances'))->icon('heroicon-o-banknotes')->compact()->columnSpanFull()->columns(6)
                ->visible(fn () => auth()->user()?->can('ledger.view') || auth()->user()?->can('settlements.view'))
                ->schema(fn () => collect(['pending', 'available', 'in_settlement', 'paid_out', 'lifetime_sales', 'lifetime_commission'])
                    ->map(fn (string $key) => TextEntry::make("balance_{$key}")->label(__("admin.balances.{$key}"))
                        ->state(fn (Provider $r) => Fmt::sar(static::balances($r)[$key]))
                        ->weight($key === 'available' ? 'bold' : 'medium')
                        ->color($key === 'available' ? 'success' : null))
                    ->all()),
            Section::make(__('admin.providers.review_card'))->icon('heroicon-o-clipboard-document-check')->compact()->columnSpanFull()->columns(4)->schema([
                TextEntry::make('submitted_at')->label(__('admin.fields.submitted_at'))->dateTime('Y-m-d H:i')->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('approved_at')->label(__('admin.fields.approved_at'))->dateTime('Y-m-d H:i')->placeholder(fn () => __('admin.no_value'))
                    ->helperText(fn (Provider $r) => $r->approver?->name),
                TextEntry::make('rating_avg')->label(__('admin.fields.rating'))
                    ->formatStateUsing(fn ($state, Provider $r) => number_format((float) $state, 1).' ★ ('.$r->rating_count.')'),
                TextEntry::make('internal_rating')->label(__('admin.fields.internal_rating'))->badge()->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('rejection_reason')->label(__('admin.fields.status_reason'))->columnSpanFull()->color('danger')
                    ->visible(fn (Provider $r) => filled($r->rejection_reason)),
                TextEntry::make('bio_ar')->label(__('admin.fields.bio_ar'))->columnSpanFull()
                    ->visible(fn (Provider $r) => filled($r->bio_ar)),
                TextEntry::make('internal_notes')->label(__('admin.fields.internal_notes'))->columnSpanFull()
                    ->visible(fn (Provider $r) => filled($r->internal_notes)),
            ]),
        ]);
    }

    public static function seesIban(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->can('settlements.view') || $user?->can('settlements.manage'));
    }

    /** Cached per request so the six balance entries run the queries once. */
    public static function balances(Provider $provider): array
    {
        static $cache = [];

        return $cache[$provider->id] ??= app(LedgerService::class)->balances($provider);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['city', 'owner', 'venues'])->withCount('venues'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                ImageColumn::make('logo')->label('')->disk('public')->circular()->imageSize(36),
                TextColumn::make('name_ar')->formatStateUsing(Fmt::localized('name'))->label(__('admin.providers.company_col'))->weight('bold')
                    // Name, commercial register, or the store's phone typed in any spelling (05…, ٠٥…, +966…).
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($q) => $q
                        ->where('name_ar', 'like', Like::contains($search))->orWhere('name_en', 'like', Like::contains($search))
                        ->orWhere('cr_number', 'like', Like::contains(PhoneSearch::latinDigits($search)))
                        ->orWhere('phone', 'like', PhoneSearch::pattern($search))->orWhere('email', 'like', Like::contains($search))))
                    // Two requests with the same name are told apart by the register number and the owner's mobile.
                    ->description(fn (Provider $r) => collect([$r->name_en, $r->cr_number, Fmt::phone($r->phone)])->filter()->implode(' · ')),
                TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn ($state, Provider $r) => $r->isDraft() ? __('admin.providers.draft') : $state->getLabel())
                    ->color(fn ($state, Provider $r) => $r->isDraft() ? 'gray' : $state->getColor()),
                TextColumn::make('internal_rating')->label(__('admin.fields.internal_rating'))->badge()->placeholder(fn () => __('admin.no_value'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('city.name_ar')->formatStateUsing(Fmt::localized('city.name'))->label(__('admin.fields.city'))->placeholder(fn () => __('admin.no_value'))->toggleable(),
                // The company's store as customers see it, next to the company itself: one list instead of two.
                TextColumn::make('store')->label(__('admin.providers.store_col'))
                    ->state(fn (Provider $r) => ($v = $r->venues->first()) ? Fmt::tr($v, 'name') : null)
                    ->placeholder(fn () => __('admin.providers.no_store'))
                    ->icon('heroicon-o-building-storefront')
                    ->url(fn (Provider $r) => ($v = $r->venues->first()) ? VenueResource::getUrl('view', ['record' => $v]) : null),
                TextColumn::make('store_status')->label(__('admin.providers.store_status_col'))->badge()
                    ->state(fn (Provider $r) => $r->venues->first()?->status)
                    ->placeholder(fn () => __('admin.no_value')),
                TextColumn::make('rating_avg')->label(__('admin.fields.rating'))->formatStateUsing(fn ($state) => number_format((float) $state, 1).' ★')->sortable(),
                TextColumn::make('created_at')->label(__('admin.fields.created_at'))->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('internal_rating')->label(__('admin.fields.internal_rating'))->options(InternalRating::class),
                SelectFilter::make('city_id')->label(__('admin.fields.city'))->relationship('city', 'name_ar')->getOptionLabelFromRecordUsing(fn ($record) => Fmt::tr($record, 'name')),
                SelectFilter::make('sector')->label(__('admin.fields.sector'))->relationship('sectors', 'name_ar')->getOptionLabelFromRecordUsing(fn ($record) => Fmt::tr($record, 'name')),
                TrashedFilter::make(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [
            DocumentsRelationManager::class,
            SectorsRelationManager::class,
            MembersRelationManager::class,
            VenuesRelationManager::class,
            OrdersRelationManager::class,
            SettlementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProviders::route('/'),
            'create' => CreateProvider::route('/create'),
            'view' => ViewProvider::route('/{record}'),
            'edit' => EditProvider::route('/{record}/edit'),
        ];
    }
}
