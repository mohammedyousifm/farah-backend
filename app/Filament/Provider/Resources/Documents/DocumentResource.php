<?php

namespace App\Filament\Provider\Resources\Documents;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Concerns\ProviderResource;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Resources\Documents\Pages\ManageDocuments;
use App\Filament\Provider\Support\ProviderAccess;
use App\Models\ProviderDocument;
use App\Models\ProviderDocumentRequest;
use App\Services\ProviderService;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Verification documents (same rules as the provider API DocumentController); the page is a plain list (ManageDocuments). */
class DocumentResource extends Resource
{
    use ProviderResource;

    protected static ?string $model = ProviderDocument::class;

    protected static ?string $tenantRelationshipName = 'documents';

    protected static string $area = 'documents';

    protected static ?string $viewPermission = 'profile.manage';

    protected static ?string $managePermission = 'profile.manage';

    protected static string $langKey = 'documents';

    protected static ?string $slug = 'documents';

    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Account;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $provider = ProviderAccess::provider();
        // Rejected or expired documents, plus what the platform asked for and has not received. A refused or
        // expired document that already has an approved one of the same type needs nothing more (PRV1-18).
        $approvedTypes = $provider ? $provider->documents()->where('status', DocumentStatus::Approved)->pluck('type')->map(fn ($t) => $t instanceof \BackedEnum ? $t->value : $t)->unique()->all() : [];
        $count = $provider ? $provider->documents()->whereIn('status', [DocumentStatus::Rejected, DocumentStatus::Expired])
            ->when($approvedTypes !== [], fn ($q) => $q->whereNotIn('type', $approvedTypes))->count()
            + $provider->documentRequests()->open()->count() : 0;

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /** Create a document, or replace $old (rejected / expired / pending / approved-but-expiring). */
    public static function store(array $data, ?ProviderDocument $old = null): ProviderDocument
    {
        $provider = ProviderAccess::provider();

        if ($old && $old->status === DocumentStatus::Approved && ! ($old->expires_at && $old->isExpiringSoon())) {
            Storage::disk(ProviderDocument::DISK)->delete($data['file_path']);
            throw new BusinessException(__('api.providers.document_locked'), 'document_locked');
        }

        $document = DB::transaction(function () use ($provider, $data, $old) {
            if ($old) {
                if ($old->file_path && ! str_starts_with($old->file_path, 'demo/')) {
                    Storage::disk(ProviderDocument::DISK)->delete($old->file_path);
                }
                $old->delete();
            }

            return $provider->documents()->create([
                'type' => $data['type'],
                'title' => $data['title'] ?? null,
                // An IBAN certificate is for the IBAN the business has at this moment.
                'number' => $data['type'] === DocumentType::IbanLetter->value ? $provider->fresh()->iban : ($data['number'] ?? null),
                'sector_id' => $data['sector_id'] ?? null,
                'file_path' => $data['file_path'],
                'status' => DocumentStatus::Pending,
            ]);
        });
        app(ProviderService::class)->documentUploaded($document);

        return $document;
    }

    /** Removes a document that is not approved, with its file; a request it answered is open again. */
    public static function remove(ProviderDocument $document): void
    {
        abort_unless($document->provider_id === ProviderAccess::provider()?->id && $document->status !== DocumentStatus::Approved, 403);
        ProviderDocumentRequest::where('document_id', $document->id)->update(['document_id' => null, 'fulfilled_at' => null]);
        if ($document->file_path && ! str_starts_with($document->file_path, 'demo/')) {
            Storage::disk(ProviderDocument::DISK)->delete($document->file_path);
        }
        $document->delete();
    }

    public static function getPages(): array
    {
        return ['index' => ManageDocuments::route('/')];
    }
}
