<?php

namespace App\Filament\Resources\Providers\Pages;

use App\Enums\InternalRating;
use App\Enums\ProviderStatus;
use App\Filament\Resources\Providers\ProviderResource;
use App\Filament\Support\Act;
use App\Filament\Support\SaudiInput;
use App\Models\Bank;
use App\Models\Provider;
use App\Services\ProviderService;
use App\Services\SettlementService;
use App\Support\AdminEntry;
use App\Support\LocalTime;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class ViewProvider extends ViewRecord
{
    protected static string $resource = ProviderResource::class;

    /** One row of tabs: the business card first, then documents, types, team, stores, orders, settlements. */
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('admin.providers.data_tab');
    }

    public function getContentTabIcon(): ?string
    {
        return 'heroicon-o-identification';
    }

    private function service(): ProviderService
    {
        return app(ProviderService::class);
    }

    protected function getHeaderActions(): array
    {
        $can = fn () => ProviderResource::canManage();
        /** @var Provider $p */
        $p = $this->getRecord();

        return [
            Action::make('approve')->label(__('admin.actions.approve'))->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn () => $can() && ! $p->isDraft() && in_array($p->status, [ProviderStatus::Pending, ProviderStatus::Rejected], true))
                ->modalDescription(fn () => trim(__('admin.providers.approve_hint').' '.collect([
                    blank($p->iban) ? __('admin.providers.approve_no_bank') : null,
                    $p->venues()->whereDoesntHave('media')->exists() ? __('admin.providers.approve_no_photos') : null,
                    $p->venues()->where(fn ($v) => $v->whereNull('lat')->orWhereNull('lng'))->exists() ? __('admin.providers.approve_no_location') : null,
                ])->filter()->implode(' ')))
                ->schema([
                    CheckboxList::make('sector_ids')->label(__('admin.fields.approved_sectors'))
                        ->options(fn () => $p->sectors()->pluck('sectors.name_ar', 'sectors.id'))
                        ->default(fn () => $p->sectors()->pluck('sectors.id')->all())
                        // At least one: an empty list used to mean "all of them". A type left unticked stays
                        // pending and its activities are held back (ProviderService::approve).
                        ->required(fn () => $p->sectors()->exists())
                        ->helperText(__('admin.providers.approve_sectors_hint'))
                        ->columns(2),
                ])
                ->action(fn (array $data) => Act::run(fn () => $this->service()->approve($p, auth()->user(), $data['sector_ids'] ?? []))),

            Act::withReason('reject', __('admin.actions.reject'), fn (Provider $r, string $reason) => $this->service()->reject($r, auth()->user(), $reason))
                ->visible(fn () => $can() && ! $p->isDraft() && $p->status === ProviderStatus::Pending),

            // Fill in what the owner would (store, logo, hours, activities, tables, documents) in their own dashboard.
            Action::make('enter')->label(__('admin.providers.enter'))->icon('heroicon-o-arrow-top-right-on-square')->color('primary')
                ->visible(fn () => $can() && $p->owner !== null)
                ->requiresConfirmation()->modalHeading(__('admin.providers.enter'))->modalDescription(__('admin.providers.enter_hint'))
                ->action(function () use ($p): void {
                    $link = AdminEntry::link($p, auth()->user());

                    if (! $link) {
                        Notification::make()->danger()->title(__('admin.providers.enter_unavailable'))->send();

                        return;
                    }

                    $this->js('window.open('.json_encode($link).', "_blank")');
                }),

            Action::make('rating')->label(__('admin.actions.internal_rating'))->icon('heroicon-o-swatch')->color('gray')
                ->visible($can)
                ->fillForm(fn () => ['internal_rating' => $p->internal_rating?->value, 'internal_notes' => $p->internal_notes])
                ->schema([
                    Select::make('internal_rating')->label(__('admin.fields.internal_rating'))->options(InternalRating::class),
                    Textarea::make('internal_notes')->label(__('admin.fields.internal_notes'))->rows(4)->maxLength(5000),
                ])
                ->action(fn (array $data) => Act::run(fn () => $p->update($data))),

            ActionGroup::make([
                Action::make('generate_settlement')->label(__('admin.actions.generate_settlement'))->icon('heroicon-o-document-currency-dollar')
                    ->visible(fn () => auth()->user()?->can('settlements.manage') && $p->status === ProviderStatus::Approved)
                    ->schema([DatePicker::make('until')->label(__('admin.fields.until'))->default(fn () => LocalTime::today())->required()])
                    ->action(fn (array $data) => Act::run(fn () => app(SettlementService::class)->generate($p, Carbon::parse($data['until']), auth()->user(), false))),

                Act::withReason('suspend', __('admin.actions.suspend'), fn (Provider $r, string $reason) => $this->service()->suspend($r, auth()->user(), $reason), 'danger', 'heroicon-o-pause-circle')
                    ->modalDescription(__('admin.providers.suspend_hint'))
                    ->visible(fn () => $can() && $p->status === ProviderStatus::Approved),

                Action::make('reactivate')->label(__('admin.actions.reactivate'))->icon('heroicon-o-play-circle')->color('success')
                    ->visible(fn () => $can() && $p->status === ProviderStatus::Suspended)
                    ->requiresConfirmation()
                    ->modalDescription(__('admin.providers.reactivate_hint'))
                    ->action(fn () => Act::run(fn () => $this->service()->reactivate($p, auth()->user()))),

                // Finance has no "edit provider" right, yet it is the one that may change where payouts go.
                Action::make('bank')->label(__('admin.providers.edit_bank'))->icon('heroicon-o-building-library')
                    ->visible(fn () => ProviderResource::canEditBank())
                    ->fillForm(fn () => $p->only(['bank_name', 'account_holder', 'iban']))
                    ->schema([
                        Select::make('bank_name')->label(__('admin.fields.bank_name'))->searchable()->options(fn () => Bank::options($p->bank_name)),
                        TextInput::make('account_holder')->label(__('admin.fields.account_holder'))->maxLength(150),
                        SaudiInput::iban()->label(__('admin.fields.iban'))->helperText(__('admin.hints.iban')),
                    ])
                    ->action(fn (array $data) => Act::run(fn () => $p->update(Arr::only($data, ['bank_name', 'account_holder', 'iban'])))),

                EditAction::make(),
            ]),
        ];
    }
}
