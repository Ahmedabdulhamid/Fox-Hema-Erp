<?php

namespace App\Modules\Sales\Services;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleAccess;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\POS\Data\PosContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SalesAccess
{
    public function authorize(User $actor, string $permission, ?int $locationId = null, ?PosContext $posContext = null): void
    {
        abort_unless($actor->exists && ! $actor->trashed()
            && RequestAuthorizationFacts::actorIsActive($actor), 403);
        abort_unless(in_array($permission, SalesPermissions::all(), true), 403);
        if ($posContext !== null) {
            $this->authorizePosCheckout($actor, $posContext, $permission, $locationId);

            return;
        }
        app(ModuleAccess::class)->authorize($actor, 'sales', $permission);
        if ($locationId !== null) {
            $requiresActiveLocation = ! in_array($permission, [SalesPermissions::VIEW, SalesPermissions::DELIVERIES_VIEW,
                SalesPermissions::INVOICES_VIEW, SalesPermissions::RETURNS_VIEW, SalesPermissions::CREDITS_VIEW,
                SalesPermissions::INVOICES_DOWNLOAD, SalesPermissions::CREDITS_DOWNLOAD], true);
            abort_unless($this->isBranch($locationId, $requiresActiveLocation), 403);
        }
        if (! $actor->isGlobalSuperAdmin()) {
            $scope = getPermissionsTeamId();
            $isAssignedToBranch = $scope !== null && RequestAuthorizationFacts::actorHasLocation($actor, (int) $scope);
            $hasActiveScope = $scope !== null && $this->isBranch((int) $scope, true);
            abort_unless($scope !== null && ($locationId === null || (int) $scope === $locationId)
                && $hasActiveScope
                && $isAssignedToBranch, 403);
        }
    }

    public function authorizePosCheckout(User $actor, PosContext $context, string $permission, ?int $locationId): void
    {
        abort_unless(in_array($permission, [
            SalesPermissions::VIEW,
            SalesPermissions::CREATE,
            SalesPermissions::CONFIRM,
            SalesPermissions::DELIVERIES_VIEW,
            SalesPermissions::DELIVERIES_CREATE,
            SalesPermissions::DELIVERIES_POST,
            SalesPermissions::INVOICES_VIEW,
            SalesPermissions::INVOICES_CREATE,
            SalesPermissions::INVOICES_POST,
        ], true) && $locationId !== null && $locationId === $context->locationId, 403);
        $context->validate($actor);
        $modules = app(ModuleAccess::class);
        $viewPermission = match ($permission) {
            SalesPermissions::DELIVERIES_VIEW, SalesPermissions::DELIVERIES_CREATE, SalesPermissions::DELIVERIES_POST => SalesPermissions::DELIVERIES_VIEW,
            SalesPermissions::INVOICES_VIEW, SalesPermissions::INVOICES_CREATE, SalesPermissions::INVOICES_POST => SalesPermissions::INVOICES_VIEW,
            default => SalesPermissions::VIEW,
        };
        abort_unless($modules->isActive('sales')
            && $modules->isPermissionMappedToModule('sales', $viewPermission)
            && $modules->isPermissionMappedToModule('sales', $permission)
            && $this->isBranch($locationId, true), 403);
    }

    private function isBranch(int $locationId, bool $requireActive): bool
    {
        return RequestAuthorizationFacts::remember(
            'sales-branch:'.json_encode([$locationId, $requireActive], JSON_THROW_ON_ERROR),
            function () use ($locationId, $requireActive): bool {
                $location = Location::whereKey($locationId)->where('type', 'branch');
                if ($requireActive) {
                    $location->where('is_active', true);
                }

                return $location->exists();
            },
        );
    }

    public function allows(?User $actor, string $permission, ?int $locationId = null): bool
    {
        if ($actor === null) {
            return false;
        }
        try {
            $this->authorize($actor, $permission, $locationId);

            return true;
        } catch (AuthorizationException|HttpException $exception) {
            return false;
        }
    }

    public function scopeOrders(Builder $query, ?User $actor): Builder
    {
        if (! $this->allows($actor, SalesPermissions::VIEW)) {
            return $query->whereRaw('1 = 0');
        }
        $query->whereHas('location', fn (Builder $locations) => $locations->where('type', 'branch'));

        return $actor->isGlobalSuperAdmin() ? $query : $query->where('sales_orders.location_id', getPermissionsTeamId());
    }

    public function branches(?User $actor): Builder
    {
        $query = Location::where('type', 'branch')->where('is_active', true);
        if (! $this->allows($actor, SalesPermissions::VIEW)) {
            return $query->whereRaw('1 = 0');
        }

        return $actor->isGlobalSuperAdmin() ? $query : $query->whereKey(getPermissionsTeamId());
    }

    public function scopeDeliveries(Builder $query, ?User $actor): Builder
    {
        if (! $this->allows($actor, SalesPermissions::DELIVERIES_VIEW)) {
            return $query->whereRaw('1 = 0');
        }
        $query->whereHas('location', fn (Builder $locations) => $locations->where('type', 'branch'));

        return $actor->isGlobalSuperAdmin() ? $query : $query->where($query->getModel()->qualifyColumn('location_id'), getPermissionsTeamId());
    }

    public function scopeInvoices(Builder $query, ?User $actor): Builder
    {
        if (! $this->allows($actor, SalesPermissions::INVOICES_VIEW)) {
            return $query->whereRaw('1 = 0');
        }
        $query->whereHas('location', fn (Builder $locations) => $locations->where('type', 'branch'));

        return $actor->isGlobalSuperAdmin() ? $query : $query->where($query->getModel()->qualifyColumn('location_id'), getPermissionsTeamId());
    }

    public function scopeReturns(Builder $query, ?User $actor): Builder
    {
        if (! $this->allows($actor, SalesPermissions::RETURNS_VIEW)) {
            return $query->whereRaw('1 = 0');
        }
        $query->whereHas('location', fn (Builder $locations) => $locations->where('type', 'branch'));

        return $actor->isGlobalSuperAdmin() ? $query : $query->where($query->getModel()->qualifyColumn('location_id'), getPermissionsTeamId());
    }
}
