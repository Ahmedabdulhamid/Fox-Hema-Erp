<?php

namespace App\Modules\AccessManagement\Services;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Permission;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Reporting\Services\InventoryReportingAccess;
use App\Modules\Reporting\Services\PosReportingAccess;
use App\Modules\Reporting\Services\ProfitabilityAccess;
use App\Modules\Reporting\Services\PurchasingReportingAccess;
use App\Modules\Reporting\Services\ReportingAccess;
use App\Modules\Reporting\Services\StockTransferReportingAccess;
use App\Modules\Reporting\Services\TreasuryReportingAccess;
use App\Modules\Sales\Services\SalesPermissions;
use App\Modules\StockTransfer\Services\StockTransferPermissions;
use App\Modules\Treasury\Services\TreasuryPermissions;
use Illuminate\Validation\ValidationException;

class RoleTemplateCatalog
{
    /**
     * @return array<string, array{permissions: list<string>, optional: list<string>, location_types: list<string>}>
     */
    public static function definitions(): array
    {
        return [
            'cashier' => [
                'permissions' => [
                    PosPermissions::VIEW,
                    PosPermissions::CHECKOUT,
                    PosPermissions::SHIFTS_OPEN,
                    PosPermissions::SHIFTS_CLOSE,
                ],
                'optional' => [
                    PaymentsPermissions::VIEW,
                    PaymentsPermissions::ALLOCATE,
                    PaymentsPermissions::CUSTOMERS_MANAGE,
                    PosPermissions::SHIFTS_APPROVE,
                    PosPermissions::DEVICES_MANAGE,
                    PosPermissions::CASH_MOVEMENTS,
                    PosPermissions::RETURNS,
                ],
                'location_types' => ['branch'],
            ],
            'warehouse_keeper' => [
                'permissions' => [
                    InventoryPermissions::BALANCES,
                    InventoryPermissions::MOVEMENTS,
                    InventoryPermissions::QUARANTINE_VIEW,
                    PurchasingPermissions::ORDERS_VIEW,
                    PurchasingPermissions::RECEIPTS_VIEW,
                    PurchasingPermissions::RECEIPTS_CREATE,
                    PurchasingPermissions::RECEIPTS_UPDATE,
                    StockTransferPermissions::VIEW,
                    StockTransferPermissions::DISPATCH,
                    StockTransferPermissions::RECEIVE,
                ],
                'optional' => [
                    InventoryPermissions::QUARANTINE_INSPECT,
                    InventoryPermissions::POST,
                    PurchasingPermissions::RECEIPTS_POST,
                    PurchasingPermissions::RECEIPTS_CANCEL,
                    StockTransferPermissions::MANAGE,
                    StockTransferPermissions::APPROVE,
                    StockTransferPermissions::CANCEL,
                ],
                'location_types' => ['branch', 'warehouse'],
            ],
            'branch_manager' => [
                'permissions' => [
                    PosPermissions::VIEW,
                    InventoryPermissions::BALANCES,
                    InventoryPermissions::MOVEMENTS,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_LIST,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW,
                    StockTransferPermissions::VIEW,
                    SalesPermissions::VIEW,
                    SalesPermissions::DELIVERIES_VIEW,
                    SalesPermissions::INVOICES_VIEW,
                    SalesPermissions::CREDITS_VIEW,
                    ReportingAccess::VIEW,
                    InventoryReportingAccess::VIEW,
                    PosReportingAccess::VIEW,
                    StockTransferReportingAccess::VIEW,
                ],
                'optional' => [
                    PosPermissions::SHIFTS_APPROVE,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_APPROVE,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_REJECT,
                    StockTransferPermissions::APPROVE,
                    SalesPermissions::RETURNS_VIEW,
                    SalesPermissions::RETURNS_APPROVE,
                ],
                'location_types' => ['branch'],
            ],
            'inventory_manager' => [
                'permissions' => [
                    InventoryPermissions::BALANCES,
                    InventoryPermissions::MOVEMENTS,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_LIST,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW,
                    InventoryPermissions::ALLOCATIONS_VIEW,
                    InventoryPermissions::QUARANTINE_VIEW,
                    InventoryReportingAccess::VIEW,
                ],
                'optional' => [
                    InventoryPermissions::POST,
                    InventoryPermissions::COST,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_APPROVE,
                    InventoryPermissions::REPLENISHMENT_REQUESTS_REJECT,
                    InventoryPermissions::ALLOCATIONS_MANAGE,
                    InventoryPermissions::ALLOCATIONS_POST,
                    InventoryPermissions::QUARANTINE_INSPECT,
                    StockTransferPermissions::VIEW,
                    StockTransferPermissions::MANAGE,
                    StockTransferPermissions::APPROVE,
                    StockTransferPermissions::DISPATCH,
                    StockTransferPermissions::RECEIVE,
                ],
                'location_types' => ['branch', 'warehouse'],
            ],
            'purchasing_officer' => [
                'permissions' => [
                    PurchasingPermissions::VIEW,
                    PurchasingPermissions::CREATE,
                    PurchasingPermissions::UPDATE,
                    PurchasingPermissions::ORDERS_VIEW,
                    PurchasingPermissions::ORDERS_CREATE,
                    PurchasingPermissions::ORDERS_UPDATE,
                    PurchasingPermissions::RECEIPTS_VIEW,
                    PurchasingPermissions::RECEIPTS_CREATE,
                    PurchasingPermissions::RECEIPTS_UPDATE,
                    PurchasingPermissions::BILLS_VIEW,
                    PurchasingPermissions::BILLS_CREATE,
                    PurchasingPermissions::BILLS_UPDATE,
                ],
                'optional' => [
                    PurchasingPermissions::ORDERS_CONFIRM,
                    PurchasingPermissions::ORDERS_CANCEL,
                    PurchasingPermissions::RECEIPTS_POST,
                    PurchasingPermissions::RECEIPTS_CANCEL,
                    PurchasingPermissions::BILLS_POST,
                    PurchasingPermissions::BILLS_CANCEL,
                    PurchasingPermissions::PAYMENTS_VIEW,
                    PurchasingPermissions::PAYMENTS_CREATE,
                    PurchasingPermissions::PAYMENTS_POST,
                    PurchasingPermissions::PAYMENTS_ALLOCATE,
                ],
                'location_types' => ['branch', 'warehouse'],
            ],
            'sales_officer' => [
                'permissions' => [
                    SalesPermissions::VIEW,
                    SalesPermissions::CREATE,
                    SalesPermissions::UPDATE,
                    SalesPermissions::DELIVERIES_VIEW,
                    SalesPermissions::DELIVERIES_CREATE,
                    SalesPermissions::DELIVERIES_UPDATE,
                    SalesPermissions::INVOICES_VIEW,
                    SalesPermissions::INVOICES_CREATE,
                    SalesPermissions::INVOICES_UPDATE,
                ],
                'optional' => [
                    SalesPermissions::CONFIRM,
                    SalesPermissions::CANCEL,
                    SalesPermissions::DELIVERIES_POST,
                    SalesPermissions::DELIVERIES_CANCEL,
                    SalesPermissions::INVOICES_POST,
                    SalesPermissions::INVOICES_CANCEL,
                    SalesPermissions::RETURNS_VIEW,
                    SalesPermissions::RETURNS_CREATE,
                    SalesPermissions::RETURNS_APPROVE,
                    SalesPermissions::RETURNS_POST,
                    SalesPermissions::CREDITS_VIEW,
                    SalesPermissions::CREDITS_CREATE,
                    SalesPermissions::CREDITS_POST,
                    InventoryPermissions::POST,
                    InventoryPermissions::COST,
                ],
                'location_types' => ['branch'],
            ],
            'accountant' => [
                'permissions' => [
                    PaymentsPermissions::VIEW,
                    SalesPermissions::INVOICES_VIEW,
                    PurchasingPermissions::BILLS_VIEW,
                    PurchasingPermissions::PAYMENTS_VIEW,
                    TreasuryPermissions::VIEW,
                    TreasuryReportingAccess::VIEW,
                ],
                'optional' => [
                    PaymentsPermissions::CREATE,
                    PaymentsPermissions::POST,
                    PaymentsPermissions::ALLOCATE,
                    PaymentsPermissions::REVERSE,
                    PurchasingPermissions::PAYMENTS_CREATE,
                    PurchasingPermissions::PAYMENTS_POST,
                    PurchasingPermissions::PAYMENTS_ALLOCATE,
                    PurchasingPermissions::PAYMENTS_REVERSE,
                    TreasuryPermissions::BALANCES,
                    TreasuryPermissions::CREATE,
                    TreasuryPermissions::POST,
                    TreasuryPermissions::TRANSFER,
                    TreasuryPermissions::REVERSE,
                    TreasuryPermissions::MANAGE_CASHBOXES,
                    TreasuryPermissions::MANAGE_BANKS,
                    TreasuryPermissions::OPERATE_ALL_LOCATIONS,
                ],
                'location_types' => ['branch', 'warehouse'],
            ],
            'reports_viewer' => [
                'permissions' => [
                    ReportingAccess::VIEW,
                    SalesPermissions::INVOICES_VIEW,
                    SalesPermissions::CREDITS_VIEW,
                    InventoryReportingAccess::VIEW,
                    InventoryPermissions::BALANCES,
                    InventoryPermissions::MOVEMENTS,
                    StockTransferReportingAccess::VIEW,
                    StockTransferPermissions::VIEW,
                ],
                'optional' => [
                    PosReportingAccess::VIEW,
                    PosPermissions::VIEW,
                    PurchasingReportingAccess::VIEW,
                    PurchasingPermissions::VIEW,
                    PurchasingPermissions::ORDERS_VIEW,
                    PurchasingPermissions::RECEIPTS_VIEW,
                    PurchasingPermissions::BILLS_VIEW,
                    PurchasingPermissions::PAYMENTS_VIEW,
                    TreasuryReportingAccess::VIEW,
                    TreasuryPermissions::VIEW,
                    TreasuryPermissions::BALANCES,
                    ProfitabilityAccess::VIEW,
                    SalesPermissions::VIEW,
                    SalesPermissions::DELIVERIES_VIEW,
                    SalesPermissions::RETURNS_VIEW,
                    InventoryPermissions::COST,
                ],
                'location_types' => ['branch', 'warehouse'],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function optionsFor(User $actor, ?int $locationId = null): array
    {
        if (! $actor->is_active || (! $actor->isGlobalSuperAdmin() && ! $actor->can('permissions.assign'))) {
            return [];
        }

        $locationType = null;
        if ($locationId !== null) {
            if (! $actor->isGlobalSuperAdmin()
                && ((int) getPermissionsTeamId() !== $locationId || ! RequestAuthorizationFacts::actorHasLocation($actor, $locationId))) {
                return [];
            }

            $locationType = Location::query()->whereKey($locationId)->where('is_active', true)->value('type');
            if ($locationType === null) {
                return [];
            }
        }

        $registered = app(ModuleRegistry::class)->implementedPermissions();
        $grantable = $actor->isGlobalSuperAdmin()
            ? $registered
            : $actor->getAllPermissions()->pluck('name')->all();
        $options = [];

        foreach (self::definitions() as $key => $template) {
            if (array_diff($template['permissions'], $registered) !== []
                || array_diff($template['permissions'], $grantable) !== []
                || ($locationType !== null && ! in_array($locationType, $template['location_types'], true))) {
                continue;
            }

            $options[$key] = __('role_templates.names.'.$key);
        }

        return $options;
    }

    /**
     * @return list<int>
     */
    public function permissionIdsFor(User $actor, string $templateKey, ?int $locationId = null): array
    {
        $template = self::definitions()[$templateKey] ?? null;
        if ($template === null || ! array_key_exists($templateKey, $this->optionsFor($actor, $locationId))) {
            throw ValidationException::withMessages([
                'data.permission_template' => __('role_templates.errors.unavailable'),
            ]);
        }

        $names = $template['permissions'];
        $idsByName = Permission::query()->where('guard_name', 'web')
            ->whereIn('name', $names)->pluck('id', 'name');
        if ($idsByName->count() !== count($names)) {
            throw ValidationException::withMessages([
                'data.permission_template' => __('role_templates.errors.unavailable'),
            ]);
        }

        return array_map(fn (string $name): int => (int) $idsByName[$name], $names);
    }

    public function allowsLocation(string $templateKey, ?int $locationId): bool
    {
        $template = self::definitions()[$templateKey] ?? null;
        if ($template === null) {
            return false;
        }
        if ($locationId === null) {
            return true;
        }

        $locationType = Location::query()->whereKey($locationId)->where('is_active', true)->value('type');

        return is_string($locationType) && in_array($locationType, $template['location_types'], true);
    }
}
