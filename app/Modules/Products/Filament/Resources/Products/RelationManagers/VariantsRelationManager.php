<?php

namespace App\Modules\Products\Filament\Resources\Products\RelationManagers;

use App\Models\QuantityFormatter;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\ProductInventorySummary;
use App\Modules\Products\Filament\ProductMutation;
use App\Modules\Products\Filament\Resources\Products\Schemas\ProductVariantFields;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Services\ProductLifecycleManager;
use App\Modules\Products\Services\ProductsAccess;
use App\Modules\Products\Services\ProductVariantManager;
use App\Modules\Products\Services\UnallocatedVariantService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Reactive;

class VariantsRelationManager extends RelationManager
{
    protected static string $relationship = 'variants';

    /** @var array<string, mixed> */
    public array $variantEditorData = [];

    /** @var list<string> */
    public array $excludedVariantCombinationKeys = [];

    /** @var list<int> */
    public array $variantEditorKnownColorIds = [];

    /** @var list<int> */
    public array $variantEditorKnownSizeIds = [];

    /** @var array{unified: bool, shared: mixed}|null */
    #[Reactive]
    public ?array $pricingContext = null;

    public function mount(): void
    {
        parent::mount();
        $this->variantEditorData = $this->variantEditorDefaults();
        $this->refreshKnownVariantDimensions($this->variantEditorData['variants']);
    }

    public function usesUnifiedPrice(): bool
    {
        return $this->pricingContext['unified'] ?? (bool) $this->getOwnerRecord()->has_fixed_selling_price;
    }

    public function sharedSellingPrice(): mixed
    {
        return $this->pricingContext === null ? $this->getOwnerRecord()->sale_price : $this->pricingContext['shared'];
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Variants');
    }

    protected static function getModelLabel(): ?string
    {
        return __('Variant');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('view', $ownerRecord) ?? false;
    }

    public function variantEditor(Schema $schema): Schema
    {
        $variants = $this->variantEditorRows();
        $combinationKeys = array_map(
            fn (array $variant): string => ($variant['color_id'] ?? 'none').':'.($variant['size_id'] ?? 'none'),
            $variants,
        );

        return $schema->statePath('variantEditorData')->components(ProductVariantFields::matrix(
            existingCombinationKeys: $combinationKeys,
            existingVariants: $variants,
            excludedCombinationKeys: $this->excludedVariantCombinationKeys,
            knownColorIds: $this->variantEditorKnownColorIds,
            knownSizeIds: $this->variantEditorKnownSizeIds,
            product: $this->getOwnerRecord(),
        ));
    }

