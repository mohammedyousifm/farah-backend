<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\RoleResource;
use App\Models\AuditLog;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Spatie\Permission\PermissionRegistrar;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    /** @var array<int, string> */
    protected array $permissionNames = [];

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->hidden(fn () => $this->getRecord()->users()->exists())];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $data + RoleResource::permissionState($this->getRecord()->load('permissions'));
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->permissionNames = RoleResource::extractPermissions($data);
        RoleResource::assertHasPermissions($this->permissionNames, $this);

        return $data;
    }

    protected function afterSave(): void
    {
        $role = $this->getRecord();
        $before = $role->permissions()->pluck('name')->sort()->values()->all();
        $role->syncPermissions($this->permissionNames);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Who changed what a role may do: the permissions taken away and the ones added.
        $after = collect($this->permissionNames)->sort()->values()->all();
        if ($before !== $after || $role->wasChanged('name')) {
            AuditLog::record('role.updated', $role,
                array_filter(['name' => $role->wasChanged('name') ? $role->getOriginal('name') : null, 'permissions' => array_values(array_diff($before, $after))]),
                array_filter(['name' => $role->wasChanged('name') ? $role->name : null, 'permissions' => array_values(array_diff($after, $before))]) ?: ['permissions' => []]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
