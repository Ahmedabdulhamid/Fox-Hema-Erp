<?php

namespace App\Modules\Inventory\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\InventoryCosting\Services\AdjustmentValuationService;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BulkInventoryAdjustments
{
    /**
     * Reuses one-variant documents and their valuation lifecycle under a single outer transaction.
     *
     * @param  array{uuid: string, product_id: int, location_id: int, lines: array<int, array<string, mixed>>}  $snapshot
     * @param  array<int, array{selected?: bool, physical_quantity?: string, acquisition_unit_cost?: ?string}>  $entries
     * @return array<int, string>
     */
    public function save(User $actor, array $snapshot, array $entries, string $reason, ?string $notes, bool $post): array
    {
        $this->validateSubmission($actor, $snapshot, $entries, $reason, $notes);

        return DB::transaction(function () use ($actor, $snapshot, $entries, $reason, $notes, $post): array {
            ModuleRegistryLock::acquire();
            $references = [];
            $lines = $snapshot['lines'];
            ksort($lines);
            foreach ($lines as $variantId => $line) {
                $entry = $entries[$variantId] ?? [];
                $existing = InventoryAdjustment::where('uuid', $line['uuid'])->lockForUpdate()->first();
                if (! ($entry['selected'] ?? false)) {
                    if ($existing !== null && $existing->status === 'draft') {
                        $this->assertUnchanged($existing, $line);
                        app(InventoryAdjustmentLifecycle::class)->cancel($actor, $existing, __('inventory.bulk.excluded'));
                    }

                    continue;
                }
                ProductVariant::whereKey($variantId)->where('product_id', $snapshot['product_id'])->whereNull('unallocated_product_id')->firstOrFail();
                $values = ['physical_quantity' => $entry['physical_quantity'] ?? '',
                    'acquisition_unit_cost' => filled($entry['acquisition_unit_cost'] ?? null) ? $entry['acquisition_unit_cost'] : null,
                    'reason' => $reason, 'notes' => $notes];
                try {
                    Validator::make($values, [
                        'physical_quantity' => ['required', new WholeQuantity(allowZero: true)],
                        'acquisition_unit_cost' => ['nullable', 'regex:/^(?:0*[1-9]\d{0,11})(?:\.\d{1,6})?$/D'],
                    ], ['acquisition_unit_cost.regex' => __('inventory.bulk.invalid_cost')], [
                        'physical_quantity' => __('inventory.adjustments.ui.actual_quantity'),
                        'acquisition_unit_cost' => __('inventory.adjustments.ui.acquisition_cost'),
                    ])->validate();
                    if ($existing === null) {
                        app(InventoryAdjustmentDrafts::class)->save($actor, $values + $line + ['variant_id' => (int) $variantId, 'location_id' => $snapshot['location_id']]);
                        $existing = InventoryAdjustment::where('uuid', $line['uuid'])->firstOrFail();
                        $existing->forceFill(['batch_uuid' => $snapshot['uuid']])->save();
                    } else {
                        abort_unless($existing->batch_uuid === $snapshot['uuid'] && $existing->variant_id === (int) $variantId && $existing->location_id === $snapshot['location_id'], 409);
                        if (! in_array($existing->status, ['draft', 'posted'], true)) {
                            throw ValidationException::withMessages(['physical_quantity' => __('inventory.adjustments.validation.invalid_status')]);
                        }
                        $same = is_numeric($values['physical_quantity']) && BigDecimal::of($values['physical_quantity'])->isEqualTo($existing->physical_quantity)
                            && trim($reason) === $existing->reason && (filled($notes) ? trim($notes) : null) === $existing->notes
                            && (filled($values['acquisition_unit_cost']) ? (string) BigDecimal::of($values['acquisition_unit_cost'])->toScale(6) : null) === $existing->acquisition_unit_cost;
                        if (! $same) {
                            $this->assertUnchanged($existing, $line);
                            $existing = app(InventoryAdjustmentLifecycle::class)->update($actor, $existing, $values);
                        }
                        if ($existing->status !== 'posted') {
                            $balance = StockBalance::where('variant_id', $variantId)->where('location_id', $snapshot['location_id'])->lockForUpdate()->firstOrFail();
                            if (! BigDecimal::of($balance->quantity_on_hand)->isEqualTo($line['observed_on_hand'])
                                || ! BigDecimal::of($balance->quantity_reserved)->isEqualTo($line['observed_reserved'])) {
                                throw ValidationException::withMessages(['physical_quantity' => __('inventory.adjustments.validation.stock_changed')]);
                            }
                            if (BigDecimal::of($existing->physical_quantity)->isLessThan($balance->quantity_reserved)) {
                                throw ValidationException::withMessages(['physical_quantity' => __('inventory.adjustments.validation.below_reserved')]);
                            }
                        }
                    }
                    if ($post) {
                        $existing = app(InventoryAdjustmentLifecycle::class)->post($actor, $existing);
                    }
                    $references[] = $existing->display_reference;
                } catch (ValidationException $exception) {
                    $field = array_key_exists('acquisition_unit_cost', $exception->errors()) ? 'acquisition_unit_cost' : 'physical_quantity';
                    throw ValidationException::withMessages(['bulkEntries.'.$variantId.'.'.$field => collect($exception->errors())->flatten()->all()]);
                }
            }

            return $references;
        }, attempts: 3);
    }

