<?php

namespace App\Modules\InventoryCosting\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleAccess;
use App\Modules\Inventory\Data\StockPostingCommand;
use App\Modules\Inventory\Enums\StockMovementType;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\InventoryPostingService;
use App\Modules\InventoryCosting\Models\FifoLayer;
use App\Modules\InventoryCosting\Models\FifoLayerConsumption;
use App\Modules\InventoryCosting\Models\InventoryCostEntry;
use App\Modules\InventoryCosting\Models\InventoryCostState;
use App\Modules\InventoryCosting\Models\InventoryStandardCost;
use App\Modules\InventoryCosting\Models\InventoryStandardCostRevision;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdjustmentValuationService
{
    private ?StockPostingCommand $authorizedCommand = null;

    private ?int $actorId = null;

    public function authorizesCommand(StockPostingCommand $command, User $actor): bool
    {
        return DB::transactionLevel() > 0 && $this->actorId === (int) $actor->id && $this->authorizedCommand === $command;
    }

    public function requiresAcquisitionCost(ProductVariant $variant, int $locationId, string $observedQuantity, string $physicalQuantity): bool
    {
        if (! BigDecimal::of($physicalQuantity)->isGreaterThan($observedQuantity)) {
            return false;
        }

        return $this->acquisitionCostRequirements(
            $variant->product->category_id,
            $locationId,
            [(int) $variant->id],
        )[(int) $variant->id] ?? false;
    }

    /**
     * @param  array<int>  $variantIds
     * @return array<int, bool>
     */
    public function acquisitionCostRequirements(?int $categoryId, int $locationId, array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_map('intval', $variantIds)));
        if ($variantIds === []) {
            return [];
        }

        $method = InventoryValuationSetting::where('category_id', $categoryId)->value('costing_method');
        if ($method === 'fifo') {
            return array_fill_keys($variantIds, true);
        }
        if ($method !== 'avco') {
            return array_fill_keys($variantIds, false);
        }

        $states = InventoryCostState::whereIn('variant_id', $variantIds)
            ->where('location_id', $locationId)
            ->get(['variant_id', 'on_hand_qty', 'total_value', 'avg_cost'])
            ->keyBy('variant_id');
        $requirements = [];
        foreach ($variantIds as $variantId) {
            $state = $states->get($variantId);
            $requirements[$variantId] = $state === null
                || (BigDecimal::of($state->on_hand_qty)->isZero()
                    && BigDecimal::of($state->total_value)->isZero()
                    && BigDecimal::of($state->avg_cost)->isZero());
        }

        return $requirements;
    }

    public function post(InventoryAdjustment $adjustment, User $actor): StockMovement
    {
        $this->assertTransaction();
        abort_unless(app(ModuleAccess::class)->isActive('inventory_costing'), 403);
        $adjustment->loadMissing('variant.product', 'location');
        $opening = BigDecimal::of($adjustment->observed_on_hand);
        $difference = BigDecimal::of($adjustment->physical_quantity)->minus($opening);
        if ($adjustment->status !== 'draft' || $difference->isZero()) {
            $this->invalid('inventory.adjustments.validation.adjustment_not_eligible');
        }

        $context = $this->lockedContext($adjustment, $opening);
        $plan = $difference->isPositive()
            ? $this->positivePlan($adjustment, $context, $difference)
            : $this->negativePlan($context, $difference->negated());
        $command = new StockPostingCommand(
            $adjustment->variant,
            $adjustment->location,
            StockMovementType::Adjustment,
            (string) $difference->toScale(4),
            'inventory-adjustment:'.$adjustment->uuid.':post',
            reference: $adjustment,
            notes: $adjustment->reason,
            valuationUnitCost: $plan['unit_cost'],
        );
        $movement = $this->postCommand($command, $actor);
        if ($movement->inventoryCostEntry()->exists()) {
            $this->invalid('inventory.adjustments.validation.valuation_evidence_exists');
        }
        $entry = InventoryCostEntry::create([
            'stock_movement_id' => $movement->id,
            'method' => $context['method'],
            'entry_type' => 'adjustment',
            'quantity' => $movement->quantity,
            'unit_cost' => $plan['unit_cost'],
            'total_cost' => $plan['signed_value'],
            'standard_cost_revision_id' => $context['revision']?->id,
        ]);
        foreach ($plan['parts'] as $part) {
            FifoLayerConsumption::create($part + ['cost_entry_id' => $entry->id]);
        }
        if ($context['method'] === 'fifo' && $difference->isPositive()) {
            DB::table('fifo_layers')->insert([
                'uuid' => (string) Str::uuid7(),
                'variant_id' => $adjustment->variant_id,
                'stock_movement_id' => $movement->id,
                'quantity' => (string) $difference->toScale(4),
                'remaining_qty' => (string) $difference->toScale(4),
                'unit_cost' => $plan['unit_cost'],
                'received_at' => now(),
                'initial_value' => $plan['signed_value'],
                'remaining_value' => $plan['signed_value'],
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        foreach ($context['layers'] as $layer) {
            if ($layer->isDirty('remaining_qty')) {
                app(FifoLayerValue::class)->persist($layer);
            }
        }
        $context['state']->fill($plan['state'])->save();

        return $movement;
    }

    public function reverse(InventoryAdjustment $adjustment, User $actor, string $reason): StockMovement
    {
        $this->assertTransaction();
        abort_unless(app(ModuleAccess::class)->isActive('inventory_costing'), 403);
        $adjustment->loadMissing('variant.product', 'location', 'stockMovement.inventoryCostEntry');
        $original = StockMovement::whereKey($adjustment->stock_movement_id)->lockForUpdate()->firstOrFail();
        $entry = InventoryCostEntry::where('stock_movement_id', $original->id)->lockForUpdate()->firstOrFail();
        if ($original->reference_type !== $adjustment->getMorphClass() || (int) $original->reference_id !== (int) $adjustment->id
            || $adjustment->status !== 'posted' || $adjustment->reversal_stock_movement_id !== null
            || StockMovement::where('variant_id', $adjustment->variant_id)->where('location_id', $adjustment->location_id)->latest('id')->lockForUpdate()->value('id') !== $original->id
            || InventoryCostEntry::whereHas('stockMovement', fn ($query) => $query->where('variant_id', $adjustment->variant_id)->where('location_id', $adjustment->location_id))->latest('id')->lockForUpdate()->value('id') !== $entry->id
            || StockMovement::where('reverses_movement_id', $original->id)->lockForUpdate()->exists()) {
            $this->invalid('inventory.adjustments.validation.reversal_activity_exists');
        }
        $balance = StockBalance::where('variant_id', $adjustment->variant_id)->where('location_id', $adjustment->location_id)->lockForUpdate()->firstOrFail();
        $state = InventoryCostState::where('variant_id', $adjustment->variant_id)->where('location_id', $adjustment->location_id)->lockForUpdate()->firstOrFail();
        if (! BigDecimal::of($state->on_hand_qty)->isEqualTo($balance->quantity_on_hand)) {
            $this->invalid('inventory.adjustments.validation.stock_valuation_mismatch');
        }
        $method = InventoryValuationSetting::where('category_id', $adjustment->variant->product->category_id)->lockForUpdate()->value('costing_method');
        if ($method !== $entry->method) {
            $this->invalid('inventory.adjustments.validation.costing_method_changed_after_posting');
        }
        $inverseQuantity = BigDecimal::of($original->quantity)->negated();
        $closingQuantity = BigDecimal::of($state->on_hand_qty)->plus($inverseQuantity);
        $closingValue = BigDecimal::of($state->total_value)->minus($entry->total_cost);
        if ($closingQuantity->isNegative() || $closingValue->isNegative()
            || ($closingQuantity->isZero() && ! $closingValue->isZero())) {
            $this->invalid('inventory.adjustments.validation.reversal_not_safe');
        }

        $layers = collect();
        if ($method === 'fifo') {
            $layers = $this->lockedLayers($adjustment);
            $this->assertLayers($layers, $state);
            if (BigDecimal::of($original->quantity)->isPositive()) {
                $layer = $layers->firstWhere('stock_movement_id', $original->id);
                if ($layer === null || ! BigDecimal::of($layer->remaining_qty)->isEqualTo($layer->quantity)) {
                    $this->invalid('inventory.adjustments.validation.fifo_layer_consumed');
                }
                app(FifoLayerValue::class)->consume($layer, BigDecimal::of($layer->quantity));
            } else {
                $consumptions = $entry->fifoLayerConsumptions()->with('fifoLayer')->lockForUpdate()->get();
                if ($consumptions->isEmpty()) {
                    $this->invalid('inventory.adjustments.validation.fifo_consumption_missing');
                }
                foreach ($consumptions as $consumption) {
                    $layer = $layers->firstWhere('id', $consumption->fifo_layer_id);
                    if ($layer === null) {
                        $this->invalid('inventory.adjustments.validation.fifo_layer_missing');
                    }
                    $next = BigDecimal::of($layer->remaining_qty)->plus($consumption->quantity);
                    if ($next->isGreaterThan($layer->quantity)) {
                        $this->invalid('inventory.adjustments.validation.fifo_layers_not_restorable');
                    }
                    $layer->remaining_qty = (string) $next->toScale(4);
                    if ($layer->initial_value !== null) {
                        $layer->remaining_value = (string) app(FifoLayerValue::class)->at($layer, $next)->toScale(4);
                    }
                }
            }
        }

        $command = new StockPostingCommand(
            $adjustment->variant,
            $adjustment->location,
            StockMovementType::Adjustment,
            (string) $inverseQuantity->toScale(4),
            'inventory-adjustment:'.$adjustment->uuid.':reverse',
            reference: $original,
            notes: $reason,
            reverses: $original,
            valuationUnitCost: $entry->unit_cost,
        );
        $movement = $this->postCommand($command, $actor);
        InventoryCostEntry::create([
            'stock_movement_id' => $movement->id,
            'method' => $entry->method,
            'entry_type' => 'adjustment',
            'quantity' => $movement->quantity,
            'unit_cost' => $entry->unit_cost,
            'total_cost' => (string) BigDecimal::of($entry->total_cost)->negated()->toScale(4),
            'standard_cost_revision_id' => $entry->standard_cost_revision_id,
            'reverses_cost_entry_id' => $entry->id,
        ]);
        foreach ($layers as $layer) {
            if ($layer->isDirty('remaining_qty')) {
                app(FifoLayerValue::class)->persist($layer);
            }
        }
        $state->fill([
            'on_hand_qty' => (string) $closingQuantity->toScale(4),
            'total_value' => (string) $closingValue->toScale(4),
            'avg_cost' => $closingQuantity->isZero() ? '0.000000' : (string) $closingValue->dividedBy($closingQuantity, 6, RoundingMode::HalfUp),
        ])->save();

        return $movement;
    }

    /** @return array{method: string, state: InventoryCostState, revision: ?InventoryStandardCostRevision, layers: Collection<int, FifoLayer>} */
    private function lockedContext(InventoryAdjustment $adjustment, BigDecimal $opening): array
    {
        $setting = InventoryValuationSetting::where('category_id', $adjustment->variant->product->category_id)->lockForUpdate()->first();
        $method = $setting?->costing_method;
        if (! in_array($method, ['standard', 'avco', 'fifo'], true)) {
            $this->invalid('inventory.adjustments.validation.costing_method_required');
        }
        if (InventoryCostState::where('variant_id', $adjustment->variant_id)->whereNull('location_id')->lockForUpdate()->exists()) {
            $this->invalid('inventory.adjustments.validation.legacy_valuation_reconcile');
        }
        $state = InventoryCostState::where('variant_id', $adjustment->variant_id)->where('location_id', $adjustment->location_id)->lockForUpdate()->first();
        if ($state === null && ! $opening->isZero()) {
            $this->invalid('inventory.adjustments.validation.location_valuation_missing');
        }
        $state ??= InventoryCostState::create(['variant_id' => $adjustment->variant_id, 'location_id' => $adjustment->location_id, 'on_hand_qty' => '0.0000', 'total_value' => '0.0000', 'avg_cost' => '0.000000']);
        if (! BigDecimal::of($state->on_hand_qty)->isEqualTo($opening) || BigDecimal::of($state->total_value)->isNegative()
            || BigDecimal::of($state->avg_cost)->isNegative() || ($opening->isZero() && ! BigDecimal::of($state->total_value)->isZero())) {
            $this->invalid('inventory.adjustments.validation.stock_valuation_mismatch');
        }
        if ($method === 'avco' && ! $this->hasValidAverage($state)) {
            $this->invalid('inventory.adjustments.validation.avco_inconsistent');
        }
        $last = InventoryCostEntry::whereHas('stockMovement', fn ($query) => $query->where('variant_id', $adjustment->variant_id)->where('location_id', $adjustment->location_id))->latest('id')->lockForUpdate()->first();
        if ($last !== null && $last->method !== $method) {
            $this->invalid('inventory.adjustments.validation.costing_method_changed');
        }
        $revision = $method === 'standard' ? $this->standardRevision($adjustment) : null;
        if ($revision !== null && ! $this->value($opening, $revision->new_cost)->isEqualTo($state->total_value)) {
            $this->invalid('inventory.adjustments.validation.standard_cost_revaluation_required');
        }
        $layers = $method === 'fifo' ? $this->lockedLayers($adjustment) : collect();
        if ($method === 'fifo') {
            $this->assertLayers($layers, $state);
        }

        return compact('method', 'state', 'revision', 'layers');
    }

    private function positivePlan(InventoryAdjustment $adjustment, array $context, BigDecimal $quantity): array
    {
        $state = $context['state'];
        $openingQuantity = BigDecimal::of($state->on_hand_qty);
        $openingValue = BigDecimal::of($state->total_value);
        $explicit = $adjustment->acquisition_unit_cost;
        if ($context['method'] === 'standard') {
            $unitCost = $context['revision']->new_cost;
            $closingValue = $this->value($openingQuantity->plus($quantity), $unitCost);
            $value = $closingValue->minus($openingValue);
        } elseif ($context['method'] === 'avco') {
            $hasAverage = $openingQuantity->isPositive() && BigDecimal::of($state->avg_cost)->isPositive();
            $unitCost = $hasAverage ? $state->avg_cost : $this->explicitCost($explicit);
            $value = $this->value($quantity, $unitCost);
            $closingValue = $openingValue->plus($value);
        } else {
            $unitCost = $this->explicitCost($explicit);
            $value = $this->value($quantity, $unitCost);
            $closingValue = $openingValue->plus($value);
        }
        $closingQuantity = $openingQuantity->plus($quantity);

        return $this->plan($context, $unitCost, $value, $closingQuantity, $closingValue);
    }

    private function negativePlan(array $context, BigDecimal $quantity): array
    {
        $state = $context['state'];
        $openingQuantity = BigDecimal::of($state->on_hand_qty);
        $openingValue = BigDecimal::of($state->total_value);
        if ($quantity->isGreaterThan($openingQuantity)) {
            $this->invalid('inventory.adjustments.validation.adjustment_exceeds_valuation');
        }
        $closingQuantity = $openingQuantity->minus($quantity);
        $parts = [];
        if ($context['method'] === 'fifo') {
            $remaining = $quantity;
            $value = BigDecimal::zero();
            foreach ($context['layers'] as $layer) {
                if ($remaining->isZero()) {
                    break;
                }
                $available = BigDecimal::of($layer->remaining_qty);
                if ($available->isZero()) {
                    continue;
                }
                $used = $remaining->isLessThan($available) ? $remaining : $available;
                $partValue = app(FifoLayerValue::class)->consume($layer, $used);
                $parts[] = ['fifo_layer_id' => $layer->id, 'quantity' => (string) $used->toScale(4), 'unit_cost' => $layer->unit_cost, 'total_cost' => (string) $partValue->toScale(4)];
                $value = $value->plus($partValue);
                $remaining = $remaining->minus($used);
            }
            if (! $remaining->isZero()) {
                $this->invalid('inventory.adjustments.validation.fifo_layers_insufficient');
            }
            $unitCost = (string) $value->dividedBy($quantity, 6, RoundingMode::HalfUp);
        } elseif ($context['method'] === 'standard') {
            $unitCost = $context['revision']->new_cost;
            $value = $openingValue->minus($this->value($closingQuantity, $unitCost));
        } else {
            if (! BigDecimal::of($state->avg_cost)->isPositive()) {
                $this->invalid('inventory.adjustments.validation.avco_average_required');
            }
            $unitCost = $state->avg_cost;
            $value = $closingQuantity->isZero() ? $openingValue : $openingValue->multipliedBy($quantity)->dividedBy($openingQuantity, 4, RoundingMode::HalfUp);
        }
        $closingValue = $openingValue->minus($value);
        $plan = $this->plan($context, $unitCost, $value->negated(), $closingQuantity, $closingValue);
        $plan['parts'] = $parts;

        return $plan;
    }

    private function plan(array $context, string $unitCost, BigDecimal $signedValue, BigDecimal $closingQuantity, BigDecimal $closingValue): array
    {
        if ($closingValue->isNegative() || ($closingQuantity->isZero() && ! $closingValue->isZero())) {
            $this->invalid('inventory.adjustments.validation.invalid_carrying_value');
        }
        $calculator = app(PurchaseOrderCalculator::class);

        return [
            'unit_cost' => $calculator->decimal($unitCost, 'valuation', 18, 6),
            'signed_value' => $this->signedValue($calculator, $signedValue),
            'parts' => [],
            'state' => [
                'on_hand_qty' => $calculator->decimal((string) $closingQuantity, 'on_hand_qty', 18, 4),
                'total_value' => $calculator->decimal((string) $closingValue, 'total_value'),
                'avg_cost' => $closingQuantity->isZero() ? '0.000000' : $calculator->decimal((string) $closingValue->dividedBy($closingQuantity, 6, RoundingMode::HalfUp), 'avg_cost', 18, 6),
            ],
        ];
    }

    private function standardRevision(InventoryAdjustment $adjustment): InventoryStandardCostRevision
    {
        $standard = InventoryStandardCost::where('variant_id', $adjustment->variant_id)->lockForUpdate()->first();
        $revisions = $standard?->revisions()->where('effective_at', '<=', now())->latest('effective_at')->latest('id')->lockForUpdate()->get();
        $revision = $revisions?->first();
        if ($revision === null || $revisions->filter(fn ($candidate): bool => $candidate->effective_at->equalTo($revision->effective_at))->pluck('new_cost')->unique()->count() !== 1
            || ! BigDecimal::of($revision->new_cost)->isPositive()) {
            $this->invalid('inventory.adjustments.validation.standard_cost_required');
        }

        return $revision;
    }

    private function explicitCost(?string $cost): string
    {
        if ($cost === null || ! preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $cost) || ! BigDecimal::of($cost)->isPositive()) {
            $this->invalid('inventory.adjustments.validation.acquisition_cost_required', 'acquisition_unit_cost');
        }

        return $cost;
    }

    private function lockedLayers(InventoryAdjustment $adjustment): Collection
    {
        return FifoLayer::where('variant_id', $adjustment->variant_id)
            ->whereHas('stockMovement', fn ($query) => $query->where('location_id', $adjustment->location_id))
            ->orderByRaw('COALESCE(available_at, received_at)')->orderBy('id')->lockForUpdate()->get();
    }

    private function assertLayers(Collection $layers, InventoryCostState $state): void
    {
        $quantity = BigDecimal::zero();
        $value = BigDecimal::zero();
        foreach ($layers as $layer) {
            $remaining = BigDecimal::of($layer->remaining_qty);
            if ($remaining->isNegative() || $remaining->isGreaterThan($layer->quantity) || ! BigDecimal::of($layer->unit_cost)->isPositive()) {
                $this->invalid('inventory.adjustments.validation.fifo_layers_invalid');
            }
            $quantity = $quantity->plus($remaining);
            $value = $value->plus(app(FifoLayerValue::class)->remaining($layer));
        }
        if (! $quantity->isEqualTo($state->on_hand_qty) || ! $value->isEqualTo($state->total_value)) {
            $this->invalid('inventory.adjustments.validation.fifo_valuation_mismatch');
        }
    }

    private function postCommand(StockPostingCommand $command, User $actor): StockMovement
    {
        if ($this->authorizedCommand !== null) {
            throw new \LogicException('Adjustment valuation command authorization cannot be nested.');
        }
        $this->authorizedCommand = $command;
        $this->actorId = (int) $actor->id;
        try {
            return app(InventoryPostingService::class)->post($command, $actor);
        } finally {
            $this->authorizedCommand = null;
            $this->actorId = null;
        }
    }

    private function value(BigDecimal $quantity, string $unitCost): BigDecimal
    {
        return $quantity->multipliedBy($unitCost)->toScale(4, RoundingMode::HalfUp);
    }

    private function signedValue(PurchaseOrderCalculator $calculator, BigDecimal $value): string
    {
        try {
            $magnitude = $calculator->decimal((string) ($value->isNegative() ? $value->negated() : $value), 'total_cost');
        } catch (ValidationException) {
            $this->invalid('inventory.adjustments.validation.invalid_signed_value');
        }

        return $value->isNegative() && ! BigDecimal::of($magnitude)->isZero() ? '-'.$magnitude : $magnitude;
    }

    private function hasValidAverage(InventoryCostState $state): bool
    {
        $quantity = BigDecimal::of($state->on_hand_qty);
        $value = BigDecimal::of($state->total_value);
        $average = BigDecimal::of($state->avg_cost);
        if ($quantity->isZero()) {
            return $value->isZero() && $average->isZero();
        }
        if ($quantity->isNegative() || $value->isNegative() || ! $average->isPositive()) {
            return false;
        }

        return $average->isEqualTo($value->dividedBy($quantity, 6, RoundingMode::HalfUp));
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Adjustment valuation requires the adjustment transaction.');
        }
    }

    private function invalid(string $message, string $attribute = 'valuation'): never
    {
        throw ValidationException::withMessages([$attribute => __($message)]);
    }
}
