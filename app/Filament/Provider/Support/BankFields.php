<?php

namespace App\Filament\Provider\Support;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Filament\Support\SaudiInput;
use App\Models\Bank;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Support\AdminEntry;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/**
 * Where the provider's money goes: the bank, the account holder, the IBAN and the bank's IBAN certificate.
 * Part of the first step ("business and store details"): asked when the store is added, and on the business
 * details page for a store added before this was required. Without all four the step is not complete.
 */
class BankFields
{
    public const CERTIFICATE = 'iban_certificate';

    /** An admin working inside the dashboard changes the bank only if they could in the admin panel. */
    public static function locked(): bool
    {
        $admin = AdminEntry::admin();

        return $admin !== null && ! $admin->can('settlements.manage');
    }

    /** The certificate on file (a refused one does not count: it has to be attached again). */
    public static function certificate(Provider $provider): ?ProviderDocument
    {
        return $provider->documents()->where('type', DocumentType::IbanLetter)->latest('id')->first();
    }

    public static function hasCertificate(Provider $provider): bool
    {
        $document = static::certificate($provider);

        return $document !== null && $document->status !== DocumentStatus::Rejected;
    }

    /** What is still missing, as labels (empty when the bank part is complete). */
    public static function missing(Provider $provider): array
    {
        return array_values(array_filter([
            blank($provider->bank_name) ? __('provider.fields.bank_name') : null,
            blank($provider->account_holder) ? __('provider.fields.account_holder') : null,
            blank($provider->iban) ? __('provider.fields.iban') : null,
            static::hasCertificate($provider) ? null : DocumentType::IbanLetter->getLabel(),
        ]));
    }

    /** @return array<int, Component> */
    public static function schema(Provider $provider): array
    {
        return [
            // Picked from the banks the admin keeps (active ones), not typed.
            Select::make('bank_name')->label(__('provider.fields.bank_name'))->searchable()->required()
                ->options(fn () => Bank::options($provider->bank_name))->placeholder(__('provider.profile.bank_placeholder'))
                ->default($provider->bank_name),
            TextInput::make('account_holder')->label(__('provider.fields.account_holder'))->required()->maxLength(150)
                ->default($provider->account_holder),
            SaudiInput::iban()->label(__('provider.fields.iban'))->required()->default($provider->iban)
                ->helperText(__('provider.profile.bank_hint')),
            // A private paper: kept on the private disk with the other documents, never on the public one.
            FileUpload::make(self::CERTIFICATE)->label(DocumentType::IbanLetter->getLabel())
                ->disk(ProviderDocument::DISK)->directory("providers/{$provider->id}/documents")->visibility('private')
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(10240)
                ->required(fn () => ! static::hasCertificate($provider))
                ->helperText(fn () => static::hasCertificate($provider) ? __('provider.profile.certificate_on_file') : __('provider.profile.certificate_hint')),
        ];
    }

    /** Saves the bank details on the business and files a newly attached certificate with its documents. */
    public static function save(Provider $provider, array $data): void
    {
        if (static::locked()) {
            return;
        }

        $provider->update(array_filter([
            'bank_name' => $data['bank_name'] ?? null,
            'account_holder' => $data['account_holder'] ?? null,
            'iban' => $data['iban'] ?? null,
        ], fn ($value) => filled($value)));

        $path = $data[self::CERTIFICATE] ?? null;
        $path = is_array($path) ? (array_values($path)[0] ?? null) : $path;

        if (filled($path)) {
            DocumentResource::store(['type' => DocumentType::IbanLetter->value, 'file_path' => $path], static::certificate($provider));
        }
    }
}
