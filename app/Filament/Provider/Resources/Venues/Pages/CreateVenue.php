<?php

namespace App\Filament\Provider\Resources\Venues\Pages;

use App\Filament\Provider\Resources\Venues\Schemas\VenueForm;
use App\Filament\Concerns\KeepsDraft;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\BankFields;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\SaudiInput;
use App\Models\City;
use App\Rules\CommercialRegister;
use App\Rules\VatNumber;
use App\Services\VenueService;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Facades\FilamentView;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/** Creates the venue as a draft through VenueService, with its weekly working hours. */
class CreateVenue extends CreateRecord
{
    use HasWizard {
        getWizardComponent as wizardComponent;
    }
    use KeepsDraft;

    protected static string $resource = VenueResource::class;

    /** Same sections as the edit tabs plus the working hours, one step each. */
    protected function getSteps(): array
    {
        $provider = ProviderAccess::provider();
        // The name and the phone are asked once, in the first step, with the official details of the business.
        // They are taken out of the store steps so nothing is typed twice.
        $moved = ['name_ar', 'name_en', 'phone'];
        $first = [];
        $sections = collect(VenueResource::formSections())->map(function (array $section) use ($moved, &$first) {
            foreach ($section['schema'] as $key => $component) {
                // What a customer sees first on the store's card: a new store is not created without them, so a
                // step with nothing typed no longer counts as complete. (Editing later keeps them optional.)
                if ($component instanceof Field && in_array($component->getName(), ['summary_ar', 'logo'], true)) {
                    $component->required();
                }
                if ($component instanceof Field && in_array($component->getName(), $moved, true)) {
                    $first[$component->getName()] = $component;
                    unset($section['schema'][$key]);
                }
            }
            $section['schema'] = array_values($section['schema']);

            return $section;
        });

        $steps = [
            Step::make(__('provider.venues.business_step.title'))
                ->icon('heroicon-o-building-storefront')
                ->columns(2)
                ->schema([
                    $first['name_ar']->label(__('provider.fields.business_name_ar'))->placeholder(__('provider.venues.business_step.name_hint')),
                    $first['name_en']->label(__('provider.fields.business_name_en')),
                    TextInput::make('legal_name')->label(__('provider.fields.legal_name'))->maxLength(200)
                        ->default($provider?->legal_name)->placeholder(__('provider.venues.business_step.optional')),
                    SaudiInput::digits('vat_number', 15)->label(__('provider.fields.vat_number'))->rule(new VatNumber)
                        ->default($provider?->vat_number)->placeholder(__('provider.venues.business_step.vat_hint')),
                    $first['phone'],
                    // Asked only of a business that has none yet (an account the Farah team added): sign-up asks for it.
                    ...(blank($provider?->cr_number) ? [SaudiInput::digits('cr_number', 10)->label(__('provider.fields.cr_number'))->required()
                        ->rule(new CommercialRegister($provider?->id))] : []),
                ]),
            // Where the money goes, with the bank's IBAN certificate: part of this first step of the account.
            ...($provider && ! BankFields::locked() ? [Step::make(__('provider.profile.bank'))->icon('heroicon-o-building-library')->columns(2)
                ->schema(BankFields::schema($provider))] : []),
            // Short titles and no second line, so the steps fit in one row.
            ...$sections->map(fn (array $section, string $key) => Step::make($section['label'])
                ->icon($section['icon'])
                ->columns($section['columns'])
                ->schema($section['schema'])
                // A store closed all week cannot take a booking: the hours step is passed with one open day at least.
                ->afterValidation(function () use ($key): void {
                    if ($key === 'hours' && collect((array) ($this->data['hours'] ?? []))->every(fn ($day) => (bool) ($day['is_closed'] ?? false))) {
                        Notification::make()->danger()->title(__('api.venues.no_hours'))->send();
                        throw new Halt;
                    }
                }))->values()->all(),
        ];

        // Last step: what was entered, read once more before the store is created, as a card of label/value pairs.
        $empty = __('provider.venues.final_review.empty');
        $entry = fn (string $key, string $label, \Closure $value) => TextEntry::make('review_'.$key)->label($label)
            ->state(fn (Get $get) => filled($v = $value($get)) ? $v : $empty)
            ->weight('medium')
            ->color(fn (Get $get) => filled($value($get)) ? null : 'gray');
        $steps[] = Step::make(__('provider.venues.final_review.title'))
            ->icon('heroicon-o-clipboard-document-check')
            ->schema([
                Section::make(__('provider.venues.business_step.title'))->icon('heroicon-o-building-storefront')->compact()->columns(3)->schema([
                    $entry('name_ar', __('provider.fields.business_name_ar'), fn (Get $get) => $get('name_ar')),
                    $entry('name_en', __('provider.fields.business_name_en'), fn (Get $get) => $get('name_en')),
                    $entry('phone', __('store.venue.phone'), fn (Get $get) => $get('phone')),
                    $entry('summary', __('provider.fields.summary_ar'), fn (Get $get) => $get('summary_ar'))->columnSpanFull(),
                ]),
                Section::make(__('provider.tabs.location'))->icon('heroicon-o-map-pin')->compact()->columns(3)->schema([
                    $entry('city', __('provider.fields.city'), fn (Get $get) => City::find($get('city_id'))?->tr('name')),
                    $entry('address', __('provider.fields.address'), fn (Get $get) => $get('address')),
                    $entry('address_en', __('provider.fields.address_en'), fn (Get $get) => $get('address_en')),
                    $entry('point', __('provider.venues.final_review.point'), fn (Get $get) => filled($get('lat')) && filled($get('lng')) ? __('provider.venues.final_review.point_set') : null)
                        ->badge()->color(fn (Get $get) => filled($get('lat')) && filled($get('lng')) ? 'success' : 'danger'),
                ]),
                Text::make(__('provider.venues.final_review.next'))->color('gray'),
            ]);

        return $steps;
    }

