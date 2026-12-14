<?php

namespace App\Filament\Provider\Resources\Venues\Pages;

use App\Filament\Provider\Resources\Venues\VenueResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewVenue extends ViewRecord
{
    protected static string $resource = VenueResource::class;

    /** One row of tabs: the store, its activities, its tables, its pictures. Each opens alone, nothing is stacked. */
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('provider.venues.store_tab');
    }

    public function getContentTabIcon(): ?string
    {
        return 'heroicon-o-building-storefront';
    }

    protected function getHeaderActions(): array
    {
        return [VenueResource::submitAction(), VenueResource::scheduleAction(), VenueResource::hoursAction(), EditAction::make()];
    }
}
