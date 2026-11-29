<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', 'settings.manage')->where('guard_name', 'web')->value('id');
        if ($permissionId === null) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => 'settings.manage', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if (Schema::hasTable('modules') && Schema::hasTable('modules_permissions')) {
            $moduleId = DB::table('modules')->where('code', 'access_management')->value('id');
            if ($moduleId !== null) {
                DB::table('modules_permissions')->insertOrIgnore([
                    'module_id' => $moduleId, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        if (Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
            DB::table('roles')->whereNull('location_id')->where('name', 'super_admin')->where('guard_name', 'web')->pluck('id')
                ->each(fn (int $roleId) => DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]));
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $permissionId = DB::table('permissions')->where('name', 'settings.manage')->where('guard_name', 'web')->value('id');
        if ($permissionId === null) {
            return;
        }
        foreach (['modules_permissions', 'role_has_permissions', 'model_has_permissions'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('permission_id', $permissionId)->delete();
            }
        }
        DB::table('permissions')->where('id', $permissionId)->delete();
    }
};
