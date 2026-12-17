<?php

namespace App\Filament\Provider\Resources\Orders;

use App\Enums\OrderStatus;
use App\Filament\Provider\Concerns\ProviderResource;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Resources\Orders\Pages\ListOrders;
use App\Filament\Provider\Resources\Orders\Pages\ViewOrder;
use App\Filament\Provider\Resources\Orders\RelationManagers\BookingsRelationManager;
use App\Filament\Provider\Resources\Orders\RelationManagers\RefundsRelationManager;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Models\Order;
use App\Support\Like;
use App\Support\LocalTime;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Orders (payment containers) of the provider's bookings. Read-only; counter bookings are made from the schedule. */
class OrderResource extends Resource
{
    use ProviderResource;

    protected static ?string $model = Order::class;

    protected static string $area = 'orders';

    protected static ?string $viewPermission = 'orders.view';

    protected static ?string $managePermission = null;

    protected static string $langKey = 'orders';

    protected static ?string $slug = 'orders';

    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Bookings;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'customer_name', 'customer_phone'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Order $record */
        return [
            __('provider.fields.customer') => $record->customerDisplayName(),
            __('provider.fields.total') => Fmt::sar($record->total),
            __('provider.fields.status') => $record->status?->getLabel(),
        ];
    }

    public static function money(): \Closure
    {
        return fn ($state) => Fmt::sar($state);
    }

    public static function infolist(Schema $schema): Schema
    {
        // Like a receipt: the amount and its state, how the store's share comes out of it, then who paid and how.
        // A detail that has no value is left out instead of saying "none".
        return $schema->columns(['lg' => 3])->components([
            View::make('filament.provider.order-hero')->columnSpanFull(),
            Section::make(__('provider.orders.account'))->icon('heroicon-o-calculator')->schema([
                View::make('filament.provider.order-receipt'),
            ]),
            Section::make(__('provider.orders.payment'))->icon('heroicon-o-credit-card')->inlineLabel()->schema([
                static::detail('number', __('provider.fields.number'), fn (Order $r) => $r->number)->copyable()->weight('bold'),
                static::detail('method', __('provider.fields.method'), fn (Order $r) => static::method($r)),
                static::detail('paid_at', __('provider.orders.paid_at'), fn (Order $r) => $r->payment?->paid_at ?? ($r->channel === 'offline' ? $r->confirmed_at : null))
                    ->dateTime('Y-m-d H:i'),
                static::detail('ordered_at', __('provider.orders.ordered_at'), fn (Order $r) => $r->created_at)->dateTime('Y-m-d H:i'),
                static::detail('reference', __('provider.fields.reference'), fn (Order $r) => $r->payment?->reference)
                    ->fontFamily('mono')->limit(13)->copyable()->copyableState(fn (Order $r) => $r->payment?->reference),
                static::detail('created_by_name', __('provider.fields.created_by'), fn (Order $r) => $r->creator?->name),
                static::detail('cancelled_at', __('provider.fields.cancelled_at'), fn (Order $r) => $r->cancelled_at)->dateTime('Y-m-d H:i')
                    ->helperText(fn (Order $r) => Fmt::label('reasons', $r->cancel_reason)),
            ]),
            Section::make(__('provider.fields.customer'))->icon('heroicon-o-user')->inlineLabel()->schema([
                static::detail('customer', __('provider.fields.name'), fn (Order $r) => $r->customerDisplayName())->weight('bold'),
                static::detail('customer_phone_display', __('provider.fields.phone'), fn (Order $r) => Fmt::phone($r->user?->phone ?? $r->customer_phone))->copyable(),
                static::detail('customer_email_display', __('provider.fields.email'), fn (Order $r) => $r->user?->email ?? $r->customer_email)->copyable(),
                static::detail('store', __('provider.fields.venue'), fn (Order $r) => ProviderAccess::manyStores() ? Fmt::tr($r->venue, 'name') : null),
                static::detail('notes', __('provider.fields.notes'), fn (Order $r) => $r->notes),
            ]),
        ]);
    }

    /** One line of details, shown only when there is something to say. */
    private static function detail(string $name, string $label, \Closure $value): TextEntry
    {
        return TextEntry::make($name)->label($label)->state($value)->hidden(fn (Order $record) => blank($value($record)));
    }

    /** "Mada", "Cash": how the customer paid, in the reader's language. */
    public static function method(Order $order): ?string
    {
        $method = $order->offline_payment_method ?: $order->payment?->method;
        $key = ($order->offline_payment_method ? 'provider.orders' : 'admin').'.payment_methods.'.strtolower((string) $method);

        return blank($method) ? null : (trans()->has($key) ? __($key) : $method);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['venue', 'user'])->withCount('bookings'))
            ->defaultSort('created_at', 'desc')
            ->emptyStateIcon('heroicon-o-shopping-bag')
            ->emptyStateHeading(__('provider.orders.empty'))
            ->emptyStateDescription(__('provider.orders.empty_hint'))
            ->columns([
                TextColumn::make('number')->label(__('provider.fields.number'))->searchable()->weight('bold')->copyable(),
                TextColumn::make('venue.name_ar')->visible(fn () => ProviderAccess::manyStores())->formatStateUsing(Fmt::localized('venue.name'))->label(__('provider.fields.venue'))->limit(30),
                TextColumn::make('bookings_count')->label(__('provider.fields.bookings'))->numeric()->toggleable(),
                TextColumn::make('customer')->label(__('provider.fields.customer'))
                    ->state(fn (Order $r) => $r->customerDisplayName())
                    ->description(fn (Order $r) => Fmt::phone($r->user?->phone ?? $r->customer_phone))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($w) => $w
                        ->where('customer_name', 'like', Like::contains(Like::typed($search)))
                        ->orWhere('customer_phone', 'like', Like::contains(Like::typed($search)))
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', Like::contains(Like::typed($search)))->orWhere('phone', 'like', Like::contains(Like::typed($search)))))),
                TextColumn::make('channel')->label(__('provider.fields.channel'))->badge()->color('gray')
                    ->formatStateUsing(fn ($state) => __("provider.orders.channels.{$state}")),
                TextColumn::make('total')->label(__('provider.fields.total'))->formatStateUsing(static::money())->sortable(),
                TextColumn::make('provider_net')->label(__('provider.fields.provider_net'))->formatStateUsing(static::money())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label(__('provider.fields.status'))->badge(),
                TextColumn::make('created_at')->label(__('provider.fields.created_at'))->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('provider.fields.status'))->options(OrderStatus::class)->multiple(),
                SelectFilter::make('venue_id')->visible(fn () => ProviderAccess::manyStores())->label(__('provider.fields.venue'))
                    ->options(fn () => ProviderAccess::provider()?->venues()->orderBy('name_ar')->pluck('name_ar', 'id') ?? [])->searchable(),
                SelectFilter::make('channel')->label(__('provider.fields.channel'))
                    ->options(['online' => __('provider.orders.channels.online'), 'offline' => __('provider.orders.channels.offline')]),
                Filter::make('created_between')
                    ->schema([
                        DatePicker::make('from')->label(__('provider.fields.from')),
                        DatePicker::make('until')->label(__('provider.fields.until')),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', LocalTime::startOfDay($d)))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', LocalTime::endOfDay($d)))),
            ])
            ->filtersFormColumns(2)
            ->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [BookingsRelationManager::class, RefundsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
