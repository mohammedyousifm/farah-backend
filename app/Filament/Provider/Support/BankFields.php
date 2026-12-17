<?php

namespace App\Filament\Provider\Support;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Filament\Support\SaudiInput;
use App\Models\Bank;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Services\ProviderService;
use App\Support\AdminEntry;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Validation\ValidationException;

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

    /** The certificate on file for the IBAN of now (a refused one does not count: it has to be attached again). */
    public static function certificate(Provider $provider): ?ProviderDocument
    {
        return ProviderService::ibanCertificates($provider)->latest('id')->first();
    }

    public static function hasCertificate(Provider $provider): bool
    {
        $document = static::certificate($provider);

        return $document !== null && $document->status !== DocumentStatus::Rejected;
    }

    /** An approved certificate is not replaced from here (the same rule as the documents page). */
    public static function certificateLocked(Provider $provider): bool
    {
        $document = static::certificate($provider);

        return $document?->status === DocumentStatus::Approved && ! $document->isExpiringSoon();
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

    /** The IBAN typed in the form is another one than the business has: it comes with a certificate of its own. */
    private static function changing(Provider $provider, Get $get): bool
    {
        return filled($provider->iban) && ProviderService::ibanNeedsCertificate($provider, $get('iban'));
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
                // Asked again as soon as the field is left, so the box for the new certificate opens at once.
                ->live(onBlur: true)
                ->helperText(fn (Get $get) => __(static::changing($provider, $get) ? 'provider.profile.iban_changed' : 'provider.profile.bank_hint')),
            Group::make([
                // The certificate on file shows here with its state; the box under it only adds or replaces one.
                View::make('filament.provider.iban-certificate')
                    ->visible(fn (Get $get) => ! static::changing($provider, $get) && static::certificate($provider) !== null)
                    ->viewData(fn () => ['document' => static::certificate($provider), 'locked' => static::certificateLocked($provider)]),
                // A private paper: kept on the private disk with the other documents, never on the public one.
                FileUpload::make(self::CERTIFICATE)
                    ->label(fn (Get $get) => match (true) {
                        static::changing($provider, $get) => __('provider.profile.new_certificate'),
                        static::certificate($provider) !== null => __('provider.documents.replace'),
                        default => DocumentType::IbanLetter->getLabel(),
                    })
                    ->visible(fn (Get $get) => static::changing($provider, $get) || ! static::certificateLocked($provider))
                    ->disk(ProviderDocument::DISK)->directory("providers/{$provider->id}/documents")->visibility('private')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(10240)
                    ->required(fn (Get $get) => static::changing($provider, $get) || ! static::hasCertificate($provider))
                    ->validationMessages(['required' => fn (Get $get) => static::changing($provider, $get) ? __('api.providers.iban_certificate_required') : null])
                    ->helperText(__('provider.profile.certificate_hint')),
            ]),
        ];
    }

    /** Saves the bank details on the business and files a newly attached certificate with its documents. */
    public static function save(Provider $provider, array $data): void
    {
        if (static::locked()) {
            return;
        }

        $path = $data[self::CERTIFICATE] ?? null;
        $path = is_array($path) ? (array_values($path)[0] ?? null) : $path;
        $current = static::certificate($provider);
        $attached = filled($path) && $path !== $current?->file_path;
        $changed = filled($provider->iban) && ProviderService::ibanNeedsCertificate($provider, $data['iban'] ?? null);

        // Whatever the page showed: money never goes to another account on the paper of the old one.
        if ($changed && ! $attached) {
            throw ValidationException::withMessages(['data.'.self::CERTIFICATE => __('api.providers.iban_certificate_required')]);
        }

        if ($changed) {
            ProviderService::closeIbanCertificates($provider);
        }
        $provider->update(array_filter([
            'bank_name' => $data['bank_name'] ?? null,
            'account_holder' => $data['account_holder'] ?? null,
            'iban' => $data['iban'] ?? null,
        ], fn ($value) => filled($value)));

        // Saving again before the page is reloaded sends the same file: filing it twice would delete it.
        if ($attached) {
            // The approved certificate of the old IBAN stays on file, for whoever reviews the new one.
            $replaced = $changed && $current?->status === DocumentStatus::Approved ? null : $current;
            DocumentResource::store(['type' => DocumentType::IbanLetter->value, 'file_path' => $path], $replaced);
        }
    }
}
