<?php

namespace App\Modules\Payments\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleAccess;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\POS\Data\PosContext;
use Illuminate\Database\Eloquent\Builder;

class PaymentsAccess
{
    public function authorize(User $actor, string $permission, ?int $locationId = null, ?PosContext $posContext = null): void
    {
        if ($posContext !== null) {
            $this->authorizePosCheckout($actor, $posContext, $permission, $locationId);

            return;
        }
        abort_unless($actor->exists && ! $actor->trashed()
            && RequestAuthorizationFacts::actorIsActive($actor), 403);
        abort_unless(in_array($permission, PaymentsPermissions::all(), true), 403);
        RequestAuthorizationFacts::refreshPermissionRelations($actor);
        app(ModuleAccess::class)->authorize($actor, 'payments', $permission);
        if ($locationId !== null) {
            abort_unless(RequestAuthorizationFacts::locationIsActive($locationId), 403);
        }
        if (! $actor->isGlobalSuperAdmin()) {
            $scope = getPermissionsTeamId();
            abort_unless($scope !== null
                && RequestAuthorizationFacts::locationIsActive((int) $scope)
                && RequestAuthorizationFacts::actorHasLocation($actor, (int) $scope), 403);
            if ($locationId !== null && (int) $scope !== $locationId) {
                abort_unless($permission === PaymentsPermissions::VIEW && $actor->can(PaymentsPermissions::VIEW_ALL_LOCATIONS), 403);
                app(ModuleAccess::class)->authorize($actor, 'payments', PaymentsPermissions::VIEW_ALL_LOCATIONS);
            }
        }
    }

    public function authorizePosCheckout(User $actor, PosContext $context, string $permission, ?int $locationId): void
    {
        abort_unless(in_array($permission, [
            PaymentsPermissions::VIEW,
            PaymentsPermissions::CREATE,
            PaymentsPermissions::POST,
            PaymentsPermissions::ALLOCATE,
        ], true) && $locationId !== null && $locationId === $context->locationId, 403);
        $context->validate($actor);
        $modules = app(ModuleAccess::class);
        abort_unless($modules->isActive('payments') && $modules->isPermissionMappedToModule('payments', $permission), 403);
    }

    public function scope(Builder $query, User $actor): Builder
    {
        $this->authorize($actor, PaymentsPermissions::VIEW);
        if ($actor->isGlobalSuperAdmin()) {
            return $query;
        }
        if ($actor->can(PaymentsPermissions::VIEW_ALL_LOCATIONS)) {
            $this->authorize($actor, PaymentsPermissions::VIEW_ALL_LOCATIONS);

            return $query;
        }

        return $query->where('location_id', getPermissionsTeamId());
    }
}
