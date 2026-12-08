<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Operations and support may suspend / reactivate a customer (it used to need the super admin), and the content
 * team may open the customers list to send one customer a notification. Only adds permissions to roles that
 * already exist; a fresh install gets the same from the seeder (config/farah.php → admin_roles).
 */
return new class extends Migration
{
    private const GRANTS = [
        'operations' => ['users.manage'],
        'support' => ['users.manage'],
        'content' => ['users.view'],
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
