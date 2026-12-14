<?php

namespace App\Filament\Resources\ProviderDocuments\Pages;

use App\Enums\DocumentStatus;
use App\Filament\Resources\ProviderDocuments\ProviderDocumentResource;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ManageProviderDocuments extends ManageRecords
{
    protected static string $resource = ProviderDocumentResource::class;

    public function getTabs(): array
    {
        return [
            'pending' => Tab::make(DocumentStatus::Pending->getLabel())
                ->modifyQueryUsing(fn ($query) => $query->where('status', DocumentStatus::Pending))
                ->badge(fn () => ProviderDocumentResource::getNavigationBadge())
                ->badgeColor('warning'),
            'all' => Tab::make(__('admin.tabs.all')),
        ];
    }
}
