<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * The built-in roles get the read access their daily work needs (config/farah.php → admin_roles):
 * operations can follow orders and the audit / integration logs, finance can open a customer and a store,
 * content can read reviews. Only adds permissions to roles that already exist; nothing is taken away,
 * so changes an owner made to a role by hand stay as they are. A fresh install gets the same from the seeder.
 */
return new class extends Migration
{
    private const GRANTS = [
        'operations' => ['orders.view', 'audit_logs.view', 'integrations.view'],
        'finance' => ['users.view', 'venues.view'],
        'content' => ['reviews.view'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        foreach (self::GRANTS as $roleName => $permissions) {
            $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');
            if (! $roleId) {
                continue;
            }

            foreach ($permissions as $name) {
                $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
                if ($permissionId) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Additive data change: nothing to undo.
    }
};
