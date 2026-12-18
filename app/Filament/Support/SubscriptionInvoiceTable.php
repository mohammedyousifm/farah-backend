<?php

namespace App\Filament\Support;

use App\Models\SubscriptionInvoice;
use App\Services\SubscriptionInvoiceService;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;

/** The plan-invoice list, the same in the store's dashboard and the admin's (which also names the store). */
class SubscriptionInvoiceTable
{
    /** @return array<int, TextColumn> */
    public static function columns(bool $withProvider = false): array
    {
        $tz = config('farah.timezone');
        $day = fn ($date) => $date?->timezone($tz)->format('Y/m/d');

        return array_values(array_filter([
            TextColumn::make('number')->label(__('invoice.number'))->fontFamily('mono')->weight('bold')->searchable()->copyable(),
            $withProvider ? TextColumn::make('provider.name_ar')->label(__('admin.fields.provider'))->formatStateUsing(Fmt::localized('provider.name'))->searchable() : null,
            TextColumn::make('plan_name_ar')->label(__('invoice.plan'))->formatStateUsing(fn (SubscriptionInvoice $record) => $record->tr('plan_name'))
                ->description(fn (SubscriptionInvoice $record) => __('invoice.from_to', ['from' => $day($record->starts_at), 'to' => $day($record->ends_at)])),
            TextColumn::make('issued_at')->label(__('invoice.issued_at'))->dateTime('Y/m/d H:i', $tz)->sortable(),
            TextColumn::make('net')->label(__('invoice.net_short'))->formatStateUsing(fn ($state) => Fmt::sar($state)),
            TextColumn::make('vat_amount')->label(__('invoice.vat_short'))->formatStateUsing(fn ($state) => Fmt::sar($state))
                ->description(fn (SubscriptionInvoice $record) => SubscriptionInvoiceService::rate($record->vat_rate).'%'),
            TextColumn::make('total')->label(__('invoice.total'))->formatStateUsing(fn ($state) => Fmt::sar($state))->weight('bold')->sortable(),
        ]));
    }

    public static function openAction(): Action
    {
        return Action::make('pdf')->label(__('invoice.open'))->icon('heroicon-o-document-arrow-down')
            ->url(fn (SubscriptionInvoice $record) => $record->pdfUrl(), shouldOpenInNewTab: true);
    }
}
