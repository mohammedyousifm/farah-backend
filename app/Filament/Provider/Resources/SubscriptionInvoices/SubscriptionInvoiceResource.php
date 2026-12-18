<?php

namespace App\Filament\Provider\Resources\SubscriptionInvoices;

use App\Filament\Provider\Concerns\ProviderResource;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Resources\SubscriptionInvoices\Pages\ListSubscriptionInvoices;
use App\Filament\Support\SubscriptionInvoiceTable;
use App\Models\SubscriptionInvoice;
use Filament\Resources\Resource;
use Filament\Tables\Table;

/** The invoices of the plans this store paid for, each as a PDF. Read-only. */
class SubscriptionInvoiceResource extends Resource
{
    use ProviderResource;

    protected static ?string $model = SubscriptionInvoice::class;

    protected static ?string $tenantRelationshipName = 'subscriptionInvoices';

    protected static string $area = 'plans';

    protected static ?string $viewPermission = 'finance.view';

    protected static ?string $managePermission = null;

    protected static string $langKey = 'subscription_invoices';

    protected static ?string $slug = 'invoices';

    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Venues;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 5; // right after "my plan"

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns(SubscriptionInvoiceTable::columns())
            ->recordActions([SubscriptionInvoiceTable::openAction()])
            ->emptyStateIcon('heroicon-o-document-text')
            ->emptyStateHeading(__('provider.plans.no_invoices'))
            ->emptyStateDescription(__('provider.plans.no_invoices_hint'));
    }

    public static function getPages(): array
    {
        return ['index' => ListSubscriptionInvoices::route('/')];
    }
}