    public function table(Table $table): Table
    {
        $variantEditorView = fn (): ViewContract => view('products.variant-editor', [
            'schema' => $this->getSchema('variantEditor'),
            'unallocatedVariants' => $this->unallocatedVariants(),
            'canSaveVariants' => app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.update')
                || app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.create'),
        ]);

        return $table->extraAttributes(['class' => 'fox-product-variants-table'])
            ->heading(__('Variants & inventory identities'))
            ->description(__('Unallocated pieces are separate inventory identities, not sellable size/color combinations.'))
            ->emptyStateHeading(__('Add the first sellable variant'))
            ->emptyStateDescription(__('Create a dimensionless variant for a simple product, or size/color variants for a variable product.'))
            ->emptyState($variantEditorView)
            ->content($variantEditorView)
            ->headerActions([
                ActionGroup::make([
                    Action::make('enableUnallocated')->label(__('Enable unallocated receiving'))->requiresConfirmation()
                        ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.create')
                            && ! $this->getOwnerRecord()->variants()->whereNotNull('unallocated_product_id')->exists())
                        ->action(function (): void {
                            ProductMutation::run(fn () => app(UnallocatedVariantService::class)->ensure(auth()->user(), $this->getOwnerRecord()));
                            Notification::make()->success()->title(__('Unallocated receiving enabled'))->send();
                        }),
                    Action::make('productInventory')->label(__('Product Inventory'))->modalSubmitAction(false)->slideOver()->modalWidth('5xl')
                        ->visible(fn (): bool => app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::BALANCES))
                        ->modalContent(fn () => view('components.product-inventory-summary', app(ProductInventorySummary::class)->forProduct(auth()->user(), $this->getOwnerRecord()))),
                ])->label(__('Actions'))->icon('heroicon-m-ellipsis-vertical')->button(),
            ])->paginated(false);
    }

    public function saveVariantEditor(): void
    {
        $state = $this->getSchema('variantEditor')?->getState() ?? [];
        $rows = $state['variants'] ?? [];
        $product = $this->getOwnerRecord();

        ProductMutation::run(fn () => DB::transaction(function () use ($product, $rows, $state): void {
            if (! is_array($rows)) {
                throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
            }

            $existing = $product->variants()->whereNull('unallocated_product_id')->get()->keyBy('id');
            $existingColors = $existing->pluck('color_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
            $existingSizes = $existing->pluck('size_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
            $selectedColors = self::selectedIds($state['color_ids'] ?? []);
            $selectedSizes = self::selectedIds($state['size_ids'] ?? []);
            $submittedExisting = [];
            $newVariants = [];
            $combinationKeys = [];

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
                }

                $variantId = $row['variant_id'] ?? null;
                if (filled($variantId)) {
                    if (! ctype_digit((string) $variantId) || ! $existing->has((int) $variantId) || isset($submittedExisting[(int) $variantId])) {
                        throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
                    }
                    $variant = $existing->get((int) $variantId);
                    $submittedExisting[(int) $variantId] = true;
                    $changes = array_filter(
                        Arr::only($row, ['sale_price', 'has_custom_sale_price', 'cost_price']),
                        fn (mixed $value, string $field): bool => self::variantFieldChanged($variant, $field, $value),
                        ARRAY_FILTER_USE_BOTH,
                    );
                    if ($changes !== []) {
                        app(ProductVariantManager::class)->save(auth()->user(), $product, $changes, $variant);
                    }

                    if (array_key_exists('is_active', $row) && self::booleanValue($row['is_active']) !== (bool) $variant->is_active) {
                        if (self::booleanValue($row['is_active'])) {
                            app(ProductLifecycleManager::class)->reactivateVariant(auth()->user(), $variant);
                        } else {
                            app(ProductLifecycleManager::class)->archiveVariant(auth()->user(), $variant);
                        }
                    }

                    continue;
                }

                $colorId = filled($row['color_id'] ?? null) ? (int) $row['color_id'] : null;
                $sizeId = filled($row['size_id'] ?? null) ? (int) $row['size_id'] : null;
                $key = ($colorId ?? 'none').':'.($sizeId ?? 'none');
                $addsColor = $colorId !== null && ! in_array($colorId, $existingColors, true);
                $addsSize = $sizeId !== null && ! in_array($sizeId, $existingSizes, true);
                if ((! $addsColor && ! $addsSize)
                    || ($colorId !== null && ! in_array($colorId, $selectedColors, true))
                    || ($sizeId !== null && ! in_array($sizeId, $selectedSizes, true))
                    || isset($combinationKeys[$key])) {
                    throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
                }

                $combinationKeys[$key] = true;
                $newVariant = Arr::only($row, ['color_id', 'size_id', 'sale_price', 'has_custom_sale_price', 'cost_price', 'is_active']);
                if (array_key_exists('is_active', $newVariant)) {
                    $newVariant['is_active'] = self::booleanValue($newVariant['is_active']);
                }
                $newVariants[] = $newVariant;
            }

            if ($existing->isEmpty() && $rows === [] && $selectedColors === [] && $selectedSizes === []) {
                $newVariants[] = Arr::only($state, ['sale_price', 'cost_price', 'is_active']);
            }

            $removedVariants = $existing->reject(fn (ProductVariant $variant, int|string $id): bool => isset($submittedExisting[(int) $id]));
            foreach ($removedVariants as $variant) {
                $colorWasRemoved = $variant->color_id !== null && ! in_array((int) $variant->color_id, $selectedColors, true);
                $sizeWasRemoved = $variant->size_id !== null && ! in_array((int) $variant->size_id, $selectedSizes, true);
                if (! $colorWasRemoved && ! $sizeWasRemoved) {
                    throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
                }

                if (! app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.delete')) {
                    $permissionError = __('product_lifecycle.blockers.dimension_delete_permission');
                    $errors = [];
                    if ($colorWasRemoved) {
                        $errors['color_ids'] = [$permissionError];
                    }
                    if ($sizeWasRemoved) {
                        $errors['size_ids'] = [$permissionError];
                    }

                    throw ValidationException::withMessages($errors);
                }

                $blockers = app(ProductLifecycleManager::class)->variantDeletionBlockers($variant);
                if ($blockers !== []) {
                    $removalErrors = [__('product_lifecycle.blockers.dimension_removal'), ...$blockers];
                    $errors = [];
                    if ($colorWasRemoved) {
                        $errors['color_ids'] = $removalErrors;
                    }
                    if ($sizeWasRemoved) {
                        $errors['size_ids'] = $removalErrors;
                    }

                    throw ValidationException::withMessages($errors);
                }
            }

            foreach ($removedVariants as $variant) {
                app(ProductLifecycleManager::class)->deleteVariant(auth()->user(), $variant);
            }

            if ($newVariants !== []) {
                $created = app(ProductVariantManager::class)->createMissing(auth()->user(), $product, $newVariants);
                if ($created->count() !== count($newVariants)) {
                    throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
                }
            }
        }), 'variantEditorData');

        $this->variantEditorData = $this->variantEditorDefaults();
        $this->excludedVariantCombinationKeys = [];
        $this->refreshKnownVariantDimensions($this->variantEditorData['variants']);
        Notification::make()->title(__('product_lifecycle.variants_saved'))->success()->send();
    }

    /** @return list<array<string, mixed>> */
    private function variantEditorRows(): array
    {
        $columns = ['id', 'product_id', 'color_id', 'size_id', 'sale_price', 'has_custom_sale_price', 'is_active'];
        $canViewReferenceCost = app(ProductsAccess::class)->referenceCost(auth()->user());
        if ($canViewReferenceCost) {
            $columns[] = 'cost_price';
        }

        return $this->getOwnerRecord()->variants()
            ->whereNull('unallocated_product_id')
            ->with(['color:id,name,hex_code', 'size:id,name'])
            ->orderBy('id')
            ->get($columns)
            ->map(fn (ProductVariant $variant): array => [
                'variant_id' => $variant->getKey(),
                'color_id' => $variant->color_id,
                'size_id' => $variant->size_id,
                'color_name' => $variant->color?->name ?? __('No color'),
                'color_hex' => $variant->color?->hex_code,
                'size_name' => $variant->size?->name ?? __('No size'),
                'sale_price' => QuantityFormatter::formatInput($variant->sale_price),
                'has_custom_sale_price' => $variant->has_custom_sale_price,
                ...($canViewReferenceCost ? ['cost_price' => QuantityFormatter::formatInput($variant->cost_price)] : []),
                'is_active' => $variant->is_active,
            ])->all();
    }

    /** @return array<string, mixed> */
    private function variantEditorDefaults(): array
    {
        $variants = $this->variantEditorRows();

        return [
            'color_ids' => array_values(array_unique(array_filter(array_column($variants, 'color_id')))),
            'size_ids' => array_values(array_unique(array_filter(array_column($variants, 'size_id')))),
            'sale_price' => $this->sharedSellingPrice() ?? '0',
            'cost_price' => null,
            'is_active' => true,
            'variant_count' => count($variants),
            'variants' => $variants,
        ];
    }

    private function refreshKnownVariantDimensions(array $variants): void
    {
        $this->variantEditorKnownColorIds = array_values(array_unique(array_filter(array_map(
            fn (array $variant): ?int => filled($variant['color_id'] ?? null) ? (int) $variant['color_id'] : null,
            $variants,
        ))));
        $this->variantEditorKnownSizeIds = array_values(array_unique(array_filter(array_map(
            fn (array $variant): ?int => filled($variant['size_id'] ?? null) ? (int) $variant['size_id'] : null,
            $variants,
        ))));
    }

    /** @return list<ProductVariant> */
    private function unallocatedVariants(): array
    {
        return $this->getOwnerRecord()->variants()
            ->whereNotNull('unallocated_product_id')
            ->withSum('stockBalances', 'quantity_on_hand')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** @return list<int> */
    private static function selectedIds(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        } elseif (is_int($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $ids = array_map(
            fn (int|string $id): int => (int) $id,
            array_filter($value, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))),
        );

        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));
    }

    private static function booleanValue(mixed $value): bool
    {
        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null || $boolean === null) {
            throw ValidationException::withMessages(['variants' => __('product_lifecycle.invalid_variant_data')]);
        }

        return $boolean;
    }

    private static function variantFieldChanged(ProductVariant $variant, string $field, mixed $value): bool
    {
        $current = $variant->getAttribute($field);
        if ($field === 'has_custom_sale_price') {
            return (bool) $value !== (bool) $current;
        }

        if (in_array($field, ['sale_price', 'cost_price'], true)) {
            return self::normalizeDecimalForComparison($value) !== self::normalizeDecimalForComparison($current);
        }

        return $value === null ? $current !== null : (string) $value !== (string) $current;
    }

    private static function normalizeDecimalForComparison(mixed $value): mixed
    {
        if ((! is_string($value) && ! is_int($value))
            || ! preg_match('/^[+-]?\d+(?:\.\d+)?$/D', (string) $value)) {
            return $value;
        }

        return QuantityFormatter::formatInput($value);
    }
}
