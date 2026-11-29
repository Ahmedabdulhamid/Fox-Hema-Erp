<?php

namespace App\Modules\Inventory\Policies;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\POS\Models\StockReplenishmentRequest;

class StockReplenishmentRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return app(InventoryAccess::class)->allows($user, InventoryPermissions::REPLENISHMENT_REQUESTS_LIST);
    }

    public function view(User $user, StockReplenishmentRequest $request): bool
    {
        return app(InventoryAccess::class)->allows($user, InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW, (int) $request->location_id);
    }

    public function approve(User $user, StockReplenishmentRequest $request): bool
    {
        return $request->status === 'pending'
            && app(InventoryAccess::class)->allows($user, InventoryPermissions::REPLENISHMENT_REQUESTS_APPROVE, (int) $request->location_id);
    }

    public function reject(User $user, StockReplenishmentRequest $request): bool
    {
        return $request->status === 'pending'
            && app(InventoryAccess::class)->allows($user, InventoryPermissions::REPLENISHMENT_REQUESTS_REJECT, (int) $request->location_id);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, StockReplenishmentRequest $request): bool
    {
        return false;
    }

    public function delete(User $user, StockReplenishmentRequest $request): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
