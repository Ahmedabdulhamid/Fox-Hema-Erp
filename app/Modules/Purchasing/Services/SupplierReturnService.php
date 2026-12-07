<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\AuditLogger;
use App\Modules\AccessManagement\Services\DocumentNumberService;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryAdjustmentDrafts;
use App\Modules\Inventory\Services\InventoryAdjustmentLifecycle;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\Purchasing\Models\PurchaseReceipt;
use App\Modules\Purchasing\Models\PurchaseReceiptItem;
use App\Modules\Purchasing\Models\SupplierReturn;
use App\Modules\Purchasing\Models\SupplierReturnItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierReturnService
{
    /** @param array{idempotency_key: string, reason: string, items: array<int, array{purchase_receipt_item_id: int, quantity: string}>} $data */
    public function post(User $actor, PurchaseReceipt $receipt, array $data): SupplierReturn
    {
        return $this->postLines($actor, (int) $receipt->purchaseOrder()->value('supplier_id'), (int) $receipt->location_id, $data, (int) $receipt->id);
    }

    /** @param array{idempotency_key: string, supplier_id: int, location_id: int, reason: string, items: array<int, array{variant_id: int, quantity: string}>} $data */
    public function postForSupplier(User $actor, array $data): SupplierReturn
    {
        Validator::make($data, [
            'supplier_id' => ['required', 'integer'], 'location_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', new WholeQuantity],
        ])->validate();
        $requested = collect($data['items'])->groupBy('variant_id')->map(fn (Collection $rows, int|string $variantId): array => [
            'variant_id' => (int) $variantId,
            'quantity' => (string) $rows->reduce(fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row['quantity']), BigDecimal::zero())->toScale(4),
        ])->values();
        $requestFingerprint = hash('sha256', json_encode([(int) $data['supplier_id'], (int) $data['location_id'], trim($data['reason'] ?? ''), $requested->all()], JSON_THROW_ON_ERROR));
        $existing = SupplierReturn::where('idempotency_key', $data['idempotency_key'] ?? null)->first();
        if ($existing !== null) {
            if (! hash_equals($existing->payload_fingerprint, $requestFingerprint)) {
                throw ValidationException::withMessages(['items' => __('This return was already submitted with different details.')]);
            }

            return $existing->load('items');
        }
        $trace = DB::table('inventory_size_allocation_items as allocation_items')
            ->join('inventory_size_allocations as allocations', 'allocations.id', '=', 'allocation_items.allocation_id')
            ->where('allocations.status', 'posted')->whereIn('allocation_items.variant_id', $requested->pluck('variant_id'))
            ->get(['allocation_items.variant_id', 'allocations.source_variant_id'])->groupBy('variant_id');
        $sourceVariants = $requested->mapWithKeys(fn (array $request): array => [$request['variant_id'] => collect([$request['variant_id']])
            ->merge($trace->get($request['variant_id'], collect())->pluck('source_variant_id'))->map(fn ($id): int => (int) $id)->unique()->all()]);
        $returned = DB::table('supplier_return_items')->selectRaw('purchase_receipt_item_id, SUM(quantity) as quantity')->groupBy('purchase_receipt_item_id');
        $lines = PurchaseReceiptItem::query()->join('purchase_receipts as receipts', 'receipts.id', '=', 'purchase_receipt_items.purchase_receipt_id')
            ->join('purchase_orders as orders', 'orders.id', '=', 'receipts.purchase_order_id')
            ->join('purchase_order_items as order_items', 'order_items.id', '=', 'purchase_receipt_items.purchase_order_item_id')
            ->leftJoinSub($returned, 'returned', 'returned.purchase_receipt_item_id', '=', 'purchase_receipt_items.id')
            ->where('receipts.status', 'posted')->where('orders.supplier_id', $data['supplier_id'])
            ->whereIn('order_items.variant_id', $sourceVariants->flatten()->unique())->orderBy('receipts.received_at')->orderBy('purchase_receipt_items.id')
            ->get(['purchase_receipt_items.id', 'order_items.variant_id', 'purchase_receipt_items.quantity', DB::raw('COALESCE(returned.quantity, 0) as returned_quantity')]);
        $resolved = [];
        foreach ($requested as $request) {
            $remaining = BigDecimal::of($request['quantity']);
            foreach ($lines->whereIn('variant_id', $sourceVariants[$request['variant_id']]) as $line) {
                if (! $remaining->isPositive()) {
                    break;
                }
                $eligible = BigDecimal::of($line->quantity)->minus($line->returned_quantity);
                if (! $eligible->isPositive()) {
                    continue;
                }
                $quantity = $remaining->isLessThan($eligible) ? $remaining : $eligible;
                $resolved[] = ['purchase_receipt_item_id' => (int) $line->id, 'variant_id' => $request['variant_id'], 'quantity' => (string) $quantity->toScale(4)];
                $remaining = $remaining->minus($quantity);
            }
            if ($remaining->isPositive()) {
                throw ValidationException::withMessages(['items' => __('supplier_returns.exceeds_received')]);
            }
        }

        return $this->postLines($actor, (int) $data['supplier_id'], (int) $data['location_id'], array_replace($data, ['items' => $resolved, '_fingerprint' => $requestFingerprint]), null);
    }

    /** @return Collection<int, object> */
    public function eligibleVariants(int $supplierId, int $locationId, array $productIds = []): Collection
    {
        $returned = DB::table('supplier_return_items')->selectRaw('purchase_receipt_item_id, SUM(quantity) as quantity')->groupBy('purchase_receipt_item_id');

        $rows = DB::table('purchase_receipt_items as receipt_items')->join('purchase_receipts as receipts', 'receipts.id', '=', 'receipt_items.purchase_receipt_id')
            ->join('purchase_orders as orders', 'orders.id', '=', 'receipts.purchase_order_id')->join('purchase_order_items as order_items', 'order_items.id', '=', 'receipt_items.purchase_order_item_id')
            ->join('product_variants as variants', 'variants.id', '=', 'order_items.variant_id')->join('products', 'products.id', '=', 'variants.product_id')
            ->leftJoin('colors', 'colors.id', '=', 'variants.color_id')->leftJoin('sizes', 'sizes.id', '=', 'variants.size_id')
            ->leftJoin('stock_balances as balances', fn ($join) => $join->on('balances.variant_id', '=', 'variants.id')->where('balances.location_id', $locationId))
            ->leftJoinSub($returned, 'returned', 'returned.purchase_receipt_item_id', '=', 'receipt_items.id')
            ->where('receipts.status', 'posted')->where('orders.supplier_id', $supplierId)
            ->when($productIds !== [], fn ($query) => $query->whereIn('products.id', $productIds))
            ->selectRaw('variants.id as variant_id, variants.unallocated_product_id, products.id as product_id, products.name as product_name, colors.name as color_name, colors.hex_code as color_hex, sizes.name as size_name,
                COALESCE(balances.quantity_on_hand,0) as on_hand, COALESCE(balances.quantity_reserved,0) as reserved, COALESCE(balances.quantity_available,0) as available,
                SUM(GREATEST(receipt_items.quantity-COALESCE(returned.quantity,0),0)) as eligible,
                SUM(GREATEST(receipt_items.quantity-COALESCE(returned.quantity,0),0) * (order_items.line_total/order_items.quantity)) / NULLIF(SUM(GREATEST(receipt_items.quantity-COALESCE(returned.quantity,0),0)),0) as unit_value')
            ->groupBy('variants.id', 'variants.unallocated_product_id', 'products.id', 'products.name', 'colors.name', 'colors.hex_code', 'sizes.name', 'balances.quantity_on_hand', 'balances.quantity_reserved', 'balances.quantity_available')
            ->having('eligible', '>', 0)->orderBy('products.name')->orderBy('colors.name')->orderBy('sizes.name')->get();
        $sourceRows = $rows->whereNotNull('unallocated_product_id')->keyBy('variant_id');
        if ($sourceRows->isNotEmpty()) {
            $targets = DB::table('inventory_size_allocation_items as allocation_items')
                ->join('inventory_size_allocations as allocations', 'allocations.id', '=', 'allocation_items.allocation_id')
                ->join('product_variants as variants', 'variants.id', '=', 'allocation_items.variant_id')->join('products', 'products.id', '=', 'variants.product_id')
                ->leftJoin('colors', 'colors.id', '=', 'variants.color_id')->leftJoin('sizes', 'sizes.id', '=', 'variants.size_id')
                ->leftJoin('stock_balances as balances', fn ($join) => $join->on('balances.variant_id', '=', 'variants.id')->where('balances.location_id', $locationId))
                ->where('allocations.status', 'posted')->whereIn('allocations.source_variant_id', $sourceRows->keys())
                ->select('allocations.source_variant_id', 'variants.id as variant_id', 'products.id as product_id', 'products.name as product_name', 'colors.name as color_name', 'colors.hex_code as color_hex', 'sizes.name as size_name')
                ->selectRaw('COALESCE(balances.quantity_on_hand,0) as on_hand, COALESCE(balances.quantity_reserved,0) as reserved, COALESCE(balances.quantity_available,0) as available')
                ->distinct()->get();
            foreach ($targets as $target) {
                $source = $sourceRows[$target->source_variant_id];
                $target->unallocated_product_id = null;
                $target->eligible = $source->eligible;
                $target->unit_value = $source->unit_value;
                $rows->push($target);
            }
        }

        return $rows->unique('variant_id')->sortBy(fn (object $row): string => $row->product_name.'|'.$row->color_name.'|'.$row->size_name)->values()
            ->each(function (object $row): void {
                $row->maximum = (string) (BigDecimal::of($row->available)->isLessThan($row->eligible) ? BigDecimal::of($row->available) : BigDecimal::of($row->eligible))->toScale(4);
            });
    }

    /** @param array{idempotency_key: string, reason: string, items: array<int, array{purchase_receipt_item_id: int, quantity: string}>} $data */
    private function postLines(User $actor, int $supplierId, int $locationId, array $data, ?int $receiptId): SupplierReturn
    {
        Validator::make($data, [
            'idempotency_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.purchase_receipt_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', new WholeQuantity],
        ])->validate();
        $items = collect($data['items'])->sortBy('purchase_receipt_item_id')->values()->all();
        $fingerprint = $data['_fingerprint'] ?? hash('sha256', json_encode([$supplierId, $locationId, trim($data['reason']), $items], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $supplierId, $locationId, $receiptId, $data, $items, $fingerprint): SupplierReturn {
            ModuleRegistryLock::acquire();
            app(PurchasingAccess::class)->authorize($actor, PurchasingPermissions::RECEIPTS_POST, $locationId);
            $existing = SupplierReturn::where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals($existing->payload_fingerprint, $fingerprint)) {
                    throw ValidationException::withMessages(['items' => __('This return was already submitted with different details.')]);
                }

                return $existing->load('items');
            }

            $receiptLines = PurchaseReceiptItem::whereKey(collect($items)->pluck('purchase_receipt_item_id'))
                ->when($receiptId !== null, fn ($query) => $query->where('purchase_receipt_id', $receiptId))
                ->with(['purchaseOrderItem', 'purchaseReceipt.purchaseOrder'])->lockForUpdate()->get()->keyBy('id');
            if ($receiptLines->count() !== collect($items)->pluck('purchase_receipt_item_id')->unique()->count()) {
                throw ValidationException::withMessages(['items' => __('Invalid receipt line selected.')]);
            }
            foreach ($receiptLines as $line) {
                if ($line->purchaseReceipt->status !== 'posted' || (int) $line->purchaseReceipt->purchaseOrder->supplier_id !== $supplierId) {
                    throw ValidationException::withMessages(['items' => __('Invalid receipt line selected.')]);
                }
            }
            $receiptIds = $receiptLines->pluck('purchase_receipt_id')->unique();
            $orderIds = $receiptLines->pluck('purchase_order_id')->unique();

            $return = new SupplierReturn([
                'purchase_receipt_id' => $receiptIds->count() === 1 ? $receiptIds->first() : null,
                'purchase_order_id' => $orderIds->count() === 1 ? $orderIds->first() : null,
                'supplier_id' => $supplierId, 'location_id' => $locationId,
                'return_date' => now()->toDateString(), 'reason' => trim($data['reason']), 'total_amount' => 0,
                'credit_amount' => 0, 'idempotency_key' => $data['idempotency_key'], 'payload_fingerprint' => $fingerprint,
                'created_by' => $actor->id,
            ]);
            $return->uuid = (string) Str::uuid7();
            $return->return_number = app(DocumentNumberService::class)->allocate($locationId, 'SRT', $return->uuid);
            $return->save();

            $total = BigDecimal::zero();
            $credit = BigDecimal::zero();
            $targetVariantIds = collect($items)->pluck('variant_id')->filter()->map(fn ($id): int => (int) $id)->unique();
            $tracePairs = $targetVariantIds->isEmpty() ? collect() : DB::table('inventory_size_allocation_items as allocation_items')
                ->join('inventory_size_allocations as allocations', 'allocations.id', '=', 'allocation_items.allocation_id')
                ->where('allocations.status', 'posted')->whereIn('allocation_items.variant_id', $targetVariantIds)
                ->whereIn('allocations.source_variant_id', $receiptLines->pluck('purchaseOrderItem.variant_id')->unique())
                ->get(['allocations.source_variant_id', 'allocation_items.variant_id'])
                ->mapWithKeys(fn (object $row): array => [$row->source_variant_id.':'.$row->variant_id => true]);
            foreach ($items as $input) {
                $line = $receiptLines[$input['purchase_receipt_item_id']];
                $inventoryVariantId = (int) ($input['variant_id'] ?? $line->purchaseOrderItem->variant_id);
                if ($inventoryVariantId !== (int) $line->purchaseOrderItem->variant_id
                    && ! $tracePairs->has($line->purchaseOrderItem->variant_id.':'.$inventoryVariantId)) {
                    throw ValidationException::withMessages(['items' => __('Invalid receipt line selected.')]);
                }
                $quantity = (string) BigDecimal::of($input['quantity'])->toScale(4);
                $returned = (string) DB::table('supplier_return_items')->where('purchase_receipt_item_id', $line->id)->sum('quantity');
                if (BigDecimal::of($returned)->plus($quantity)->isGreaterThan($line->quantity)) {
                    throw ValidationException::withMessages(['items' => __('supplier_returns.exceeds_received')]);
                }
                $balance = StockBalance::where('variant_id', $inventoryVariantId)
                    ->where('location_id', $locationId)->lockForUpdate()->firstOrFail();
                if (BigDecimal::of($quantity)->isGreaterThan($balance->quantity_available)) {
                    throw ValidationException::withMessages(['items' => __('supplier_returns.exceeds_stock')]);
                }
                $pricing = app(PurchaseLinePricing::class)->allocate($line->purchaseOrderItem->commercial_snapshot, $quantity,
                    $line->unit_cost, $line->purchaseOrderItem->quantity, $this->returnedForOrderLine($line));
                $returnItem = new SupplierReturnItem([
                    'purchase_receipt_item_id' => $line->id, 'variant_id' => $inventoryVariantId, 'quantity' => $quantity,
                    'subtotal' => $pricing['subtotal'], 'discount_amount' => $pricing['discount_amount'],
                    'tax_amount' => $pricing['tax_amount'], 'line_total' => $pricing['line_total'],
                ]);
                $returnItem->uuid = (string) Str::uuid7();
                $return->items()->save($returnItem);

                $adjustmentUuid = (string) Str::uuid7();
                app(InventoryAdjustmentDrafts::class)->save($actor, [
                    'uuid' => $adjustmentUuid, 'variant_id' => $returnItem->variant_id, 'location_id' => $locationId,
                    'observed_on_hand' => $balance->quantity_on_hand, 'observed_reserved' => $balance->quantity_reserved,
                    'physical_quantity' => (string) BigDecimal::of($balance->quantity_on_hand)->minus($quantity)->toScale(4),
                    'reason' => __('Return to Supplier').': '.$return->return_number, 'notes' => $return->reason,
                ]);
                $adjustment = app(InventoryAdjustmentLifecycle::class)->post($actor, InventoryAdjustment::where('uuid', $adjustmentUuid)->firstOrFail());
                $returnItem->update(['inventory_adjustment_id' => $adjustment->id]);
                $total = $total->plus($pricing['line_total']);
                $credit = $credit->plus($this->creditPostedBills($return, $returnItem, $line, $quantity));
            }
            $return->update(['total_amount' => (string) $total->toScale(4), 'credit_amount' => (string) $credit->toScale(4)]);
            app(AuditLogger::class)->record('supplier_return_posted', actor: $actor, metadata: ['supplier_return_id' => $return->id, 'purchase_receipt_id' => $receiptId, 'owner_location_id' => $locationId]);

            return $return->load('items.purchaseReceiptItem.purchaseOrderItem.variant');
        }, attempts: 3);
    }

    private function returnedForOrderLine(PurchaseReceiptItem $line): string
    {
        return (string) DB::table('supplier_return_items as returns')->join('purchase_receipt_items as receipts', 'receipts.id', '=', 'returns.purchase_receipt_item_id')
            ->where('receipts.purchase_order_item_id', $line->purchase_order_item_id)->sum('returns.quantity');
    }

    private function creditPostedBills(SupplierReturn $return, SupplierReturnItem $returnItem, PurchaseReceiptItem $line, string $quantity): BigDecimal
    {
        $remaining = BigDecimal::of($quantity);
        $credit = BigDecimal::zero();
        $matches = DB::table('vendor_bill_receipt_matches as matches')->join('vendor_bill_items as items', 'items.id', '=', 'matches.vendor_bill_item_id')
            ->join('vendor_bills as bills', 'bills.id', '=', 'items.vendor_bill_id')->where('matches.purchase_receipt_item_id', $line->id)
            ->where('bills.status', 'posted')->orderBy('matches.id')->lockForUpdate()->get(['matches.matched_quantity', 'items.id as item_id', 'items.quantity as item_quantity', 'items.line_total', 'bills.id as bill_id']);
        foreach ($matches as $match) {
            if (! $remaining->isPositive()) {
                break;
            }
            $already = BigDecimal::of(DB::table('supplier_return_bill_credits')->where('purchase_receipt_item_id', $line->id)->where('vendor_bill_item_id', $match->item_id)->sum('quantity'));
            $available = BigDecimal::of($match->matched_quantity)->minus($already);
            if (! $available->isPositive()) {
                continue;
            }
            $applied = $remaining->isLessThan($available) ? $remaining : $available;
            $amount = BigDecimal::of($match->line_total)->multipliedBy($applied)->dividedBy($match->item_quantity, 4, RoundingMode::HalfUp);
            DB::table('supplier_return_bill_credits')->insert(['supplier_return_id' => $return->id, 'supplier_return_item_id' => $returnItem->id,
                'purchase_receipt_item_id' => $line->id, 'vendor_bill_id' => $match->bill_id, 'vendor_bill_item_id' => $match->item_id,
                'quantity' => (string) $applied->toScale(4), 'amount' => (string) $amount, 'created_at' => now(), 'updated_at' => now()]);
            $remaining = $remaining->minus($applied);
            $credit = $credit->plus($amount);
        }

        return $credit;
    }
}
