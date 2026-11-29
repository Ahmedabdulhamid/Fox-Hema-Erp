<?php

namespace App\Modules\Inventory\Services;

use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\StockTransfer\Models\StockTransfer;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class StockReplenishmentFulfillment
{
    public function reconcileTransfer(StockTransfer $transfer): void
    {
        StockReplenishmentRequest::query()
            ->whereHas('stockTransfers', fn ($query) => $query->whereKey($transfer->id))
            ->whereIn('status', ['approved', 'fulfilled'])
            ->orderBy('id')->each(fn (StockReplenishmentRequest $request) => $this->reconcileRequest($request));
    }

    public function reconcileRequest(StockReplenishmentRequest $request): void
    {
        $record = StockReplenishmentRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
        if (! in_array($record->status, ['approved', 'fulfilled'], true) || $record->approved_quantity === null) {
            return;
        }

        $received = DB::table('stock_replenishment_request_transfers as links')
            ->join('stock_transfers as transfers', 'transfers.id', '=', 'links.stock_transfer_id')
            ->join('stock_transfer_items as transfer_items', function ($join) use ($record): void {
                $join->on('transfer_items.stock_transfer_id', '=', 'transfers.id')
                    ->where('transfer_items.variant_id', '=', $record->variant_id);
            })
            ->join('stock_transfer_shipment_items as shipment_items', 'shipment_items.stock_transfer_item_id', '=', 'transfer_items.id')
            ->join('stock_transfer_receipt_items as receipt_items', 'receipt_items.stock_transfer_shipment_item_id', '=', 'shipment_items.id')
            ->join('stock_transfer_receipts as receipts', 'receipts.id', '=', 'receipt_items.stock_transfer_receipt_id')
            ->where('links.stock_replenishment_request_id', $record->id)
            ->where('transfers.to_location_id', $record->location_id)
            ->where('receipts.status', 'posted')
            ->sum('receipt_items.received_quantity');
        $isFulfilled = BigDecimal::of((string) $received)->isGreaterThanOrEqualTo($record->approved_quantity);

        if ($isFulfilled && $record->status !== 'fulfilled') {
            $record->forceFill(['status' => 'fulfilled', 'fulfilled_at' => now()])->save();
        }
    }
}
