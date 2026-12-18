<?php

namespace App\Filament\Provider\Resources\SubscriptionInvoices\Pages;

use App\Filament\Provider\Resources\SubscriptionInvoices\SubscriptionInvoiceResource;
use Filament\Resources\Pages\ListRecords;

class ListSubscriptionInvoices extends ListRecords
{
    protected static string $resource = SubscriptionInvoiceResource::class;
}
