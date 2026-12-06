<?php

namespace App\Filament\Provider\Resources\Venues\Pages;

use App\Enums\VenueStatus;
use App\Filament\Provider\Resources\Venues\Schemas\VenueForm;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Services\VenueService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Edit through VenueService: a published / rejected venue goes back to review after saving. */
class EditVenue extends EditRecord
{
    protected static string $resource = VenueResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), VenueResource::hoursAction(), VenueResource::submitAction(), DeleteAction::make()];
    }

    /** What the save did (VenueService::$outcome), for the success message. */
    private string $outcome = 'saved';

    public function getSubheading(): ?string
    {
        return match ($this->getRecord()->status) {
            // A live store stays live while it is edited; only identity changes are shown to the admins afterwards.
            VenueStatus::Published => __('store.venue.edit_published_hint'),
            VenueStatus::Rejected => __('store.venue.edit_rejected_hint'),
            default => null,
        };
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // The logo is kept on the business and edited with the store, where customers see it.
        $data['logo'] = ProviderAccess::provider()?->logo;

        return parent::mutateFormDataBeforeFill($data);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $oldCover = $record->cover_image;
        VenueForm::saveLogo($data);
        $service = app(VenueService::class);

        $venue = VenueResource::runService(fn () => $service->update($record, $data));
        $this->outcome = $service->outcome;

        if ($oldCover && $oldCover !== $venue->cover_image && ! str_starts_with($oldCover, 'demo/')) {
            Storage::disk('public')->delete($oldCover);
        }

        return $venue;
    }

    /** The message says what happened: saved and live, saved and shown to the admins, or sent back to review. */
    protected function getSavedNotificationTitle(): ?string
    {
        // "Still live" is only true for a published store; a draft or a store under review is simply saved.
        $live = $this->getRecord()->status === VenueStatus::Published;

        return __('store.venue.saved.'.($this->outcome === 'saved' && ! $live ? 'saved_draft' : $this->outcome));
    }

    protected function getRedirectUrl(): string
    {
        return VenueResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
