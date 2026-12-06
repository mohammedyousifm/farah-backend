<?php

namespace App\Filament\Provider\Resources\Documents\Pages;

use App\Enums\DocumentStatus;
use App\Enums\ProviderStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Provider\Widgets\OnboardingWidget;
use App\Models\Provider;
use App\Models\ProviderDocument;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

/**
 * The store's documents as a plain list: one row per document the platform needs (the types chosen in the
 * admin settings, a licence for each activity type that requires one, and whatever was asked for during
 * review), each with a single "attach" button that opens the device's file chooser. Nothing to pick, no form:
 * the row already says which document it is.
 */
class ManageDocuments extends Page
{
    use WithFileUploads;

    protected static string $resource = DocumentResource::class;

    protected string $view = 'filament.provider.documents';

    /** The file chosen for a row, by the row's key (see OnboardingWidget::documentSlots). */
    public array $uploads = [];

    public function mount(): void
    {
        abort_unless(DocumentResource::canViewAny(), 403);
    }

    public function getTitle(): string
    {
        return DocumentResource::getPluralModelLabel();
    }

    /** One page only: a trail that repeats the title says nothing. */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    /** A file was chosen for one row: checked, kept on the private disk and sent for review at once. */
    public function updatedUploads(mixed $file, string $key): void
    {
        abort_unless(DocumentResource::canManage(), 403);
        $provider = ProviderAccess::provider();
        $slot = collect(OnboardingWidget::documentSlots($provider))->firstWhere('key', $key);
        if (! $slot || ! $slot['can_attach']) {
            unset($this->uploads[$key]);

            return;
        }

        try {
            $this->validate(
                ["uploads.{$key}" => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240']],
                [
                    "uploads.{$key}.mimetypes" => __('store.validation.file_type', ['types' => 'PDF, JPG, PNG']),
                    "uploads.{$key}.file" => __('store.validation.file_type', ['types' => 'PDF, JPG, PNG']),
                ],
                ["uploads.{$key}" => $slot['label']],
            );
        } catch (ValidationException $e) {
            unset($this->uploads[$key]);

            throw $e;
        }

        $path = $file->store("providers/{$provider->id}/documents", ProviderDocument::DISK);
        unset($this->uploads[$key]);

        try {
            DocumentResource::store(['type' => $slot['type'], 'sector_id' => $slot['sector_id'], 'file_path' => $path], $slot['doc']);
            Notification::make()->success()->title(__('provider.documents.uploaded'))->send();
        } catch (BusinessException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    /** A document attached by mistake, or a refused one: removed by the owner. Approved ones stay. */
    public function remove(int $id): void
    {
        abort_unless(DocumentResource::canManage(), 403);
        $provider = ProviderAccess::provider();
        $document = $provider->documents()->whereKey($id)->where('status', '!=', DocumentStatus::Approved)->first();
        // The request is with the Farah team: a document under review stays in it (it can be replaced, and a
        // refused one can still be removed).
        if ($document && $document->status === DocumentStatus::Pending && static::underReview($provider)) {
            Notification::make()->warning()->title(__('provider.documents.locked_in_review'))->send();

            return;
        }
        if ($document) {
            DocumentResource::remove($document);
            Notification::make()->success()->title(__('store.documents.deleted'))->send();
        }
    }

    /** Sent for approval and not decided yet. */
    public static function underReview(?Provider $provider): bool
    {
        return $provider !== null && $provider->status === ProviderStatus::Pending && ! $provider->isDraft();
    }

    protected function getViewData(): array
    {
        $provider = ProviderAccess::provider();
        $slots = OnboardingWidget::documentSlots($provider);
        $shown = collect($slots)->pluck('doc.id')->filter()->all();

        return [
            'rows' => $slots,
            // Documents attached earlier that no row asks for any more: still listed, so nothing disappears.
            'others' => $provider->documents()->with('sector')->whereNotIn('id', $shown)->latest('id')->get(),
            'canManage' => DocumentResource::canManage(),
            'underReview' => static::underReview($provider),
            'draft' => (bool) $provider?->isDraft(),
        ];
    }
}
