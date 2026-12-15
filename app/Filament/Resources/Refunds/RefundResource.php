<?php

namespace App\Filament\Resources\Refunds;

use App\Enums\RefundStatus;
use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Refunds\Pages\ListRefunds;
use App\Filament\Resources\Refunds\Pages\ViewRefund;
use App\Filament\Support\Act;
use App\Filament\Support\Fmt;
use App\Models\Refund;
use App\Services\KpiService;
use App\Services\RefundService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/** Work-queue: customer refund requests waiting for approval. */
class RefundResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = Refund::class;

    protected static string $permissionModule = 'refunds';

    protected static string $langKey = 'refunds';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::Finance;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'number';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(KpiService::class)->queue()['refunds'];

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function approveAction(): Action
    {
        return Action::make('approve')->label(__('admin.actions.approve'))->icon('heroicon-o-check-circle')->color('success')
            ->visible(fn (Refund $record) => static::canManage() && $record->status === RefundStatus::Requested)
            // A request handled meanwhile in another tab: say so and refresh instead of opening a dead form.
            ->mountUsing(function (Action $action, Refund $record, $livewire, ?Schema $schema = null) {
                if ($record->refresh()->status !== RefundStatus::Requested) {
                    Notification::make()->warning()->title(__('admin.refunds.already_handled'))->send();
                    $livewire->dispatch('$refresh');
                    $action->cancel();
                }
                $schema?->fill(['amount' => $record->amount, 'keep_bookings' => 1]);
            })
            ->modalDescription(function (Refund $record) {
                $text = __('admin.refunds.approve_details', [
                    'asked' => number_format((float) ($record->requested_amount ?? $record->amount), 2),
                    'scope' => __($record->items ? 'admin.refunds.scope_bookings' : 'admin.refunds.scope_order'),
                    'max' => number_format(static::approvalCap($record), 2),
                ]).' '.__('admin.refunds.adjust_note');
                $checkedIn = $record->order->bookings
                    ->when($record->items, fn ($b) => $b->whereIn('id', array_column($record->items, 'booking_id')))
                    ->contains(fn ($b) => $b->checked_in_at !== null);

                return $checkedIn ? new HtmlString(e($text).'<br><strong style="color:#b45309">'.e(__('admin.refunds.checked_in_note')).'</strong>') : $text;
            })
            ->schema(fn (Refund $record) => [
                // The ceiling is what this request is about (its bookings), never the whole order.
                TextInput::make('amount')->label(__('admin.fields.amount'))->numeric()->required()->live(onBlur: true)
                    ->minValue(0.01)->maxValue(static::approvalCap($record))->suffix(__('admin.currency')),
                // Less than the customer asked for: an explicit choice about the booking, and a written reason.
                Radio::make('keep_bookings')->label(__('admin.refunds.bookings_fate'))
                    ->options([1 => __('admin.refunds.keep_bookings'), 0 => __('admin.refunds.cancel_bookings')])
                    ->default(1)->required()
                    ->helperText(__('admin.refunds.reduce_warning'))
                    ->visible(fn (Get $get) => static::isReduced($record, $get('amount'))),
                Textarea::make('notes')->label(__('admin.fields.admin_notes'))->maxLength(1000)
                    ->required(fn (Get $get) => static::isReduced($record, $get('amount')))
                    ->validationMessages(['required' => __('api.refunds.reduction_needs_reason')]),
            ])
            ->action(fn (Refund $record, array $data) => Act::run(fn () => app(RefundService::class)
                ->approve($record, auth()->user(), (float) $data['amount'], $data['notes'] ?? null, (bool) ($data['keep_bookings'] ?? true))));
    }

    private static function approvalCap(Refund $record): float
    {
        return app(RefundService::class)->approvalCap($record->order, $record);
    }

    private static function isReduced(Refund $record, mixed $amount): bool
    {
        return is_numeric($amount) && (float) $amount < (float) ($record->requested_amount ?? $record->amount) - 0.001;
    }

    public static function rejectAction(): Action
    {
        return Action::make('reject')->label(__('admin.actions.reject'))->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (Refund $record) => static::canManage() && $record->status === RefundStatus::Requested)
            ->requiresConfirmation()
            ->schema([
                Textarea::make('notes')->label(__('admin.fields.admin_notes'))->required()->maxLength(1000),
            ])
            ->action(fn (Refund $record, array $data) => Act::run(fn () => app(RefundService::class)
                ->reject($record, auth()->user(), $data['notes'])));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columnSpanFull()->columns(4)->schema([
                TextEntry::make('number')->label(__('admin.fields.number'))->weight('bold')->copyable(),
                TextEntry::make('status')->label(__('admin.fields.status'))->badge(),
                TextEntry::make('type')->label(__('admin.fields.type'))->formatStateUsing(fn ($state) => __("admin.refunds.types.{$state}")),
                TextEntry::make('amount')->label(__('admin.fields.amount'))->formatStateUsing(fn ($state) => Fmt::sar($state))->weight('bold')
                    ->helperText(fn (Refund $r) => $r->keep_bookings ? __('admin.refunds.kept_bookings') : null),
                TextEntry::make('requested_amount')->label(__('admin.refunds.requested_amount'))->formatStateUsing(fn ($state) => Fmt::sar($state))
                    ->visible(fn (Refund $r) => $r->requested_amount !== null && abs($r->requested_amount - $r->amount) > 0.001),
                TextEntry::make('order.number')->label(__('admin.fields.order'))
                    ->url(fn (Refund $r) => OrderResource::getUrl('view', ['record' => $r->order_id])),
                TextEntry::make('order.total')->label(__('admin.fields.order_total'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
                TextEntry::make('order.venue.name_ar')->formatStateUsing(Fmt::localized('order.venue.name'))->label(__('admin.fields.venue')),
                TextEntry::make('customer')->label(__('admin.fields.customer'))->state(fn (Refund $r) => $r->order?->customerDisplayName()),
                TextEntry::make('commission_reversed')->label(__('admin.fields.commission_reversed'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
                TextEntry::make('provider_debit')->label(__('admin.fields.provider_debit'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
                TextEntry::make('gateway_refund_id')->label(__('admin.fields.gateway_refund_id'))->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('requester.name')->label(__('admin.fields.requested_by'))->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime(),
                TextEntry::make('reviewed_at')->label(__('admin.fields.reviewed_at'))->dateTime()->placeholder(fn () => __('admin.no_value'))
                    ->helperText(fn (Refund $r) => $r->reviewer?->name),
                TextEntry::make('processed_at')->label(__('admin.fields.processed_at'))->dateTime()->placeholder(fn () => __('admin.no_value')),
                TextEntry::make('items_display')->label(__('admin.resources.bookings.plural'))
                    ->state(fn (Refund $r) => static::itemsSummary($r))->placeholder(__('admin.refunds.whole_order')),
                TextEntry::make('reason')->label(__('admin.fields.reason'))->placeholder(fn () => __('admin.no_value'))->columnSpanFull()->formatStateUsing(fn ($state) => Fmt::label('reasons', $state)),
                TextEntry::make('admin_notes')->label(__('admin.fields.admin_notes'))->placeholder(fn () => __('admin.no_value'))->columnSpanFull(),
            ]),
        ]);
    }

    /** "Billiards - Table 3 (BK-…), …" from the refund's [{booking_id}] list. */
    public static function itemsSummary(Refund $refund): ?string
    {
        if (empty($refund->items)) {
            return null;
        }

        $bookings = $refund->order->bookings->keyBy('id');

        return collect($refund->items)
            ->map(function ($i) use ($bookings) {
                $booking = $bookings[$i['booking_id'] ?? 0] ?? null;

                return $booking ? $booking->name.' ('.$booking->code.')' : '#'.($i['booking_id'] ?? '?');
            })
            ->implode('، ');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['order.user', 'order.bookings', 'user'])
                ->orderByRaw("status = 'requested' desc"))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->label(__('admin.fields.number'))->searchable()->weight('bold'),
                TextColumn::make('order.number')->label(__('admin.fields.order'))->searchable()
                    ->url(fn (Refund $r) => OrderResource::getUrl('view', ['record' => $r->order_id])),
                TextColumn::make('customer')->label(__('admin.fields.customer'))->state(fn (Refund $r) => $r->order?->customerDisplayName()),
                TextColumn::make('amount')->label(__('admin.fields.amount'))->formatStateUsing(fn ($state) => Fmt::sar($state))->sortable(),
                TextColumn::make('type')->label(__('admin.fields.type'))->formatStateUsing(fn ($state) => __("admin.refunds.types.{$state}"))->badge()->color('gray'),
                TextColumn::make('status')->label(__('admin.fields.status'))->badge(),
                TextColumn::make('reason')->label(__('admin.fields.reason'))->limit(40)->placeholder(fn () => __('admin.no_value'))->wrap()->formatStateUsing(fn ($state) => Fmt::label('reasons', $state)),
                TextColumn::make('created_at')->label(__('admin.fields.created_at'))->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('admin.fields.status'))->options(RefundStatus::class),
                SelectFilter::make('type')->label(__('admin.fields.type'))
                    ->options(['full' => __('admin.refunds.types.full'), 'partial' => __('admin.refunds.types.partial')]),
            ])
            ->recordActions([ViewAction::make(), static::approveAction(), static::rejectAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRefunds::route('/'),
            'view' => ViewRefund::route('/{record}'),
        ];
    }
}
