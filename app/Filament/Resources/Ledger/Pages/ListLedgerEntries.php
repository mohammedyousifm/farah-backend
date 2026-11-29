<?php

namespace App\Filament\Resources\Ledger\Pages;

use App\Filament\Resources\Ledger\LedgerEntryResource;
use App\Filament\Support\Act;
use App\Models\Provider;
use App\Models\Setting;
use App\Services\LedgerService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;

class ListLedgerEntries extends ListRecords
{
    protected static string $resource = LedgerEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('adjustment')->label(__('admin.actions.manual_adjustment'))->icon('heroicon-o-adjustments-horizontal')
                ->visible(fn () => Act::can('ledger.manage'))
                ->modalDescription(fn () => __('admin.hints.ledger_adjustment').' '.__('admin.ledger.limit_hint', ['max' => number_format((float) Setting::get('ledger_adjustment_max'), 2)]))
                ->schema([
                    Select::make('provider_id')->label(__('admin.fields.provider'))->required()->searchable()->live()
                        ->options(fn () => Provider::orderBy('name_ar')->pluck('name_ar', 'id'))
                        // The balance the entry will change, so the amount is typed with it in view.
                        ->helperText(function (Get $get) {
                            $provider = Provider::find($get('provider_id'));
                            if (! $provider) {
                                return null;
                            }
                            $balances = app(LedgerService::class)->balances($provider);

                            return __('admin.ledger.balance_now', ['available' => number_format($balances['available'], 2), 'pending' => number_format($balances['pending'], 2)]);
                        }),
                    TextInput::make('amount')->label(__('admin.fields.amount'))->numeric()->required()
                        ->suffix(__('admin.currency'))->helperText(__('admin.hints.signed_amount'))
                        ->minValue(fn () => -(float) Setting::get('ledger_adjustment_max'))->maxValue(fn () => (float) Setting::get('ledger_adjustment_max'))
                        ->validationMessages([
                            'min' => __('admin.ledger.amount_over_limit', ['max' => number_format((float) Setting::get('ledger_adjustment_max'), 2)]),
                            'max' => __('admin.ledger.amount_over_limit', ['max' => number_format((float) Setting::get('ledger_adjustment_max'), 2)]),
                        ])
                        ->rules([fn () => function (string $attribute, $value, \Closure $fail) {
                            $max = (float) Setting::get('ledger_adjustment_max');
                            if ((float) $value == 0.0) {
                                $fail(__('admin.ledger.amount_zero'));
                            } elseif ($max > 0 && abs((float) $value) > $max) {
                                $fail(__('admin.ledger.amount_over_limit', ['max' => number_format($max, 2)]));
                            }
                        }]),
                    Textarea::make('description')->label(__('admin.fields.adjustment_reason'))->required()->minLength(5)->maxLength(255)
                        ->validationMessages(['required' => __('admin.ledger.reason_required'), 'min' => __('admin.ledger.reason_required')]),
                ])
                ->action(fn (array $data) => Act::run(fn () => app(LedgerService::class)->adjustment(
                    Provider::findOrFail($data['provider_id']), (float) $data['amount'], $data['description'],
                ))),
        ];
    }
}
