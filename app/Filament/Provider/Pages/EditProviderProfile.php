<?php

namespace App\Filament\Provider\Pages;

use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\BankFields;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Filament\Support\SaudiInput;
use App\Models\City;
use App\Models\Provider;
use App\Rules\ArabicText;
use App\Rules\CommercialRegister;
use App\Rules\VatNumber;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/**
 * The business as a legal entity (tenant profile page): official names, register and tax numbers, how the
 * Farah team reaches it, and the bank account. Everything customers see belongs to the store page.
 */
class EditProviderProfile extends EditTenantProfile
{
    /** The save button stays in sight while the page scrolls. */
    public static bool $formActionsAreSticky = true;

    public static function getLabel(): string
    {
        return __('provider.profile.title');
    }

    public static function canView(Model $tenant): bool
    {
        return ProviderAccess::canView('profile', 'profile.manage');
    }

    public function getSubheading(): ?string
    {
        return __('provider.profile.subheading');
    }

    public function mount(): void
    {
        $this->tenant = Filament::getTenant();

        abort_unless(static::canView($this->tenant), 403);

        $this->fillForm();
    }

    public function hydrate(): void
    {
        abort_unless(static::canView($this->tenant), 403);
    }

    private function readOnly(): bool
    {
        return ! ProviderAccess::canManage('profile', 'profile.manage');
    }

    public function form(Schema $schema): Schema
    {
        /** @var Provider $provider */
        $provider = $this->tenant;

        // The business as a legal entity, seen by the Farah team only. What customers see (store name, logo,
        // pictures, description, location) is on the store page, so nothing is typed twice.
        // Everything on one page, a card per group: nothing to look for behind a tab, and a field that
        // stops the save is always in sight.
        return $schema->disabled(fn () => $this->readOnly())->components([
            View::make('filament.provider.profile-header')->columnSpanFull()->viewData(fn () => [
                'provider' => $provider->loadMissing('city'),
                'missing' => BankFields::missing($provider),
                'storeUrl' => VenueResource::canViewAny() ? VenueResource::getNavigationUrl() : null,
            ]),
            Section::make(__('provider.profile.legal'))->icon('heroicon-o-identification')->columns(2)->columnSpanFull()->schema([
                TextInput::make('name_ar')->label(__('provider.fields.business_name_ar'))->required()->maxLength(150)->rule(new ArabicText),
                TextInput::make('name_en')->label(__('provider.fields.business_name_en'))->maxLength(150)->extraInputAttributes(['dir' => 'ltr']),
                // Typed once: an account made without it (added by the Farah team) fills it here; after that
                // only support changes it, since the documents were checked against it.
                SaudiInput::digits('cr_number', 10)->label(__('provider.fields.cr_number'))
                    ->required(fn () => blank($provider->cr_number))
                    ->disabled(fn () => filled($provider->cr_number))
                    ->rule(new CommercialRegister($provider->id), fn () => blank($provider->cr_number))
                    ->suffixIcon(fn () => filled($provider->cr_number) ? 'heroicon-m-lock-closed' : null)
                    ->helperText(fn () => filled($provider->cr_number) ? __('provider.profile.cr_locked') : null),
                // Arabic digits are read as 0-9 (PRV1-06); 15 digits starting with 3.
                SaudiInput::digits('vat_number', 15)->label(__('provider.fields.vat_number'))->rule(new VatNumber)->helperText(__('provider.profile.hints.vat_number')),
                TextInput::make('legal_name')->label(__('provider.fields.legal_name'))->maxLength(200)->helperText(__('provider.profile.hints.legal_name')),
                Select::make('city_id')->label(__('provider.fields.city'))->required()->searchable()
                    ->options(fn () => City::where('is_active', true)->orWhere('id', $provider->city_id)->orderBy('sort_order')->pluck(Fmt::col('name'), 'id')),
            ]),
            Section::make(__('provider.profile.contact'))->icon('heroicon-o-phone')->columns(3)->columnSpanFull()->schema([
                SaudiInput::mobile()->label(__('provider.fields.business_phone')),
                TextInput::make('email')->label(__('provider.fields.business_email'))->email()->maxLength(120)->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('website')->label(__('provider.fields.website'))->url()->rule('url:http,https')->maxLength(200)
                    ->placeholder('https://')->extraInputAttributes(['dir' => 'ltr']),
            ]),
            // Where payouts go, with the bank's IBAN certificate (BankFields): an admin working inside this
            // dashboard changes it only if they could in the admin panel.
            Section::make(__('provider.profile.bank'))->icon('heroicon-o-building-library')->description(__('provider.profile.bank_use'))
                ->columns(2)->columnSpanFull()->disabled(fn () => BankFields::locked())
                ->schema(array_map(
                    fn ($field) => $field instanceof Field && in_array($field->getName(), ['iban', BankFields::CERTIFICATE], true) ? $field->columnSpanFull() : $field,
                    BankFields::schema($provider),
                )),
        ]);
    }

    protected function getFormActions(): array
    {
        return $this->readOnly() ? [] : parent::getFormActions();
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_if($this->readOnly(), 403);

        $allowed = ['name_ar', 'name_en', 'legal_name', 'vat_number', 'city_id', 'phone', 'email', 'website', 'bank_name', 'account_holder', 'iban'];
        // The register number is taken only while the business has none (a disabled field is not sent at all).
        if (blank($record->cr_number) && filled($data['cr_number'] ?? null)) {
            $allowed[] = 'cr_number';
        }
        $record->update(array_intersect_key($data, array_flip(array_diff($allowed, ['bank_name', 'account_holder', 'iban']))));
        BankFields::save($record, $data);

        return $record;
    }
}
