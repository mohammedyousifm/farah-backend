<?php

namespace App\Filament\Provider\Resources\Documents\Pages;

use App\Exceptions\BusinessException;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Filament\Provider\Support\ProviderAccess;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use App\Filament\Provider\Widgets\OnboardingWidget;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Exceptions\Halt;

class ManageDocuments extends ManageRecords
{
    protected static string $resource = DocumentResource::class;

    /** What the platform asked for (and is still waiting on), or that nothing is needed right now. */
    public function getSubheading(): ?string
    {
        $provider = ProviderAccess::provider();
        $open = $provider?->documentRequests()->open()->get() ?? collect();
        // The documents every store must upload (commercial register, licences) that are not uploaded yet or
        // were refused: the same list the home page shows, so the two pages never contradict each other.
        $required = $provider ? collect(OnboardingWidget::requiredDocuments($provider))->whereIn('state', ['todo', 'problem'])->pluck('label') : collect();
        $needed = $required->merge($open->map->label())->unique()->values();

        return $needed->isEmpty()
            ? __('provider.documents.optional_hint')
            : __('store.documents.required_hint', ['types' => $needed->implode('، ')]);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('provider.documents.upload'))->icon('heroicon-o-arrow-up-tray')
                // Opens on the type that was asked for, when something was.
                ->fillForm(fn () => ['type' => ProviderAccess::provider()?->documentRequests()->open()->oldest('id')->value('type')])
                ->successNotificationTitle(__('provider.documents.uploaded'))
                ->using(function (array $data) {
                    try {
                        return DocumentResource::store($data);
                    } catch (BusinessException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        throw new Halt;
                    }
                }),
        ];
    }
}
