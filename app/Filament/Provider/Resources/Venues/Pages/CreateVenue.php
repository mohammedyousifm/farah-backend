<?php

namespace App\Filament\Provider\Resources\Venues\Pages;

use App\Filament\Provider\Resources\Venues\Schemas\VenueForm;
use App\Filament\Concerns\KeepsDraft;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\SaudiInput;
use App\Models\City;
use App\Rules\VatNumber;
use App\Services\VenueService;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Facades\FilamentView;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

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
                ->description(__('provider.venues.business_step.description'))
                ->icon('heroicon-o-building-storefront')
                ->columns(2)
                ->schema([
                    $first['name_ar']->label(__('provider.fields.business_name_ar'))->helperText(__('provider.venues.business_step.name_hint')),
                    $first['name_en']->label(__('provider.fields.business_name_en')),
                    TextInput::make('legal_name')->label(__('provider.fields.legal_name'))->maxLength(200)
                        ->default($provider?->legal_name)->helperText(__('provider.profile.hints.legal_name')),
                    SaudiInput::digits('vat_number', 15)->label(__('provider.fields.vat_number'))->rule(new VatNumber)
                        ->default($provider?->vat_number)->helperText(__('provider.profile.hints.vat_number')),
                    $first['phone'],
                ]),
            ...$sections->map(fn (array $section) => Step::make($section['label'])
                ->description($section['description'])
                ->icon($section['icon'])
                ->columns($section['columns'])
                ->schema($section['schema']))->values()->all(),
        ];

        // Last step: what was entered, read once more before the store is created, and what comes after.
        $line = fn (string $label, \Closure $value) => Text::make(fn (Get $get) => $label.': '.(filled($v = $value($get)) ? $v : __('provider.venues.final_review.empty')));
        $steps[] = Step::make(__('provider.venues.final_review.title'))
            ->description(__('provider.venues.final_review.description'))
            ->icon('heroicon-o-clipboard-document-check')
            ->schema([
                $line(__('provider.fields.store_name_ar'), fn (Get $get) => $get('name_ar')),
                $line(__('provider.fields.store_name_en'), fn (Get $get) => $get('name_en')),
                $line(__('provider.fields.summary_ar'), fn (Get $get) => $get('summary_ar')),
                $line(__('provider.fields.city'), fn (Get $get) => City::find($get('city_id'))?->tr('name')),
                $line(__('provider.fields.address'), fn (Get $get) => $get('address')),
                $line(__('store.venue.phone'), fn (Get $get) => $get('phone')),
                $line(__('provider.venues.final_review.point'), fn (Get $get) => filled($get('lat')) && filled($get('lng')) ? __('provider.venues.final_review.point_set') : null),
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
        return ['cover_image', 'logo'];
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
        unset($data['legal_name'], $data['vat_number']);
        $provider = ProviderAccess::provider();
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
