<?php

namespace App\Modules\POS\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\ReplenishmentNotificationRecipients;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StockReplenishmentRequests
{
    public function create(
        User $actor,
        int $sessionId,
        int $variantId,
        int|float|string $requestedQuantity,
        ?string $notes,
        string $idempotencyKey,
    ): StockReplenishmentRequest {
        Validator::make([
            'requested_quantity' => $requestedQuantity,
            'notes' => $notes,
            'idempotency_key' => $idempotencyKey,
        ], [
            'requested_quantity' => ['required', 'integer', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:16000'],
            'idempotency_key' => ['required', 'uuid'],
        ], [
            'requested_quantity.required' => __('pos.validation.whole_quantity'),
            'requested_quantity.integer' => __('pos.validation.whole_quantity'),
            'requested_quantity.gt' => __('pos.validation.whole_quantity'),
        ])->validate();

        $quantity = app(PurchaseOrderCalculator::class)->decimal($requestedQuantity, 'requested_quantity');
        $idempotencyKey = strtolower($idempotencyKey);

        return DB::transaction(function () use ($actor, $sessionId, $variantId, $quantity, $notes, $idempotencyKey): StockReplenishmentRequest {
            $session = PosSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            app(PosAccess::class)->authorize($actor, PosPermissions::CHECKOUT, (int) $session->location_id);
            if ((int) $session->opened_by !== (int) $actor->id || $session->status !== 'open'
                || $session->closing_started_at !== null || $session->closed_at !== null) {
                throw ValidationException::withMessages([
                    'stock_request' => __('pos.stock_requests.validation.open_shift_required'),
                ]);
            }

            $existing = StockReplenishmentRequest::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                $this->assertReplayMatches($existing, $actor, (int) $session->location_id, $variantId, $quantity, $notes);

                return $existing;
            }

            $variant = ProductVariant::query()
                ->whereKey($variantId)
                ->where('is_active', true)
                ->whereNull('unallocated_product_id')
                ->whereHas('product', fn (Builder $product): Builder => $product
                    ->where('is_active', true)->where('status', 'active'))
                ->with([
                    'product.images' => fn ($images) => $images->whereNull('product_variant_id')->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order'),
                    'size:id,name',
                    'color:id,name',
                    'images' => fn ($images) => $images->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order'),
                ])
                ->lockForUpdate()
                ->firstOrFail();

            $availableQuantity = DB::table('stock_balances')
                ->where('variant_id', $variant->id)
                ->where('location_id', $session->location_id)
                ->lockForUpdate()
                ->value('quantity_available') ?? '0.0000';

            $request = StockReplenishmentRequest::query()->create([
                'location_id' => $session->location_id,
                'variant_id' => $variant->id,
                'requested_by' => $actor->id,
                'idempotency_key' => $idempotencyKey,
                'product_name' => $variant->product->name,
                'variant_image_path' => $variant->images->first()?->path,
                'product_image_path' => $variant->product->images->first()?->path,
                'color' => $variant->color?->name,
                'size' => $variant->size?->name,
                'available_quantity' => $availableQuantity,
                'requested_quantity' => $quantity,
                'notes' => $notes,
                'requested_at' => now(),
                'status' => 'pending',
            ]);

            $this->notifyManagers($request);

            return $request;
        }, 3);
    }

    private function assertReplayMatches(
        StockReplenishmentRequest $existing,
        User $actor,
        int $locationId,
        int $variantId,
        string $quantity,
        ?string $notes,
    ): void {
        if ((int) $existing->requested_by !== (int) $actor->id
            || (int) $existing->location_id !== $locationId
            || (int) $existing->variant_id !== $variantId
            || $existing->requested_quantity !== $quantity
            || $existing->notes !== $notes) {
            throw ValidationException::withMessages([
                'stock_request' => __('pos.stock_requests.validation.duplicate_mismatch'),
            ]);
        }
    }

    private function notifyManagers(StockReplenishmentRequest $request): void
    {
        $recipients = app(ReplenishmentNotificationRecipients::class)->forLocation(
            (int) $request->location_id,
            InventoryPermissions::REPLENISHMENT_REQUESTS_LIST,
        );
        foreach ($recipients as $manager) {
            Notification::make()
                ->title(__('pos.stock_requests.notification_title'))
                ->body(__('pos.stock_requests.notification_body', [
                    'product' => $request->product_name,
                    'quantity' => $request->requested_quantity,
                ]))
                ->sendToDatabase($manager);
        }
    }
}
