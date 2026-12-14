<?php

namespace App\Filament\Provider\Resources\SectorRequests;

use App\Enums\RequestStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Concerns\ProviderResource;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Resources\SectorRequests\Pages\ManageSectorRequests;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Models\Sector;
use App\Models\SectorRequest;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Requests to join an existing sector or to add a new one (same rules as the provider API). */
class SectorRequestResource extends Resource
{
    use ProviderResource;

    protected static ?string $model = SectorRequest::class;

    protected static string $area = 'sectors';

    protected static ?string $viewPermission = 'profile.manage'; // a member without it does not see this area at all

    protected static ?string $managePermission = 'profile.manage';

    protected static string $langKey = 'sector_requests';

    protected static ?string $slug = 'sector-requests';

    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Account;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-plus-circle';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        // The choice comes first: join an activity type that exists, or suggest one that does not. Only the
        // fields of the chosen path are shown.
        return $schema->columns(2)->components([
            Radio::make('kind')->label(__('provider.sector_requests.kind'))->live()->default('existing')->required()->columnSpanFull()
                ->options(['existing' => __('provider.sector_requests.kind_existing'), 'new' => __('provider.sector_requests.kind_new')])
                ->descriptions(['existing' => __('provider.sector_requests.kind_existing_hint'), 'new' => __('provider.sector_requests.kind_new_hint')]),
            Select::make('sector_id')->label(__('provider.fields.existing_sector'))->columnSpanFull()->searchable()
                ->options(fn () => Sector::where('is_active', true)
                    ->whereNotIn('id', ProviderAccess::provider()?->sectors()->pluck('sectors.id') ?? [])
                    ->orderBy('sort_order')->pluck(Fmt::col('name'), 'id'))
                ->required(fn (Get $get) => $get('kind') !== 'new')->visible(fn (Get $get) => $get('kind') !== 'new'),
            TextInput::make('name_ar')->label(__('provider.fields.new_sector_ar'))->maxLength(60)
                ->helperText(__('provider.sector_requests.name_ar_hint'))
                ->required(fn (Get $get) => $get('kind') === 'new')->visible(fn (Get $get) => $get('kind') === 'new'),
            TextInput::make('name_en')->label(__('provider.fields.new_sector_en'))->maxLength(60)
                ->helperText(__('provider.sector_requests.name_en_hint'))
                ->visible(fn (Get $get) => $get('kind') === 'new'),
            Textarea::make('description')->label(__('provider.fields.description'))->rows(3)->maxLength(500)->columnSpanFull()
                ->helperText(__('provider.sector_requests.description_hint'))
                ->required(fn (Get $get) => $get('kind') === 'new'),
        ]);
    }

    public static function store(array $data): SectorRequest
    {
        $provider = ProviderAccess::provider();
        // The form says which path was taken; a suggestion never carries an existing type along.
        $sectorId = ($data['kind'] ?? null) === 'new' ? null : ($data['sector_id'] ?? null);

        // A suggested name that is already an activity type: point at it instead of opening a duplicate.
        if (! $sectorId && filled($name = trim((string) ($data['name_ar'] ?? '')))) {
            $en = trim((string) ($data['name_en'] ?? ''));
            $match = Sector::where('is_active', true)
                ->where(fn ($q) => $q->where('name_ar', $name)->when($en !== '', fn ($q) => $q->orWhereRaw('LOWER(name_en) = ?', [mb_strtolower($en)])))
                ->first();
            if ($match) {
                throw new BusinessException(__('provider.sector_requests.already_exists', ['name' => $match->tr('name')]), 'sector_exists');
            }
        }

        if ($sectorId && $provider->sectors()->where('sectors.id', $sectorId)->exists()) {
            throw new BusinessException(__('api.providers.sector_exists'), 'sector_exists');
        }
        if ($provider->sectorRequests()->where('status', RequestStatus::Pending)
            ->where(fn ($q) => $sectorId ? $q->where('sector_id', $sectorId) : $q->where('name_ar', $data['name_ar'] ?? ''))->exists()) {
            throw new BusinessException(__('api.providers.sector_request_pending'), 'sector_request_pending');
        }

        $sector = $sectorId ? Sector::find($sectorId) : null;

        return $provider->sectorRequests()->create([
            'sector_id' => $sector?->id,
            'name_ar' => $sector?->name_ar ?? $data['name_ar'],
            'name_en' => $sector?->name_en ?? ($data['name_en'] ?? null),
            'description' => $data['description'] ?? null,
            'status' => RequestStatus::Pending,
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->emptyStateIcon('heroicon-o-plus-circle')
            ->emptyStateHeading(__('provider.sector_requests.empty_title'))
            ->emptyStateDescription(__('provider.sector_requests.empty_text'))
            ->columns([
                TextColumn::make(Fmt::col('name'))->label(__('provider.fields.requested_sector'))->weight('bold')
                    ->state(fn (SectorRequest $r) => Fmt::tr($r, 'name')),
                TextColumn::make('description')->label(__('provider.fields.description'))->limit(60)->placeholder(fn () => __('provider.no_value')),
                TextColumn::make('status')->label(__('provider.fields.status'))->badge()->wrap()
                    ->description(fn (SectorRequest $r) => $r->status === RequestStatus::Rejected && filled($r->admin_notes)
                        ? $r->admin_notes
                        : __('provider.sector_requests.status_text.'.$r->status->value)),
                TextColumn::make('reviewed_at')->label(__('provider.fields.reviewed_at'))->dateTime('Y-m-d')->placeholder(fn () => __('provider.no_value')),
                TextColumn::make('created_at')->label(__('provider.fields.created_at'))->since(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageSectorRequests::route('/')];
    }
}
