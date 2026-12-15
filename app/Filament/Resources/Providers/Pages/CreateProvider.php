<?php

namespace App\Filament\Resources\Providers\Pages;

use App\Enums\UserType;
use App\Filament\Resources\Providers\ProviderResource;
use App\Models\User;
use App\Services\ProviderService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** Admin registers a provider on behalf of an existing user (same path as the API). */
class CreateProvider extends CreateRecord
{
    protected static string $resource = ProviderResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        // Only a non-admin account that owns nothing yet: the picker's search already says so, the save enforces it.
        $owner = User::where('type', '!=', UserType::Admin->value)->whereDoesntHave('ownedProvider')->findOrFail($data['owner_id']);
        unset($data['owner_id']);

        return app(ProviderService::class)->register($owner, $data);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
