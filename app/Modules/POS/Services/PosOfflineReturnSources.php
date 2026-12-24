<?php

namespace App\Modules\POS\Services;

use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceDeliveryMatch;
use App\Modules\Sales\Services\SalesReturnQuantityService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PosOfflineReturnSources
{
    /**
     * @param  Collection<int, SalesInvoice>  $invoices
     * @return array<int, list<array{
     *     sales_delivery_item_id: int,
     *     sales_invoice_item_id: int,
     *     variant_id: int,
     *     quantity: string,
     *     sold_quantity: string,
     *     remaining: string,
     *     remaining_quantity: string,
     *     returned_quantity: string,
     *     unit_price: string,
     *     refundable_per_unit: string,
     *     refundable_amount: string,
     *     product_name: string,
     *     brand: ?string,
     *     color: ?string,
     *     size: ?string,
     *     sku: ?string,
     *     barcode: ?string,
     *     image: string,
     *     label: string
     * }>>
     */
    public function forInvoices(Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $matches = SalesInvoiceDeliveryMatch::query()
            ->whereHas('salesInvoiceItem', fn ($query) => $query->whereIn('sales_invoice_id', $invoices->pluck('id')->all()))
            ->whereHas('salesDeliveryItem.salesDelivery', fn ($query) => $query->where('status', 'posted'))
            ->select(['id', 'sales_invoice_item_id', 'sales_delivery_item_id', 'matched_quantity'])
            ->with([
                'salesInvoiceItem:id,sales_invoice_id,quantity,unit_price,line_total',
                'salesDeliveryItem:id,sales_order_id,sales_order_item_id,quantity',
                'salesDeliveryItem.salesOrderItem:id,variant_id',
                'salesDeliveryItem.salesOrderItem.variant:id,product_id,size_id,color_id,sku,barcode',
                'salesDeliveryItem.salesOrderItem.variant.size:id,name',
                'salesDeliveryItem.salesOrderItem.variant.color:id,name,hex_code',
                'salesDeliveryItem.salesOrderItem.variant.product:id,name,brand_id',
                'salesDeliveryItem.salesOrderItem.variant.product.brand:id,name',
                'salesDeliveryItem.salesOrderItem.variant.images' => fn ($query) => $query
                    ->where('disk', 'public')
                    ->orderByDesc('is_primary')
                    ->orderBy('sort_order')
                    ->select(['id', 'product_variant_id', 'disk', 'path', 'is_primary', 'sort_order']),
                'salesDeliveryItem.salesOrderItem.variant.product.images' => fn ($query) => $query
                    ->where('disk', 'public')
                    ->with('variant:id,product_id,color_id,unallocated_product_id')
                    ->orderByRaw('product_variant_id IS NULL DESC')
                    ->orderByDesc('is_primary')
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'is_primary', 'sort_order']),
            ])
            ->orderBy('id')
            ->get();
        $quantities = app(SalesReturnQuantityService::class)->quantities(
            $matches->pluck('sales_delivery_item_id')->unique()->values()->all(),
            lock: false,
        );
        $approvedAllocations = DB::table('sales_return_invoice_allocations as allocations')
            ->join('sales_return_items as items', 'items.id', '=', 'allocations.sales_return_item_id')
            ->join('sales_returns as returns', 'returns.id', '=', 'items.sales_return_id')
            ->whereIn('allocations.sales_invoice_delivery_match_id', $matches->modelKeys())
            ->where('returns.status', 'approved')
            ->selectRaw('allocations.sales_invoice_delivery_match_id as match_id, allocations.quantity');
        $postedAllocations = DB::table('sales_return_posted_allocations as allocations')
            ->join('sales_return_items as items', 'items.id', '=', 'allocations.sales_return_item_id')
            ->join('sales_returns as returns', 'returns.id', '=', 'items.sales_return_id')
            ->whereIn('allocations.sales_invoice_delivery_match_id', $matches->modelKeys())
            ->where('returns.status', 'posted')
            ->selectRaw('allocations.sales_invoice_delivery_match_id as match_id, allocations.quantity');
        $returnedByMatch = DB::query()
            ->fromSub($approvedAllocations->unionAll($postedAllocations), 'allocations')
            ->groupBy('match_id')
            ->selectRaw('match_id, SUM(quantity) as quantity')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->match_id => (string) $row->quantity]);
        $invoiceIds = $invoices->mapWithKeys(fn (SalesInvoice $invoice): array => [$invoice->id => true]);
        $lines = [];

        foreach ($matches as $match) {
            $invoiceId = (int) $match->salesInvoiceItem->sales_invoice_id;
            if (! isset($invoiceIds[$invoiceId])) {
                continue;
            }

            $deliveryItem = $match->salesDeliveryItem;
            $variant = $deliveryItem->salesOrderItem->variant;
            $invoiceItem = $match->salesInvoiceItem;
            $sold = BigDecimal::of($match->matched_quantity);
            $returned = BigDecimal::of($returnedByMatch->get((int) $match->id, '0.0000'));
            $matchRemaining = $sold->minus($returned);
            if ($matchRemaining->isNegative()) {
                throw new \LogicException('POS return allocations cannot exceed their invoice delivery match.');
            }
            $remaining = BigDecimal::min($quantities[$deliveryItem->id]['remaining'] ?? '0.0000', $matchRemaining);
            $invoiceQuantity = BigDecimal::of($invoiceItem->quantity);
            if (! $invoiceQuantity->isPositive()) {
                throw new \LogicException('Posted POS invoice lines must have a positive quantity.');
            }
            $unitRefund = BigDecimal::of($invoiceItem->line_total)
                ->dividedBy($invoiceQuantity, 4, RoundingMode::HalfUp);
            $lines[$invoiceId][] = [
                'sales_delivery_item_id' => (int) $deliveryItem->id,
                'sales_invoice_item_id' => (int) $match->sales_invoice_item_id,
                'variant_id' => (int) $variant->id,
                'quantity' => (string) $sold->toScale(4),
                'sold_quantity' => (string) $sold->toScale(4),
                'remaining' => (string) $remaining->toScale(4),
                'remaining_quantity' => (string) $remaining->toScale(4),
                'returned_quantity' => (string) $returned->toScale(4),
                'unit_price' => (string) $invoiceItem->unit_price,
                'refundable_per_unit' => (string) $unitRefund->toScale(4),
                'refundable_amount' => (string) $unitRefund->multipliedBy($remaining)->toScale(4, RoundingMode::HalfUp),
                'product_name' => $variant->product->name,
                'brand' => $variant->product->brand?->name,
                'color' => $variant->color?->name,
                'color_hex' => $variant->color?->hex_code,
                'size' => $variant->size?->name,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'image' => app(CommercialMedia::class)->variantUrl($variant),
                'label' => $variant->displayName(),
            ];
        }

        return $lines;
    }
}
