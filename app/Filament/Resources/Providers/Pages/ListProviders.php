<?php

namespace App\Filament\Resources\Providers\Pages;

use App\Enums\ProviderStatus;
use App\Enums\VenueStatus;
use App\Filament\Resources\Providers\ProviderResource;
use App\Services\KpiService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListProviders extends ListRecords
{
    protected static string $resource = ProviderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(__('admin.tabs.all'))];

        foreach (ProviderStatus::cases() as $status) {
            $tabs[$status->value] = Tab::make($status->getLabel())
                // "Awaiting approval" is what was sent; accounts still being filled have their own tab below.
                ->modifyQueryUsing(fn ($query) => $query->where('status', $status)
                    ->when($status === ProviderStatus::Pending, fn ($q) => $q->whereNotNull('submitted_at')))
                ->badge(fn () => $status === ProviderStatus::Pending ? (app(KpiService::class)->queue()['providers'] ?: null) : null)
                ->badgeColor('warning');
        }

        $tabs['draft'] = Tab::make(__('admin.providers.draft'))
            ->modifyQueryUsing(fn ($query) => $query->where('status', ProviderStatus::Pending)->whereNull('submitted_at'));

        // Stores sent for review, whatever the state of their company.
        $tabs['store_review'] = Tab::make(__('admin.providers.store_review_tab'))
            ->modifyQueryUsing(fn ($query) => $query->whereHas('venues', fn ($q) => $q->where('status', VenueStatus::PendingReview)))
            ->badge(fn () => ProviderResource::getEloquentQuery()->whereHas('venues', fn ($q) => $q->where('status', VenueStatus::PendingReview))->count() ?: null)
            ->badgeColor('warning');

        return $tabs;
    }
}
