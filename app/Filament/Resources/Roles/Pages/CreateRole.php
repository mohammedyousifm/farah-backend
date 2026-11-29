<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use App\Models\AuditLog;
use Filament\Resources\Pages\CreateRecord;
use Spatie\Permission\PermissionRegistrar;

class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    /** @var array<int, string> */
    protected array $permissionNames = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->permissionNames = RoleResource::extractPermissions($data);
        RoleResource::assertHasPermissions($this->permissionNames, $this);
        $data['guard_name'] = 'web';

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->getRecord()->syncPermissions($this->permissionNames);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        AuditLog::record('role.created', $this->getRecord(), [], ['name' => $this->getRecord()->name, 'permissions' => $this->permissionNames]);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
