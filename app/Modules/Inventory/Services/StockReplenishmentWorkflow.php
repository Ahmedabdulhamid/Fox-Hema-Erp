<?php

namespace App\Modules\Inventory\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use App\Modules\StockTransfer\Models\StockTransfer;
use App\Modules\StockTransfer\Services\StockTransferAccess;
use App\Modules\StockTransfer\Services\StockTransferPermissions;
use Brick\Math\BigDecimal;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StockReplenishmentWorkflow
{
    public function approve(User $actor, int $requestId, int|float|string $approvedQuantity, ?string $notes = null): StockReplenishmentRequest
    {
        Validator::make(compact('approvedQuantity', 'notes'), [
            'approvedQuantity' => ['required', 'numeric', new WholeQuantity],
            'notes' => ['nullable', 'string', 'max:16000'],
        ])->validate();
        $quantity = app(PurchaseOrderCalculator::class)->decimal($approvedQuantity, 'approved_quantity');

        $request = DB::transaction(function () use ($actor, $requestId, $quantity, $notes): StockReplenishmentRequest {
            $request = StockReplenishmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            app(InventoryAccess::class)->authorize($actor, InventoryPermissions::REPLENISHMENT_REQUESTS_APPROVE, (int) $request->location_id);
            $this->assertPending($request);
            if (BigDecimal::of($quantity)->isGreaterThan($request->requested_quantity)) {
                throw ValidationException::withMessages(['approved_quantity' => __('pos.stock_requests.validation.approved_quantity_limit')]);
            }
            $request->forceFill([
                'status' => 'approved',
                'approved_quantity' => $quantity,
                'approval_notes' => filled($notes) ? trim($notes) : null,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            return $request->refresh();
        }, attempts: 3);

        $this->notifyRequester($request, approved: true);

        return $request;
    }

    public function reject(User $actor, int $requestId, string $reason): StockReplenishmentRequest
    {
        $validated = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:16000']])->validate();
        $request = DB::transaction(function () use ($actor, $requestId, $validated): StockReplenishmentRequest {
            $request = StockReplenishmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            app(InventoryAccess::class)->authorize($actor, InventoryPermissions::REPLENISHMENT_REQUESTS_REJECT, (int) $request->location_id);
            $this->assertPending($request);
            $request->forceFill([
                'status' => 'rejected',
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => trim($validated['reason']),
            ])->save();

            return $request->refresh();
        }, attempts: 3);

        $this->notifyRequester($request, approved: false);

        return $request;
    }

    public function linkTransfer(User $actor, int $requestId, int $transferId): StockReplenishmentRequest
    {
        return DB::transaction(function () use ($actor, $requestId, $transferId): StockReplenishmentRequest {
            $request = StockReplenishmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            app(InventoryAccess::class)->authorize($actor, InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW, (int) $request->location_id);
            if (! in_array($request->status, ['approved', 'fulfilled'], true)) {
                throw ValidationException::withMessages(['transfer' => __('pos.stock_requests.validation.approved_only')]);
            }

            $transfer = StockTransfer::query()->whereKey($transferId)->lockForUpdate()->firstOrFail();
            app(StockTransferAccess::class)->authorizeTransfer($actor, StockTransferPermissions::VIEW, $transfer);
            if ((int) $transfer->to_location_id !== (int) $request->location_id
                || ! $transfer->items()->where('variant_id', $request->variant_id)->exists()) {
                throw ValidationException::withMessages(['transfer' => __('pos.stock_requests.validation.transfer_mismatch')]);
            }

            try {
                $request->stockTransfers()->attach($transfer->id, ['linked_by' => $actor->id]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['transfer' => __('pos.stock_requests.validation.transfer_already_linked')]);
            }

            app(StockReplenishmentFulfillment::class)->reconcileRequest($request);

            return $request->refresh()->load('stockTransfers');
        }, attempts: 3);
    }

    private function assertPending(StockReplenishmentRequest $request): void
    {
        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => __('pos.stock_requests.validation.pending_only')]);
        }
    }

    private function notifyRequester(StockReplenishmentRequest $request, bool $approved): void
    {
        $request->loadMissing('requestedBy');
        if (! $request->requestedBy instanceof User) {
            return;
        }
        Notification::make()
            ->title(__('pos.stock_requests.notifications.'.($approved ? 'approved_title' : 'rejected_title')))
            ->body(__('pos.stock_requests.notifications.'.($approved ? 'approved_body' : 'rejected_body'), [
                'product' => $request->product_name,
                'quantity' => $request->approved_quantity,
                'reason' => $request->rejection_reason,
            ]))
            ->sendToDatabase($request->requestedBy);
    }
}
