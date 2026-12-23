<?php

namespace App\Modules\StockTransfer\Filament\Resources\StockTransfers\Pages;

use App\Models\ColorPresentation;
use App\Models\QuantityFormatter;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Products\Filament\ProductMutation;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\StockTransfer\Filament\Resources\StockTransfers\StockTransferResource;
use App\Modules\StockTransfer\Models\StockTransfer;
use App\Modules\StockTransfer\Services\StockTransferAccess;
use App\Modules\StockTransfer\Services\StockTransferPermissions;
use App\Modules\StockTransfer\Services\StockTransferService;
use Brick\Math\BigDecimal;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateStockTransfer extends CreateRecord
{
    protected static string $resource = StockTransferResource::class;

    protected static bool $canCreateAnother = false;

    #[Locked]
    public array $selectedVariantIds = [];

    public array $selectedTransferItems = [];

    public array $selectorQuantities = ['_empty' => null];

    public ?string $selectorColorId = null;

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('Stock transfer draft saved');
    }

    /**
     * @return array<int, array{id: string, name: string, hex: ?string, variants: array<int, array{id: int, size: string, sku: string, available: string, available_display: string}>}>
     */
    public function variantCatalog(mixed $productId, mixed $locationId): array
    {
        if (! $this->isPositiveInteger($productId) || ! $this->isPositiveInteger($locationId)) {
            return [];
        }
        if (! $this->isPositiveInteger($this->data['product_id'] ?? null)
            || (int) $productId !== (int) $this->data['product_id']
            || ! $this->isPositiveInteger($this->data['from_location_id'] ?? null)
            || (int) $locationId !== (int) $this->data['from_location_id']) {
            return [];
        }

        $this->authorizeSourceLocation((int) $locationId);

        $product = Product::query()->find($productId);
        if (! $product instanceof Product || ! $this->productMatchesSelectedBrand($product)) {
            return [];
        }

        $variants = ProductVariant::query()
            ->where('product_id', (int) $productId)
            ->with(['color', 'size'])
            ->get()
            ->sortBy(fn (ProductVariant $variant): array => [
                $variant->color?->sort_order ?? 0,
                $variant->color?->name ?? '',
                $variant->size?->sort_order ?? 0,
                $variant->size?->name ?? '',
            ])
            ->values();

        if ($variants->isEmpty()) {
            return [];
        }

        $availableByVariant = $this->availableQuantities($variants->modelKeys(), (int) $locationId);
        $colors = [];

        foreach ($variants as $variant) {
            $colorId = $variant->color_id === null ? 'none' : (string) $variant->color_id;
            $colors[$colorId] ??= [
                'id' => $colorId,
                'name' => $variant->color?->name ?? __('No color'),
                'hex' => ColorPresentation::hex($variant->color?->hex_code),
                'variants' => [],
            ];
            $available = $availableByVariant[$variant->id] ?? '0.0000';
            $colors[$colorId]['variants'][] = [
                'id' => (int) $variant->id,
                'size' => $variant->size?->name ?? __('No size'),
                'sku' => (string) $variant->sku,
                'available' => $available,
                'available_display' => QuantityFormatter::format($available),
            ];
        }

        return array_values($colors);
    }

    /**
     * @return array<int, array{index: int, variant_id: int, product: string, brand: string, color: string, hex: ?string, size: string, sku: string, available: string, available_display: string}>
     */
    public function selectedItemPresentation(mixed $items, mixed $locationId): array
    {
        if (! is_array($items) || $items === []) {
            return [];
        }
        $selectedLocationId = $this->data['from_location_id'] ?? null;
        if (! $this->isPositiveInteger($selectedLocationId)
            || ! $this->isPositiveInteger($locationId)
            || (int) $selectedLocationId !== (int) $locationId) {
            return [];
        }
        $this->authorizeSourceLocation((int) $selectedLocationId);

        $validItems = [];
        foreach (array_values($items) as $index => $item) {
            if (! is_array($item) || ! $this->isPositiveInteger($item['variant_id'] ?? null)
                || ! in_array((int) $item['variant_id'], $this->selectedVariantIds, true)) {
                continue;
            }
            $validItems[$index] = $item;
        }
        if ($validItems === []) {
            return [];
        }

        $variantIds = array_values(array_unique(array_map(
            fn (array $item): int => (int) $item['variant_id'],
            $validItems,
        )));
        $variants = ProductVariant::query()
            ->whereIn('id', $variantIds)
            ->with(['product.brand', 'color', 'size'])
            ->get()
            ->keyBy('id');
        $availableByVariant = $this->availableQuantities(
            $variants->modelKeys(),
            $this->isPositiveInteger($locationId) ? (int) $locationId : null,
        );

        $lines = [];
        foreach ($validItems as $index => $item) {
            $variant = $variants->get((int) $item['variant_id']);
            if (! $variant instanceof ProductVariant) {
                continue;
            }
            $available = $availableByVariant[$variant->id] ?? '0.0000';
            $lines[] = [
                'index' => $index,
                'variant_id' => (int) $variant->id,
                'product' => (string) ($variant->product?->name ?? ''),
                'brand' => (string) ($variant->product?->brand?->name ?? __('No brand')),
                'color' => (string) ($variant->color?->name ?? __('No color')),
                'hex' => ColorPresentation::hex($variant->color?->hex_code),
                'size' => (string) ($variant->size?->name ?? __('No size')),
                'sku' => (string) $variant->sku,
                'available' => $available,
                'available_display' => QuantityFormatter::format($available),
            ];
        }

        return $lines;
    }

    public function addSelectorVariants(): void
    {
        $locationId = $this->data['from_location_id'] ?? null;
        if (! $this->isPositiveInteger($locationId)) {
            throw ValidationException::withMessages([
                'data.from_location_id' => __('stock_transfer.validation.source_location_required'),
            ]);
        }
        $this->authorizeSourceLocation((int) $locationId);

        $productId = $this->data['product_id'] ?? null;
        $product = $this->isPositiveInteger($productId) ? Product::query()->find($productId) : null;
        if (! $product instanceof Product || ! $this->productMatchesSelectedBrand($product)) {
            throw ValidationException::withMessages([
                'data.product_id' => __('stock_transfer.validation.invalid_product_selection'),
            ]);
        }

        $selectedColorId = $this->selectorColorId;
        $color = collect($this->variantCatalog($product->id, $locationId))
            ->first(fn (array $item): bool => $item['id'] === (string) $selectedColorId);
        if (! is_array($color)) {
            throw ValidationException::withMessages([
                'selectorColorId' => __('stock_transfer.validation.invalid_color_selection'),
            ]);
        }

        $quantities = $this->selectorQuantities;
        $errors = [];
        $additions = [];

        foreach ($color['variants'] as $variant) {
            $rawQuantity = $quantities[(string) $variant['id']] ?? null;
            if ($rawQuantity === null || $rawQuantity === '') {
                continue;
            }
            if (! is_scalar($rawQuantity) || ! preg_match('/^\d{1,14}$/D', (string) $rawQuantity)) {
                $errors['selectorQuantities.'.$variant['id']] = __('stock_transfer.validation.invalid_quantity');

                continue;
            }
            $quantity = BigDecimal::of((string) $rawQuantity);
            if ($quantity->isZero()) {
                continue;
            }
            $additions[$variant['id']] = (string) $quantity;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($additions === []) {
            throw ValidationException::withMessages([
                'selectorQuantities' => __('stock_transfer.validation.select_positive_quantity'),
            ]);
        }

        $lines = array_values($this->selectedTransferItems);
        $merged = [];
        $lineIndexByVariant = [];
        $allowedIds = array_fill_keys($this->selectedVariantIds, true);

        foreach ($lines as $index => $line) {
            $variantId = is_array($line) ? ($line['variant_id'] ?? null) : null;
            if (! $this->isPositiveInteger($variantId) || ! isset($allowedIds[(int) $variantId])) {
                throw ValidationException::withMessages([
                    'selectedTransferItems.'.$index.'.variant_id' => __('stock_transfer.validation.invalid_variant_selection'),
                ]);
            }
            $rawQuantity = $line['requested_quantity'] ?? null;
            if (! is_scalar($rawQuantity) || ! preg_match('/^\d{1,14}$/D', (string) $rawQuantity) || (int) $rawQuantity < 1) {
                throw ValidationException::withMessages([
                    'selectedTransferItems.'.$index.'.requested_quantity' => __('stock_transfer.validation.invalid_quantity'),
                ]);
            }

            $variantId = (int) $variantId;
            if (! array_key_exists($variantId, $lineIndexByVariant)) {
                $lineIndexByVariant[$variantId] = count($merged);
                $merged[] = [
                    'variant_id' => $variantId,
                    'requested_quantity' => (string) $rawQuantity,
                    'notes' => $line['notes'] ?? null,
                ];

                continue;
            }
            $merged[$lineIndexByVariant[$variantId]]['requested_quantity'] = (string) BigDecimal::of(
                $merged[$lineIndexByVariant[$variantId]]['requested_quantity'],
            )->plus((string) $rawQuantity);
        }

        foreach ($additions as $variantId => $quantity) {
            if (! array_key_exists($variantId, $lineIndexByVariant)) {
                $lineIndexByVariant[$variantId] = count($merged);
                $merged[] = [
                    'variant_id' => (int) $variantId,
                    'requested_quantity' => $quantity,
                    'notes' => null,
                ];

                continue;
            }
            $index = $lineIndexByVariant[$variantId];
            $merged[$index]['requested_quantity'] = (string) BigDecimal::of(
                $merged[$index]['requested_quantity'],
            )->plus($quantity);
        }

        if (count($merged) > 200) {
            throw ValidationException::withMessages([
                'selectedTransferItems' => __('stock_transfer.validation.too_many_variants'),
            ]);
        }

        $availableByVariant = $this->availableQuantities(
            array_column($merged, 'variant_id'),
            (int) $locationId,
        );
        foreach ($merged as $index => $line) {
            $available = BigDecimal::of($availableByVariant[$line['variant_id']] ?? '0.0000');
            if (BigDecimal::of($line['requested_quantity'])->isGreaterThan($available)) {
                $errors['selectedTransferItems.'.$index.'.requested_quantity'] = __('stock_transfer.validation.requested_exceeds_available', [
                    'available' => QuantityFormatter::format($available),
                ]);
                if (isset($additions[$line['variant_id']])) {
                    $errors['selectorQuantities.'.$line['variant_id']] = __('stock_transfer.validation.requested_exceeds_available', [
                        'available' => QuantityFormatter::format($available),
                    ]);
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $this->selectedTransferItems = $merged;
        $this->selectedVariantIds = array_values(array_unique([
            ...$this->selectedVariantIds,
            ...array_map('intval', array_keys($additions)),
        ]));
        foreach ($color['variants'] as $variant) {
            unset($this->selectorQuantities[(string) $variant['id']]);
        }
        $this->resetValidation();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $items = array_values($this->selectedTransferItems);
        $data['items'] = $items;
        foreach ($items as $index => $item) {
            if (! is_array($item) || ! $this->isPositiveInteger($item['variant_id'] ?? null)) {
                throw ValidationException::withMessages([
                    'selectedTransferItems.'.$index.'.variant_id' => __('stock_transfer.validation.invalid_variant_selection'),
                ]);
            }
        }
        $itemIds = array_map(fn (array $item): int => (int) $item['variant_id'], $items);
        if ($itemIds === [] || count($itemIds) !== count(array_unique($itemIds))
            || array_diff($itemIds, $this->selectedVariantIds) !== []) {
            throw ValidationException::withMessages([
                'selectedTransferItems' => __('stock_transfer.validation.invalid_variant_selection'),
            ]);
        }

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        return ProductMutation::run(
            fn (): StockTransfer => app(StockTransferService::class)->createDraft(auth()->user(), $data),
            'data',
        );
    }

    /**
     * @param  array<int, int|string>  $variantIds
     * @return array<int, string>
     */
    private function availableQuantities(array $variantIds, ?int $locationId): array
    {
        if ($variantIds === [] || $locationId === null) {
            return [];
        }

        return StockBalance::query()
            ->where('location_id', $locationId)
            ->whereIn('variant_id', $variantIds)
            ->pluck('quantity_available', 'variant_id')
            ->map(fn (mixed $quantity): string => (string) $quantity)
            ->all();
    }

    private function authorizeSourceLocation(int $locationId): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        app(StockTransferAccess::class)->authorize($actor, StockTransferPermissions::MANAGE, $locationId);
    }

    private function productMatchesSelectedBrand(Product $product): bool
    {
        $brandId = $this->data['brand_id'] ?? null;

        return $brandId === 'none'
            ? $product->brand_id === null
            : $this->isPositiveInteger($brandId) && (int) $product->brand_id === (int) $brandId;
    }

    private function isPositiveInteger(mixed $value): bool
    {
        return (is_int($value) && $value > 0)
            || (is_string($value) && preg_match('/^[1-9]\d*$/D', $value) === 1);
    }
}