    /** A refresh stays on the step the owner was on. */
    public function getWizardComponent(): Component
    {
        /** @var Wizard $wizard */
        $wizard = $this->wizardComponent();

        return $wizard->persistStepInQueryString();
    }

    protected function fillForm(): void
    {
        parent::fillForm();
        $this->restoreDraft();
        // The logo already on the business shows in its box.
        $this->data['logo'] ??= array_filter([ProviderAccess::provider()?->logo]);
    }

    protected function draftExcept(): array
    {
        return ['logo', BankFields::CERTIFICATE];
    }

    public function getFooter(): ?View
    {
        return view('filament.keep-draft');
    }

    protected function handleRecordCreation(array $data): Model
    {
        $hours = VenueResource::hoursRows((array) ($data['hours'] ?? []));
        unset($data['hours']);
        VenueForm::saveLogo($data);

        // The official details from the first step belong to the business; the name is the store's name too.
        $business = ['legal_name' => $data['legal_name'] ?? null, 'vat_number' => $data['vat_number'] ?? null];
        $crNumber = $data['cr_number'] ?? null;
        $bank = Arr::only($data, ['bank_name', 'account_holder', 'iban', BankFields::CERTIFICATE]);
        unset($data['legal_name'], $data['vat_number'], $data['cr_number'], $data['bank_name'], $data['account_holder'], $data['iban'], $data[BankFields::CERTIFICATE]);
        $provider = ProviderAccess::provider();
        if ($provider && $bank !== []) {
            BankFields::save($provider, $bank);
        }
        // What sign-up would have asked for and this business still lacks: its register number, and its city
        // (the store's city). Never replaces a value that is already there.
        if ($provider) {
            $provider->update(array_filter([
                'cr_number' => blank($provider->cr_number) ? $crNumber : null,
                'city_id' => blank($provider->city_id) ? ($data['city_id'] ?? null) : null,
                'phone' => blank($provider->phone) ? ($data['phone'] ?? null) : null,
            ]));
        }
        if ($provider && ! $provider->venues()->exists()) {
            $provider->update($business + ['name_ar' => $data['name_ar'], 'name_en' => $data['name_en'] ?? null]);
        }

        return VenueResource::runService(fn () => app(VenueService::class)->create(ProviderAccess::provider(), $data, $hours));
    }

    protected function afterCreate(): void
    {
        $this->forgetDraft();
    }

    /**
     * One store per provider: once this page has created it, "add" is closed. A request still on its way from the
     * same page (a second click on "create", the redirect racing a blur) must not end on a 403 screen.
     */
    protected function authorizeAccess(): void
    {
        abort_unless($this->record !== null || static::getResource()::canCreate(), 403);
    }

    public function create(bool $another = false): void
    {
        if ($this->record !== null) {
            $this->redirect($this->getRedirectUrl(), navigate: FilamentView::hasSpaMode($this->getRedirectUrl()));

            return;
        }

        parent::create($another);
    }

    /** Leaving a field after the store exists sends nothing more (it would only re-save the draft). */
    public function updatedData(): void
    {
        if ($this->record === null) {
            $this->saveDraft();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('provider.venues.created');
    }

    protected function getRedirectUrl(): string
    {
        // The next thing to do is add an activity: land on that tab.
        return VenueResource::getUrl('view', ['record' => $this->getRecord(), 'relation' => '0']);
    }
}