    /**
     * Validate the editable form state without saving drafts or changing stock.
     *
     * @param  array{uuid: string, product_id: int, location_id: int, lines: array<int, array<string, mixed>>}  $snapshot
     * @param  array<int, array{selected?: bool, physical_quantity?: string, acquisition_unit_cost?: ?string}>  $entries
     */
    public function validateSubmission(User $actor, array $snapshot, array $entries, string $reason, ?string $notes): void
    {
        $access = app(InventoryAccess::class);
        $access->authorize($actor, InventoryPermissions::BALANCES, $snapshot['location_id']);
        $access->authorize($actor, InventoryPermissions::POST, $snapshot['location_id']);

        Validator::make(
            ['reason' => $reason, 'notes' => $notes, 'entries' => $entries],
            [
                'reason' => ['required', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:8000'],
                'entries' => ['required', 'array'],
                'entries.*' => ['required', 'array'],
                'entries.*.selected' => ['required', 'boolean'],
            ],
            ['reason.required' => __('inventory.bulk.reason_required')],
            [
                'reason' => __('inventory.adjustments.ui.reason'),
                'notes' => __('inventory.bulk.notes'),
                'entries.*.selected' => __('inventory.bulk.include'),
                'entries.*.physical_quantity' => __('inventory.adjustments.ui.actual_quantity'),
                'entries.*.acquisition_unit_cost' => __('inventory.adjustments.ui.acquisition_cost'),
            ],
        )->validate();

        $selected = collect($entries)->filter(fn (array $entry): bool => (bool) ($entry['selected'] ?? false));
        if ($selected->isEmpty()) {
            throw ValidationException::withMessages(['entries' => __('inventory.bulk.select_sizes')]);
        }
        if (array_diff(array_keys($entries), array_keys($snapshot['lines'])) !== []) {
            abort(422);
        }

        $variantIds = $selected->keys()->map(fn (int|string $id): int => (int) $id)->all();
        $validVariantIds = ProductVariant::whereIn('id', $variantIds)
            ->where('product_id', $snapshot['product_id'])
            ->whereNull('unallocated_product_id')
            ->pluck('id')
            ->map(fn (int|string $id): int => (int) $id);
        abort_unless($validVariantIds->count() === count($variantIds), 404);

        $physicalRules = [];
        $attributes = [
            'reason' => __('inventory.adjustments.ui.reason'),
            'notes' => __('Notes'),
        ];
        foreach ($selected as $variantId => $entry) {
            $physicalRules['entries.'.$variantId.'.physical_quantity'] = ['required', new WholeQuantity(allowZero: true)];
            $attributes['entries.'.$variantId.'.physical_quantity'] = __('inventory.adjustments.ui.actual_quantity');
        }
        Validator::make(['entries' => $entries], $physicalRules, [], $attributes)->validate();

        $categoryId = Product::select(['id', 'category_id'])->findOrFail($snapshot['product_id'])->category_id;
        $costRequirements = app(AdjustmentValuationService::class)->acquisitionCostRequirements(
            $categoryId === null ? null : (int) $categoryId,
            (int) $snapshot['location_id'],
            $variantIds,
        );
        $costRules = [];
        $costMessages = [
            'entries.*.acquisition_unit_cost.required' => __('inventory.adjustments.validation.acquisition_cost_required'),
            'entries.*.acquisition_unit_cost.regex' => __('inventory.bulk.invalid_cost'),
        ];
        $costAttributes = [];
        foreach ($selected as $variantId => $entry) {
            $cost = filled($entry['acquisition_unit_cost'] ?? null) ? $entry['acquisition_unit_cost'] : null;
            $requiresCost = ($costRequirements[$variantId] ?? false)
                && BigDecimal::of($entry['physical_quantity'])->isGreaterThan($snapshot['lines'][$variantId]['observed_on_hand']);
            $costRules['entries.'.$variantId.'.acquisition_unit_cost'] = [
                ...($requiresCost ? ['required'] : ['nullable']),
                'regex:/^(?:0*[1-9]\d{0,11})(?:\.\d{1,6})?$/D',
            ];
            $costAttributes['entries.'.$variantId.'.acquisition_unit_cost'] = __('inventory.adjustments.ui.acquisition_cost');
            $entries[$variantId]['acquisition_unit_cost'] = $cost;
        }
        Validator::make(['entries' => $entries], $costRules, $costMessages, $costAttributes)->validate();
    }

    /** @param array<string, mixed> $line */
    private function assertUnchanged(InventoryAdjustment $adjustment, array $line): void
    {
        if ($adjustment->status !== 'draft' || ! hash_equals($adjustment->payload_hash, (string) ($line['payload_hash'] ?? ''))) {
            throw ValidationException::withMessages(['bulkEntries' => __('inventory.adjustments.validation.identity_conflict')]);
        }
    }
}
