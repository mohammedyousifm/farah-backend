<?php

namespace App\Filament\Provider\Resources\Venues\Pages;

use App\Filament\Provider\Resources\Venues\Schemas\VenueForm;
use App\Filament\Concerns\KeepsDraft;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Models\City;
use App\Services\VenueService;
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
        $steps = collect(VenueResource::formSections())->map(fn (array $section) => Step::make($section['label'])
            ->description($section['description'])
            ->icon($section['icon'])
            ->columns($section['columns'])
            ->schema($section['schema']))->values()->all();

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
