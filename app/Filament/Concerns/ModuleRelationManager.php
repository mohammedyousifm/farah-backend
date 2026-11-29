<?php

namespace App\Filament\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;

/**
 * Relation managers follow the owning module's permissions
 * (declare `protected static string $permissionModule`). They stay interactive
 * on view pages so work-queue actions (approve / reject) are available there.
 */
trait ModuleRelationManager
{
    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * Whether the tab exists at all for this person. Filament asks this (statically) when it builds the page and
     * again on every request of the tab itself (403), so a role without the module's permission neither sees the
     * tab nor can load its rows: orders, customer phones, booking codes, settlements...
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return static::userCan('view');
    }

    public static function userCan(string $ability): bool
    {
        $user = auth()->user();
        $module = static::$permissionModule;

        if (! $user) {
            return false;
        }

        return $ability === 'view'
            ? $user->can("{$module}.view") || $user->can("{$module}.manage")
            : $user->can("{$module}.manage");
    }

    public function getAuthorizationResponse(string $action, ?Model $record = null): Response
    {
        return static::userCan(in_array($action, ['viewAny', 'view'], true) ? 'view' : 'manage') ? Response::allow() : Response::deny();
    }

    /** Arabic / English names for the rows of the tab (admin.relations.<relationship>), instead of the model's class name. */
    protected static function getModelLabel(): ?string
    {
        return static::relationLabel('singular') ?? parent::getModelLabel();
    }

    protected static function getPluralModelLabel(): ?string
    {
        return static::relationLabel('plural') ?? parent::getPluralModelLabel();
    }

    private static function relationLabel(string $form): ?string
    {
        $key = 'admin.relations.'.static::$relationship.'.'.$form;

        return Lang::has($key) ? __($key) : null;
    }
}
