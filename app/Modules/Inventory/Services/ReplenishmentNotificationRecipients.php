<?php

namespace App\Modules\Inventory\Services;

use App\Modules\AccessManagement\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class ReplenishmentNotificationRecipients
{
    /** @return Collection<int, User> */
    public function forLocation(int $locationId, string $permission): Collection
    {
        $tables = config('permission.table_names');
        $permissionId = DB::table($tables['permissions'])->where('name', $permission)->where('guard_name', 'web')->value('id');
        if ($permissionId === null) {
            return new Collection;
        }

        $directIds = DB::table($tables['model_has_permissions'])
            ->where('permission_id', $permissionId)
            ->where('model_type', (new User)->getMorphClass())
            ->where(function ($query) use ($locationId): void {
                $query->where('location_id', $locationId)->orWhereNull('location_id');
            })->pluck('model_id');
        $roleIds = DB::table($tables['model_has_roles'].' as assignments')
            ->join($tables['role_has_permissions'].' as grants', 'grants.role_id', '=', 'assignments.role_id')
            ->where('grants.permission_id', $permissionId)
            ->where('assignments.model_type', (new User)->getMorphClass())
            ->where(function ($query) use ($locationId): void {
                $query->where('assignments.location_id', $locationId)->orWhereNull('assignments.location_id');
            })->pluck('assignments.model_id');

        $registrar = app(PermissionRegistrar::class);
        $previousScope = $registrar->getPermissionsTeamId();
        try {
            $registrar->setPermissionsTeamId($locationId);

            return User::query()->where('is_active', true)->whereIn('id', $directIds->merge($roleIds)->unique())
                ->get()->filter(function (User $user) use ($permission, $locationId): bool {
                    $user->unsetRelation('roles')->unsetRelation('permissions');

                    return app(InventoryAccess::class)->allows($user, $permission, $locationId);
                })->values();
        } finally {
            $registrar->setPermissionsTeamId($previousScope);
        }
    }
}
