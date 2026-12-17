<?php

namespace App\Filament\Provider\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\Provider\Resources\Orders\OrderResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Act;
use App\Models\Order;
use App\Services\OrderService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    public function getTitle(): string
    {
        return __('provider.orders.one', ['number' => $this->getRecord()->number]);
    }

    /** A counter booking the store recorded can be taken back by the store: the time is free again at once. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancel_counter')->label(__('provider.orders.cancel_offline'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (Order $record) => $record->channel === 'offline' && $record->status === OrderStatus::Confirmed
                    && ProviderAccess::allows('orders.offline'))
                ->requiresConfirmation()
                ->modalDescription(__('provider.orders.cancel_offline_confirm'))
                ->action(function (Order $record) {
                    Act::run(fn () => app(OrderService::class)->cancelOffline($record), __('provider.orders.cancel_offline_done'));
                    $this->refreshFormData(['status', 'cancelled_at']);
                }),
        ];
    }
}
