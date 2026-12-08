<?php

namespace App\Modules\Products\Services;

use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

class ProductReferenceChecker
{
    public const VARIANT_TABLES = ['stock_balances', 'stock_movements', 'inventory_adjustment_drafts', 'inventory_cost_states', 'inventory_standard_costs', 'inventory_stock_policies', 'fifo_layers', 'purchase_order_items', 'vendor_bill_items', 'sales_order_items', 'sales_invoice_items', 'sales_return_items', 'sales_return_cost_allocations', 'sales_return_scrap_receipts', 'sales_stock_reservations', 'supplier_return_items', 'stock_transfer_items', 'inventory_size_allocation_items', 'pos_stock_replenishment_requests', 'quarantine_receipts', 'reporting_inventory_daily', 'reporting_inventory_movement_daily', 'reporting_profitability_daily', 'reporting_sales_variant_daily'];

    public function variantIsReferenced(ProductVariant $variant): bool
    {
        return $this->variantReferences($variant) !== [];
    }

    public function productIsReferenced(Product $product): bool
    {
        return $this->productReferences($product) !== [];
    }

    /** @return list<string> */
    public function variantReferences(ProductVariant $variant): array
    {
        $references = [];
        if (RequestAuthorizationFacts::tableExists('inventory_size_allocations') && DB::table('inventory_size_allocations')->where('source_variant_id', $variant->id)->exists()) {
            $references[] = 'inventory_size_allocations';
        }

        foreach (self::VARIANT_TABLES as $table) {
            if (RequestAuthorizationFacts::tableExists($table) && DB::table($table)->where('variant_id', $variant->id)->exists()) {
                $references[] = $table;
            }
        }

        return $references;
    }

    /** @return list<string> */
    public function productReferences(Product $product): array
    {
        $references = [];
        $variantIds = $product->variants()->select('product_variants.id');
        if (RequestAuthorizationFacts::tableExists('inventory_size_allocations') && DB::table('inventory_size_allocations')->where('product_id', $product->id)->exists()) {
            $references[] = 'inventory_size_allocations';
        }
        if (RequestAuthorizationFacts::tableExists('inventory_size_allocations') && DB::table('inventory_size_allocations')->whereIn('source_variant_id', clone $variantIds)->exists()) {
            $references[] = 'inventory_size_allocations';
        }
        foreach (self::VARIANT_TABLES as $table) {
            if (RequestAuthorizationFacts::tableExists($table) && DB::table($table)->whereIn('variant_id', clone $variantIds)->exists()) {
                $references[] = $table;
            }
        }

        return array_values(array_unique($references));
    }

    public function categoryIsReferenced(Category $category): bool
    {
        $productIds = $category->products()->select('products.id');
        $variantIds = ProductVariant::query()->select('product_variants.id')->whereIn('product_id', $productIds);

        foreach (self::VARIANT_TABLES as $table) {
            if (RequestAuthorizationFacts::tableExists($table) && DB::table($table)->whereIn('variant_id', clone $variantIds)->exists()) {
                return true;
            }
        }

        return false;
    }
}
