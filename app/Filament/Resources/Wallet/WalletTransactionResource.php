<?php

namespace App\Filament\Resources\Wallet;

use App\Enums\UserType;
use App\Enums\WalletTransactionType;
use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\Wallet\Pages\ListWalletTransactions;
use App\Filament\Support\Act;
use App\Filament\Support\Fmt;
use App\Models\Complaint;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\OtpService;
use App\Services\WalletService;
use App\Support\ArabicSearch;
use App\Support\PhoneSearch;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Customer wallets: every movement, read-only. Money goes in through a refund, or through
 * the "add balance" action (compensation or a reward). There is no top-up.
 */
class WalletTransactionResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = WalletTransaction::class;

    protected static string $permissionModule = 'wallet';

    protected static string $langKey = 'wallet';

    protected static ?string $slug = 'wallet';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::Support;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-wallet';

    protected static ?int $navigationSort = 40;

    public static function readOnly(): bool
    {
        return true;
    }

    /**
     * "Add balance": compensation or a reward. With $user the customer is fixed (user and
     * complaint pages); without it the admin picks the customer (wallet list).
     */
    public static function grantAction(string $name = 'wallet_grant', ?\Closure $user = null, ?\Closure $complaint = null): Action
    {
        return Action::make($name)
            ->label(__($complaint ? 'admin.actions.compensate' : 'admin.actions.wallet_grant'))
            ->icon('heroicon-o-wallet')->color('warning')
            // Offered for customers only (the service refuses anyone else); $user is null on the list page, where the form asks for the customer.
            ->visible(fn () => Act::can('wallet.manage') && (! $user || $user()->type === \App\Enums\UserType::Customer))
            ->modalDescription(function () use ($complaint) {
                $text = __('admin.hints.wallet_grant', [
                    'max' => number_format((float) config('farah.wallet.max_grant'), 2),
                    'customer' => number_format((float) Setting::get('wallet_daily_grant_per_customer'), 2),
                    'staff' => number_format((float) Setting::get('wallet_daily_grant_per_staff'), 2),
                ]);
                // A complaint compensated before, or whose order went back in full: say so before anything is typed.
                $warning = $complaint ? app(WalletService::class)->compensationWarning($complaint()) : null;

                return $warning ? new HtmlString(e($text).'<br><strong style="color:#b45309">'.e($warning).'</strong>') : $text;
            })
            ->schema(array_values(array_filter([
                // Customer accounts only (store owners and staff have no wallet), found by name or by the
                // mobile number however it is typed: 05…, 5…, +966…, with spaces or Arabic digits.
                $user ? null : Select::make('user_id')->label(__('admin.fields.customer'))->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => User::where('type', UserType::Customer->value)
                        ->where(function (Builder $q) use ($search) {
                            $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
                            if (($digits = static::phoneDigits($search)) !== '') {
                                $q->orWhere('phone', 'like', "%{$digits}%");
                            }
                        })
                        ->limit(20)->get()->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} · ".Fmt::phone($u->phone)])->all())
                    ->getOptionLabelUsing(fn ($value) => User::find($value)?->name),
                $complaint ? null : Select::make('type')->label(__('admin.fields.type'))->required()
                    ->options(collect(WalletTransactionType::grantable())->mapWithKeys(fn ($t) => [$t->value => $t->getLabel()])->all())
                    ->default(WalletTransactionType::Compensation->value),
                TextInput::make('amount')->label(__('admin.fields.amount'))->numeric()->required()
                    ->minValue(1)->maxValue((float) config('farah.wallet.max_grant'))->suffix(__('admin.currency')),
                Textarea::make('note')->label(__('admin.fields.wallet_note'))->required()->maxLength(500),
                // Shown only when this complaint was compensated before or its order was fully refunded.
                $complaint ? Checkbox::make('acknowledged')->label(__('admin.wallet.acknowledge'))->accepted()
                    ->validationMessages(['accepted' => __('admin.wallet.acknowledge_required')])
                    ->visible(fn () => app(WalletService::class)->compensationWarning($complaint()) !== null) : null,
            ])))
            ->action(function (array $data) use ($user, $complaint) {
                /** @var Complaint|null $about */
                $about = $complaint ? $complaint() : null;

                Act::run(fn () => app(WalletService::class)->grant(
                    $user ? $user() : User::findOrFail($data['user_id']),
                    (float) $data['amount'],
                    $about ? WalletTransactionType::Compensation : WalletTransactionType::from($data['type']),
                    $data['note'],
                    auth()->user(),
                    $about,
                    (bool) ($data['acknowledged'] ?? false),
                ));
            });
    }

    /** Digits of a mobile number as stored after +966: "055 506 0004", "+966555060004", "٠٥٥٥٠٦٠٠٠٤" → "555060004". */
    public static function phoneDigits(string $search): string
    {
        $digits = preg_replace('/\D+/', '', OtpService::latinDigits($search)) ?? '';

        if (str_starts_with($digits, '00966')) {
            $digits = substr($digits, 5);
        } elseif (str_starts_with($digits, '966')) {
            $digits = substr($digits, 3);
        }

        return ltrim($digits, '0');
    }

    /** "Take back": undoes an addition made by mistake with one linked negative movement (never an edit). */
    public static function reverseAction(): Action
    {
        return Action::make('reverse')->label(__('admin.wallet.reverse'))->icon('heroicon-o-arrow-uturn-left')->color('danger')
            ->visible(fn (WalletTransaction $record) => Act::can('wallet.manage')
                && in_array($record->type, WalletTransactionType::grantable(), true)
                && $record->amount > 0
                && ! WalletTransaction::where('reverses_id', $record->id)->exists())
            ->requiresConfirmation()
            ->modalDescription(fn (WalletTransaction $record) => __('admin.wallet.reverse_hint', ['amount' => number_format($record->amount, 2), 'customer' => $record->user?->name]))
            ->schema([Textarea::make('reason')->label(__('admin.fields.reason'))->required()->minLength(5)->maxLength(500)])
            ->action(fn (WalletTransaction $record, array $data) => Act::run(fn () => app(WalletService::class)->reverseGrant($record, auth()->user(), $data['reason'])));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'order', 'creator']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable(),
                TextColumn::make('user.name')->label(__('admin.fields.customer'))->weight('bold')->searchable(query: fn (Builder $query, string $search) => $query->whereHas('user', fn ($u) => $u
                    ->where(fn ($w) => ArabicSearch::whereName($w, 'name', $search)->orWhere('phone', 'like', PhoneSearch::pattern($search)))))
                    ->description(fn (WalletTransaction $record) => Fmt::phone($record->user?->phone)),
                TextColumn::make('type')->label(__('admin.fields.type'))->badge(),
                TextColumn::make('amount')->label(__('admin.fields.amount'))
                    ->formatStateUsing(fn ($state) => ($state > 0 ? '+' : '').Fmt::sar($state))
                    ->color(fn ($state) => $state < 0 ? 'danger' : 'success')->weight('bold'),
                TextColumn::make('balance_after')->label(__('admin.fields.balance_after'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
                TextColumn::make('order.number')->label(__('admin.fields.order'))->placeholder(fn () => __('admin.no_value'))->searchable(),
                TextColumn::make('note')->label(__('admin.fields.wallet_note'))->placeholder(fn () => __('admin.no_value'))->limit(40)->wrap(),
                TextColumn::make('creator.name')->label(__('admin.fields.created_by'))->placeholder(__('admin.system'))->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('admin.fields.type'))->options(WalletTransactionType::class)->multiple(),
                SelectFilter::make('user_id')->label(__('admin.fields.customer'))->relationship('user', 'name')->searchable(),
            ])
            ->recordActions([static::reverseAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWalletTransactions::route('/'),
        ];
    }
}
