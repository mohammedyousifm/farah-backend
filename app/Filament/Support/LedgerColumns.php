<?php

namespace App\Filament\Support;

use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;

/** Columns of the money movements shown inside a settlement (the stand-alone ledger page was removed). */
class LedgerColumns
{
    public static function columns(bool $withProvider = true): array
    {
        return array_values(array_filter([
            TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable(),
            TextColumn::make('account')->label(__('admin.fields.account'))->badge()->color('gray')
                ->formatStateUsing(fn ($state) => __("admin.accounts.{$state}")),
            TextColumn::make('type')->label(__('admin.fields.type'))->badge(),
            $withProvider ? TextColumn::make('provider.name_ar')->formatStateUsing(Fmt::localized('provider.name'))->label(__('admin.fields.provider'))->placeholder(fn () => __('admin.no_value'))->limit(25)->searchable() : null,
            TextColumn::make('order.number')->label(__('admin.fields.order'))->placeholder(fn () => __('admin.no_value'))->searchable(),
            TextColumn::make('settlement.number')->label(__('admin.fields.settlement'))->placeholder(fn () => __('admin.no_value'))->toggleable(),
            TextColumn::make('amount')->label(__('admin.fields.amount'))
                ->formatStateUsing(fn ($state) => Fmt::sar($state))
                ->color(fn ($state) => $state < 0 ? 'danger' : 'success')
                ->summarize(Sum::make()->label(__('admin.fields.total'))->formatStateUsing(fn ($state) => Fmt::sar($state))),
            TextColumn::make('description')->label(__('admin.fields.description'))->limit(40)->placeholder(fn () => __('admin.no_value'))->wrap(),
            TextColumn::make('available_at')->label(__('admin.fields.available_at'))->dateTime()->placeholder(fn () => __('admin.no_value'))->toggleable(),
        ]));
    }
}
