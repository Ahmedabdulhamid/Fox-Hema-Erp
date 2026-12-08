<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use Illuminate\Support\Facades\DB;

class SupplierReferenceChecker
{
    private const TABLES = [
        'purchase_orders',
        'vendor_bills',
        'vendor_payments',
        'vendor_payment_allocations',
        'supplier_returns',
        'discounts',
        'reporting_purchasing_daily',
        'reporting_purchasing_balances',
    ];

    /**
     * @param  list<int>  $supplierIds
     * @return array<int, list<string>>
     */
    public function referencesFor(array $supplierIds): array
    {
        $supplierIds = array_values(array_unique(array_filter(array_map('intval', $supplierIds), fn (int $id): bool => $id > 0)));
        if ($supplierIds === []) {
            return [];
        }

        $references = [];
        foreach (self::TABLES as $table) {
            if (! RequestAuthorizationFacts::tableExists($table)) {
                continue;
            }

            foreach (DB::table($table)->whereIn('supplier_id', $supplierIds)->distinct()->pluck('supplier_id') as $supplierId) {
                $references[(int) $supplierId][] = $table;
            }
        }

        return $references;
    }

    /** @param list<string> $tables */
    public function deletionReason(array $tables, bool $isActive): string
    {
        $labels = array_map(fn (string $table): string => __('supplier_lifecycle.references.'.$table), $tables);

        return __('supplier_lifecycle.delete_blocked_reason', [
            'references' => implode(', ', $labels),
            'alternative' => $isActive ? ' '.__('supplier_lifecycle.archive_alternative') : '',
            'archived' => $isActive ? '' : ' '.__('supplier_lifecycle.already_archived'),
        ]);
    }
}
