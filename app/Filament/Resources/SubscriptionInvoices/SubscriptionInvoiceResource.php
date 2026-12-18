<?php

namespace App\Filament\Resources\SubscriptionInvoices;

use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\SubscriptionInvoices\Pages\ListSubscriptionInvoices;
use App\Filament\Support\SubscriptionInvoiceTable;
use App\Models\SubscriptionInvoice;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Every invoice issued to a store for a plan it paid. Read-only: an invoice is a record. */
class SubscriptionInvoiceResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = SubscriptionInvoice::class;

    protected static string $permissionModule = 'plans';

    protected static string $langKey = 'subscription_invoices';

    protected static ?string $slug = 'subscription-invoices';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::Finance;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 65; // right after the subscriptions

    public static function readOnly(): bool
    {
        return true;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('provider'))
            ->defaultSort('id', 'desc')
            ->columns(SubscriptionInvoiceTable::columns(withProvider: true))
            ->recordActions([SubscriptionInvoiceTable::openAction()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListSubscriptionInvoices::route('/')];
    }
}
