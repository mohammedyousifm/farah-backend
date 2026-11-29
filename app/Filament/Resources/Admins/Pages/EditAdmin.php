<?php

namespace App\Filament\Resources\Admins\Pages;

use App\Filament\Resources\Admins\AdminResource;
use App\Models\AuditLog;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Spatie\Permission\PermissionRegistrar;

class EditAdmin extends EditRecord
{
    protected static string $resource = AdminResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->hidden(fn () => $this->getRecord()->getKey() === auth()->id())];
    }

    /** @var array<int, string> */
    protected array $rolesBefore = [];

    protected function beforeSave(): void
    {
        $this->rolesBefore = $this->getRecord()->roles()->pluck('name')->sort()->values()->all();
    }

    protected function afterSave(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The roles of an admin decide everything they can do: a change is written to the audit log.
        $after = $this->getRecord()->roles()->pluck('name')->sort()->values()->all();
        if ($after !== $this->rolesBefore) {
            AuditLog::record('admin.roles_changed', $this->getRecord(), ['roles' => $this->rolesBefore], ['roles' => $after]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
