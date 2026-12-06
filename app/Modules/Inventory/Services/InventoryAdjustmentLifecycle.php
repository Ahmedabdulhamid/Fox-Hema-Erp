<?php

namespace App\Modules\Inventory\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\InventoryCosting\Services\AdjustmentValuationService;
use App\Modules\POS\Rules\WholeQuantity;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InventoryAdjustmentLifecycle
{
    public function update(User $actor, InventoryAdjustment $adjustment, array $data): InventoryAdjustment
    {
        $this->authorize($actor, $adjustment);
        $values = Validator::make($data, [
            'physical_quantity' => ['required', new WholeQuantity(allowZero: true)],
            'acquisition_unit_cost' => ['nullable', 'regex:/^(?:0*[1-9]\d{0,11})(?:\.\d{1,6})?$/D'],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:8000'],
        ])->validate();

        return DB::transaction(function () use ($actor, $adjustment, $values): InventoryAdjustment {
            ModuleRegistryLock::acquire();
            $locked = InventoryAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $locked);
            $this->requireStatus($locked, 'draft');
            $locked->physical_quantity = (string) BigDecimal::of($values['physical_quantity'])->toScale(4);
            $locked->acquisition_unit_cost = filled($values['acquisition_unit_cost'] ?? null) ? (string) BigDecimal::of($values['acquisition_unit_cost'])->toScale(6) : null;
            $locked->reason = trim($values['reason']);
            $locked->notes = filled($values['notes'] ?? null) ? trim($values['notes']) : null;
            $locked->updated_by = $actor->id;
            $locked->payload_hash = $this->hash($locked);
            $locked->save();

            return $locked->refresh();
        }, attempts: 3);
    }

    public function cancel(User $actor, InventoryAdjustment $adjustment, string $reason): InventoryAdjustment
    {
        return $this->transition($actor, $adjustment, 'draft', function (InventoryAdjustment $locked) use ($actor, $reason): void {
            Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:255']])->validate();
            $locked->forceFill(['status' => 'cancelled', 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancellation_reason' => trim($reason)])->save();
        });
    }

    public function post(User $actor, InventoryAdjustment $adjustment): InventoryAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment): InventoryAdjustment {
            ModuleRegistryLock::acquire();
            $locked = InventoryAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $locked);
            if ($locked->status === 'posted') {
                return $locked;
            }
            $this->requireStatus($locked, 'draft');
            $balance = StockBalance::where('variant_id', $locked->variant_id)->where('location_id', $locked->location_id)->lockForUpdate()->firstOrFail();
            if (! BigDecimal::of($balance->quantity_on_hand)->isEqualTo($locked->observed_on_hand)
                || ! BigDecimal::of($balance->quantity_reserved)->isEqualTo($locked->observed_reserved)) {
                throw ValidationException::withMessages(['physical_quantity' => __('inventory.adjustments.validation.stock_changed')]);
            }
            if (BigDecimal::of($locked->physical_quantity)->isLessThan($balance->quantity_reserved)) {
                throw ValidationException::withMessages(['physical_quantity' => __('inventory.adjustments.validation.below_reserved')]);
            }
            $difference = BigDecimal::of($locked->physical_quantity)->minus($balance->quantity_on_hand);
            $movement = $difference->isZero() ? null : app(AdjustmentValuationService::class)->post($locked, $actor);
            if ($movement !== null && (! BigDecimal::of($balance->fresh()->quantity_on_hand)->isEqualTo($locked->physical_quantity)
                || ! BigDecimal::of($movement->quantity)->isEqualTo($difference))) {
                throw ValidationException::withMessages(['physical_quantity' => __('inventory.adjustments.validation.stock_changed')]);
            }
            $locked->forceFill(['status' => 'posted', 'posted_by' => $actor->id, 'posted_at' => now(), 'stock_movement_id' => $movement?->id])->save();

            return $locked->refresh();
        }, attempts: 3);
    }

    public function reverse(User $actor, InventoryAdjustment $adjustment, string $reason): InventoryAdjustment
    {
        return $this->transition($actor, $adjustment, 'posted', function (InventoryAdjustment $locked) use ($actor, $reason): void {
            Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:255']])->validate();
            $movement = $locked->stock_movement_id === null ? null : app(AdjustmentValuationService::class)->reverse($locked, $actor, trim($reason));
            $locked->forceFill(['status' => 'reversed', 'reversed_by' => $actor->id, 'reversed_at' => now(), 'reversal_reason' => trim($reason), 'reversal_stock_movement_id' => $movement?->id])->save();
        });
    }

    private function transition(User $actor, InventoryAdjustment $adjustment, string $status, callable $transition): InventoryAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment, $status, $transition): InventoryAdjustment {
            ModuleRegistryLock::acquire();
            $locked = InventoryAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $locked);
            $this->requireStatus($locked, $status);
            $transition($locked);

            return $locked->refresh();
        }, attempts: 3);
    }

    private function authorize(User $actor, InventoryAdjustment $adjustment): void
    {
        app(InventoryAccess::class)->authorize($actor, InventoryPermissions::BALANCES, (int) $adjustment->location_id);
        app(InventoryAccess::class)->authorize($actor, InventoryPermissions::POST, (int) $adjustment->location_id);
    }

    private function requireStatus(InventoryAdjustment $adjustment, string $status): void
    {
        if ($adjustment->status !== $status) {
            throw ValidationException::withMessages(['status' => __('inventory.adjustments.validation.invalid_status')]);
        }
    }

    private function hash(InventoryAdjustment $adjustment): string
    {
        return hash('sha256', json_encode([
            'variant_id' => $adjustment->variant_id,
            'location_id' => $adjustment->location_id,
            'observed_on_hand' => $adjustment->observed_on_hand,
            'observed_reserved' => $adjustment->observed_reserved,
            'physical_quantity' => $adjustment->physical_quantity,
            'acquisition_unit_cost' => $adjustment->acquisition_unit_cost,
            'reason' => $adjustment->reason,
            'notes' => $adjustment->notes,
            'created_by' => $adjustment->created_by,
        ], JSON_THROW_ON_ERROR));
    }
}
