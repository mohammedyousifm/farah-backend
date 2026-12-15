<?php

namespace App\Filament\Resources\AppVersions\Pages;

use App\Filament\Resources\AppVersions\AppVersionResource;
use Filament\Resources\Pages\ManageRecords;

/** Two fixed rows (android, ios): they are edited, never added or deleted. */
class ManageAppVersions extends ManageRecords
{
    protected static string $resource = AppVersionResource::class;

    public function getSubheading(): ?string
    {
        return __('admin.app_versions.intro');
    }
}
