<?php

namespace App\Filament\Provider\Pages;

use App\Enums\ProviderStatus;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\SaudiInput;
use App\Models\Bank;
use App\Models\Provider;
use App\Rules\ArabicText;
use App\Rules\VatNumber;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/**
 * The business as a legal entity (tenant profile page): official names, register and tax numbers, how the
 * Farah team reaches it, and the bank account. Everything customers see belongs to the store page.
 */
class EditProviderProfile extends EditTenantProfile
{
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
        return $schema->disabled(fn () => $this->readOnly())->components([
            // Where the account stands, and what that means for the owner, before any field.
            Section::make(__('provider.profile.status_title'))->compact()->schema([
                Text::make(fn () => $provider->status?->getLabel().' — '.__('provider.profile.status_text.'.($provider->status === ProviderStatus::Pending && ! $provider->isDraft() ? 'sent' : $provider->status?->value)))->weight('medium'),
                Text::make(fn () => __('provider.profile.registered_at', ['date' => $provider->created_at?->translatedFormat('j F Y')]).' · '.__('provider.fields.cr_number').': '.($provider->cr_number ?? '-').' ('.__('provider.profile.cr_locked').')')->color('gray'),
            ]),
            Section::make(__('provider.profile.legal'))->description(__('provider.profile.legal_hint'))->columns(2)->schema([
                TextInput::make('name_ar')->label(__('provider.fields.business_name_ar'))->required()->maxLength(150)->rule(new ArabicText)->helperText(__('provider.profile.hints.name_ar')),
                TextInput::make('name_en')->label(__('provider.fields.business_name_en'))->maxLength(150)->helperText(__('provider.profile.hints.name_en')),
                TextInput::make('legal_name')->label(__('provider.fields.legal_name'))->maxLength(200)->helperText(__('provider.profile.hints.legal_name')),
                // Arabic digits are read as 0-9 (PRV1-06); 15 digits starting with 3.
                SaudiInput::digits('vat_number', 15)->label(__('provider.fields.vat_number'))->rule(new VatNumber)->helperText(__('provider.profile.hints.vat_number')),
            ]),
            Section::make(__('provider.profile.contact'))->description(__('provider.profile.contact_hint'))->columns(3)->schema([
                SaudiInput::mobile()->label(__('provider.fields.business_phone')),
                TextInput::make('email')->label(__('provider.fields.business_email'))->email()->maxLength(120),
                TextInput::make('website')->label(__('provider.fields.website'))->url()->rule('url:http,https')->maxLength(200)
                    ->placeholder('https://')->extraInputAttributes(['dir' => 'ltr']),
            ]),
            Section::make(__('provider.profile.bank'))->description(__('provider.profile.bank_hint'))->columns(3)->schema([
                // Picked from the banks the admin keeps (active ones), not typed.
                Select::make('bank_name')->label(__('provider.fields.bank_name'))->searchable()
                    ->options(fn () => Bank::options($provider->bank_name))->placeholder(__('provider.profile.bank_placeholder')),
                TextInput::make('account_holder')->label(__('provider.fields.account_holder'))->maxLength(150),
                SaudiInput::iban()->label(__('provider.fields.iban')),
            ]),
        ]);
    }

    protected function getFormActions(): array
    {
        return $this->readOnly() ? [] : parent::getFormActions();
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_if($this->readOnly(), 403);

        $allowed = ['name_ar', 'name_en', 'legal_name', 'vat_number', 'phone', 'email', 'website', 'bank_name', 'account_holder', 'iban'];
        $record->update(array_intersect_key($data, array_flip($allowed)));

        return $record;
    }
}
