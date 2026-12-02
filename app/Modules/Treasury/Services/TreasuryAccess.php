<?php

namespace App\Modules\Treasury\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleAccess;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\POS\Data\PosContext;
use Illuminate\Database\Eloquent\Builder;

class TreasuryAccess
{
    public function authorize(User $actor, string $permission, ?int $locationId, ?PosContext $posContext = null): void
    {
        if ($posContext !== null) {
            $this->authorizePosCheckout($actor, $posContext, $permission, $locationId);

            return;
        }
        abort_unless($actor->exists && ! $actor->trashed()
            && RequestAuthorizationFacts::actorIsActive($actor), 403);
        abort_unless(in_array($permission, TreasuryPermissions::all(), true), 403);
        RequestAuthorizationFacts::refreshPermissionRelations($actor);
        $modules = app(ModuleAccess::class);
        $modules->authorize($actor, 'treasury', $permission);
        if ($locationId !== null) {
            abort_unless(RequestAuthorizationFacts::locationIsActive($locationId), 403);
        }
        if ($actor->isGlobalSuperAdmin()) {
            return;
        }
        $scope = getPermissionsTeamId();
        abort_unless($scope !== null && RequestAuthorizationFacts::locationIsActive((int) $scope)
            && RequestAuthorizationFacts::actorHasLocation($actor, (int) $scope), 403);
        if ($locationId !== null && (int) $scope !== $locationId) {
            abort_unless(RequestAuthorizationFacts::actorHasLocation($actor, $locationId), 403);
        }
        if ($locationId === null || (int) $scope !== $locationId) {
            $read = in_array($permission, [TreasuryPermissions::VIEW, TreasuryPermissions::BALANCES], true);
            $modules->authorize($actor, 'treasury', $read
                ? TreasuryPermissions::VIEW_ALL_LOCATIONS : TreasuryPermissions::OPERATE_ALL_LOCATIONS);
        }
    }

    public function operation(User $actor, string $permission, ?int $locationId, ?PosContext $posContext = null): void
    {
        $this->authorize($actor, TreasuryPermissions::VIEW, $locationId, $posContext);
        $this->authorize($actor, $permission, $locationId, $posContext);
    }

    public function authorizePosCheckout(User $actor, PosContext $context, string $permission, ?int $locationId): void
    {
        abort_unless(in_array($permission, [
            TreasuryPermissions::VIEW,
            TreasuryPermissions::CREATE,
            TreasuryPermissions::POST,
        ], true) && $locationId !== null && $locationId === $context->locationId, 403);
        $context->validate($actor);
        $modules = app(ModuleAccess::class);
        abort_unless($modules->isActive('treasury') && $modules->isPermissionMappedToModule('treasury', $permission), 403);
    }

    public function scope(Builder $query, User $actor): Builder
    {
        $scope = getPermissionsTeamId();
        $this->authorize($actor, TreasuryPermissions::VIEW, $scope === null ? null : (int) $scope);
        if ($actor->isGlobalSuperAdmin()) {
            return $query;
        }
        if ($actor->can(TreasuryPermissions::VIEW_ALL_LOCATIONS)) {
            $this->authorize($actor, TreasuryPermissions::VIEW_ALL_LOCATIONS, $scope === null ? null : (int) $scope);

            $assignedLocations = $actor->locations()->where('locations.is_active', true)->select('locations.id');

            return $query->where(function (Builder $query) use ($assignedLocations): void {
                $query->whereIn('location_id', $assignedLocations)->orWhereNull('location_id');
            });
        }

        return $query->where('location_id', $scope);
    }
}
