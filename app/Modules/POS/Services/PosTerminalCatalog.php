<?php

namespace App\Modules\POS\Services;

use App\Filament\ReadModelCache;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\Customer;
use App\Modules\Payments\Services\CustomerAccess;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Products\Services\SellingPriceResolver;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use App\Modules\Sales\Services\SalesLinePricing;
use App\Modules\Taxes\Services\CommercialDefinitions;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PosTerminalCatalog
{
    private const PER_PAGE = 10;

    private const OFFLINE_PER_PAGE = 50;

    /**
     * Return commercial facts for local estimates; every sale is repriced and posted by the server on sync.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, last_page: int}
     */
    public function offlineCatalogPage(User $actor, int $locationId, int $page): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::CHECKOUT, $locationId);
        $result = $this->queryProductPage($locationId, [
            'search' => '',
            'category_id' => null,
            'brand_id' => null,
            'size_id' => null,
            'color_id' => null,
        ], $page, self::OFFLINE_PER_PAGE, true);
        $taxIdsByProduct = $this->eligibleTaxIds(array_column($result['items'], 'id'));
        $variantModelsById = $result['variant_models'];
        unset($result['variant_models']);

        $variantIds = [];
        foreach ($result['items'] as $product) {
            foreach ($product['variants'] as $variant) {
                $variantId = (int) $variant['id'];
                $variantIds[] = $variantId;

                if (! isset($variantModelsById[$variantId])) {
                    throw (new ModelNotFoundException)->setModel(ProductVariant::class, $variantId);
                }
            }
        }

        if ($variantIds !== []) {
            ProductVariant::query()->select('id')->findOrFail(array_values(array_unique($variantIds)));
        }

        foreach ($result['items'] as &$product) {
            foreach ($product['variants'] as &$variant) {
                $model = $variantModelsById[$variant['id']];
                $details = app(SalesLinePricing::class)->line($model, [
                    'quantity' => '1.0000',
                    'tax_ids' => $taxIdsByProduct[$product['id']] ?? [],
                ]);
                $variant['price'] = app(PurchaseOrderCalculator::class)->decimal($details['unit_price'], 'catalog.price');
                $variant['taxes'] = array_map(fn (array $tax): array => [
                    'id' => (int) $tax['id'],
                    'type' => $tax['type'],
                    'price_inclusion' => $tax['price_inclusion'],
                    'rate' => app(PurchaseOrderCalculator::class)->decimal($tax['rate'], 'catalog.tax'),
                ], $details['commercial_snapshot']['taxes']);
            }
            unset($variant);
        }
        unset($product);

        return $result;
    }

    /**
     * @return array{categories: list<array{id: int, name: string}>, brands: list<array{id: int, name: string, icon: ?string}>, sizes: list<array{id: int, name: string}>, colors: list<array{id: int, name: string}>}
     */
    public function filters(User $actor, int $locationId): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::VIEW, $locationId);

        return app(ReadModelCache::class)->remember('pos', ['terminal_filters_v2', $locationId], function (): array {
            $availableProducts = fn (Builder $products) => $products
                ->where('products.is_active', true)
                ->where('products.status', 'active')
                ->whereHas('variants', fn (Builder $variants) => $variants
                    ->where('product_variants.is_active', true)
                    ->whereNull('product_variants.unallocated_product_id'));
            $categories = Category::query()
                ->where('is_active', true)
                ->whereHas('products', $availableProducts)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Category $category): array => ['id' => (int) $category->id, 'name' => $category->name])
                ->all();

            $brands = Brand::query()
                ->where('is_active', true)
                ->whereHas('products', $availableProducts)
                ->orderBy('name')
                ->get(['id', 'name', 'icon'])
                ->map(fn (Brand $brand): array => [
                    'id' => (int) $brand->id,
                    'name' => $brand->name,
                    'icon' => filled($brand->icon) ? app(CommercialMedia::class)->publicUrl($brand->icon, 'brands/icons/') : null,
                ])
                ->all();

            return [
                'categories' => $categories,
                'brands' => $brands,
                'sizes' => $this->attributeOptions('sizes', 'size_id'),
                'colors' => $this->attributeOptions('colors', 'color_id'),
            ];
        });
    }

    /**
     * @return list<array{id: int, name: string, phone: ?string}>
     */
    public function customers(User $actor, int $locationId, string $search = ''): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::CHECKOUT, $locationId);
        abort_unless(app(CustomerAccess::class)->allows($actor, PaymentsPermissions::ALLOCATE, $locationId), 403);

        $search = trim($search);
        Validator::make(['search' => $search], ['search' => ['nullable', 'string', 'max:120']])->validate();

        return Customer::query()
            ->where('location_id', $locationId)
            ->where('is_active', true)
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $matches) use ($search): void {
                $term = '%'.$search.'%';
                $matches->where('name', 'like', $term)->orWhere('phone', 'like', $term);
            }))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(20)
            ->get(['id', 'name', 'phone'])
            ->map(fn ($customer): array => [
                'id' => (int) $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
            ])
            ->all();
    }

    /**
     * @param  array{search?: string, category_id?: int|null, brand_id?: int|null, size_id?: int|null, color_id?: int|null}  $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, last_page: int}
     */
    public function productPage(User $actor, int $locationId, array $filters, int $page): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::VIEW, $locationId);
        $filters = Validator::make($filters, [
            'search' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'brand_id' => ['nullable', 'integer', 'min:1'],
            'size_id' => ['nullable', 'integer', 'min:1'],
            'color_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        Validator::make(['page' => $page], ['page' => ['required', 'integer', 'min:1']])->validate();
        $filters = array_replace([
            'search' => '',
            'category_id' => null,
            'brand_id' => null,
            'size_id' => null,
            'color_id' => null,
        ], $filters);
        $filters['search'] = trim($filters['search'] ?? '');

        return app(ReadModelCache::class)->remember(
            'pos',
            ['terminal_products', 'card_swatches_v3', $locationId, $filters, $page],
            fn (): array => $this->queryProductPage($locationId, $filters, $page),
            config('read_cache.report_ttl'),
        );
    }

    /** @return array{variant_id: int, discount_id: int|null} */
    public function cartSelection(User $actor, int $locationId, int $productId, ?int $variantId = null, ?int $sizeId = null, ?int $colorId = null): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::CHECKOUT, $locationId);

        $variant = ProductVariant::query()
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->whereNull('unallocated_product_id')
            ->when($sizeId !== null, fn (Builder $query) => $query->where('size_id', $sizeId))
            ->when($colorId !== null, fn (Builder $query) => $query->where('color_id', $colorId))
            ->whereHas('product', fn (Builder $product) => $product->where('is_active', true)->where('status', 'active'))
            ->whereHas('stockBalances', fn (Builder $stock) => $stock->where('location_id', $locationId)->where('quantity_available', '>', 0))
            ->when($variantId !== null, fn (Builder $query) => $query->whereKey($variantId))
            ->orderBy('id')
            ->first(['id', 'product_id']);

        if ($variant === null) {
            throw ValidationException::withMessages(['cart' => __('pos.validation.variant_unavailable')]);
        }

        $discounts = array_values($this->eligibleDiscounts([(int) $variant->product_id])[(int) $variant->product_id] ?? []);

        return [
            'variant_id' => (int) $variant->id,
            'discount_id' => count($discounts) === 1 ? (int) $discounts[0]['id'] : null,
        ];
    }

    /**
     * @param  array<int|string, array{quantity: int|float|string, discount_id?: int|string|null}>  $cart
     * @return array{items: list<array<string, mixed>>, subtotal: string, discount_amount: string, tax_amount: string, total_amount: string}
     */
    public function quote(User $actor, int $locationId, array $cart, ?string $manualDiscountType = null, int|float|string|null $manualDiscountValue = null, bool $applyTaxes = true): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::CHECKOUT, $locationId);
        if (count($cart) > 200) {
            throw ValidationException::withMessages(['cart' => __('pos.validation.cart_limit')]);
        }

        if ($cart === []) {
            return [
                'items' => [],
                'subtotal' => '0.0000',
                'discount_amount' => '0.0000',
                'tax_amount' => '0.0000',
                'total_amount' => '0.0000',
                'manual_discount_type' => null,
                'manual_discount_value' => '0.0000',
                'manual_discount_amount' => '0.0000',
            ];
        }

        $normalized = [];
        foreach ($cart as $variantId => $line) {
            if (! ctype_digit((string) $variantId) || (int) $variantId < 1 || ! is_array($line)) {
                throw ValidationException::withMessages(['cart' => __('pos.validation.invalid_cart')]);
            }

            Validator::make(['cart' => [$variantId => $line]], [
                'cart.'.$variantId.'.quantity' => ['required', new WholeQuantity],
            ])->validate();
            $normalized[(int) $variantId] = [
                'quantity' => app(PurchaseOrderCalculator::class)
                    ->decimal($line['quantity'] ?? null, 'cart.'.$variantId.'.quantity', 18, 4),
                'discount_id' => $line['discount_id'] ?? null,
            ];
        }
        ksort($normalized, SORT_NUMERIC);

        $variants = ProductVariant::query()
            ->whereKey(array_keys($normalized))
            ->with([
                'product:id,brand_id,category_id,name,status,is_active,has_fixed_selling_price,sale_price,default_sku',
                'product.images' => fn ($query) => $query->where('disk', 'public')->with('variant:id,product_id,color_id,unallocated_product_id')
                    ->orderByRaw('product_variant_id IS NULL DESC')->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id'),
                'size:id,name',
                'color:id,name',
                'images' => fn ($query) => $query->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id'),
                'stockBalances' => fn ($query) => $query
                    ->select(['id', 'variant_id', 'location_id', 'quantity_available'])
                    ->where('location_id', $locationId),
            ])
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        if ($variants->count() !== count($normalized)) {
            throw ValidationException::withMessages(['cart' => __('pos.validation.variant_unavailable')]);
        }

        $productIds = $variants->pluck('product_id')->unique()->values()->all();
        $discountsByProduct = $this->eligibleDiscounts($productIds);
        $taxIdsByProduct = $applyTaxes ? $this->eligibleTaxIds($productIds) : [];
        $pricingLines = [];
        $items = [];

        foreach ($normalized as $variantId => $line) {
            $variant = $variants->get($variantId);
            $product = $variant?->product;
            $available = BigDecimal::of($variant?->stockBalances->first()?->quantity_available ?? '0.0000');
            $quantity = BigDecimal::of($line['quantity']);
            if ($variant === null || $product === null || $variant->isUnallocated() || ! $variant->is_active
                || ! $product->is_active || $product->status->value !== 'active'
                || ! $quantity->isPositive() || $quantity->isGreaterThan($available)) {
                throw ValidationException::withMessages([
                    'cart.'.$variantId.'.quantity' => __('pos.validation.variant_unavailable'),
                ]);
            }

            $discountChoices = $discountsByProduct[(int) $product->id] ?? [];
            $discountId = $line['discount_id'];
            if ($discountId !== null && ! array_key_exists((int) $discountId, $discountChoices)) {
                throw ValidationException::withMessages([
                    'cart.'.$variantId.'.discount_id' => __('pos.validation.invalid_discount'),
                ]);
            }

            $variant->setRelation('product', $product);
            $details = app(SalesLinePricing::class)->line($variant, [
                'quantity' => (string) $quantity,
                'tax_ids' => $taxIdsByProduct[(int) $product->id] ?? [],
                'discount_id' => $discountId,
            ], 'cart.'.$variantId.'.');
            $pricingLines[] = $details;
            $items[] = [
                'variant_id' => (int) $variant->id,
                'product_id' => (int) $product->id,
                'product_name' => $product->name,
                'variant_name' => $variant->displayName(),
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'size' => $variant->size?->name,
                'color' => $variant->color?->name,
                'image' => app(CommercialMedia::class)->variantUrl($variant, 480),
                'quantity' => $details['quantity'],
                'unit_price' => $details['unit_price'],
                'subtotal' => $details['subtotal'],
                'discount_amount' => $details['discount_amount'],
                'tax_amount' => $details['tax_amount'],
                'line_total' => $details['line_total'],
                'discount_id' => $discountId === null ? null : (int) $discountId,
                'discounts' => array_values($discountChoices),
            ];
        }

        $manualDiscount = $this->manualDiscount($items, $manualDiscountType, $manualDiscountValue);
        if (! BigDecimal::of($manualDiscount['amount'])->isZero()) {
            $pricingLines = [];
            foreach ($items as $index => &$item) {
                $variant = $variants->get($item['variant_id']);
                $details = app(SalesLinePricing::class)->line($variant, [
                    'quantity' => $item['quantity'],
                    'tax_ids' => $taxIdsByProduct[(int) $item['product_id']] ?? [],
                    'discount_id' => $item['discount_id'],
                    'order_discount_amount' => $manualDiscount['allocations'][$index],
                ], 'cart.'.$item['variant_id'].'.');
                foreach (['subtotal', 'discount_amount', 'tax_amount', 'line_total', 'commercial_snapshot'] as $field) {
                    $item[$field] = $details[$field];
                }
                $item['manual_discount_amount'] = $manualDiscount['allocations'][$index];
                $pricingLines[] = $details;
            }
            unset($item);
        } else {
            foreach ($items as &$item) {
                $item['manual_discount_amount'] = '0.0000';
            }
            unset($item);
        }

        return [
            'items' => $items,
            ...app(PurchaseOrderCalculator::class)->totals($pricingLines),
            'manual_discount_type' => $manualDiscount['type'],
            'manual_discount_value' => $manualDiscount['value'],
            'manual_discount_amount' => $manualDiscount['amount'],
        ];
    }

    /** @param list<array<string, mixed>> $items
     * @return array{type: ?string, value: string, amount: string, allocations: list<string>}
     */
    private function manualDiscount(array $items, ?string $type, int|float|string|null $value): array
    {
        $normalizedValue = $value === null || $value === '' ? '0.0000'
            : app(PurchaseOrderCalculator::class)->decimal($value, 'manual_discount_value');
        if ($type === null || BigDecimal::of($normalizedValue)->isZero()) {
            return ['type' => null, 'value' => '0.0000', 'amount' => '0.0000', 'allocations' => array_fill(0, count($items), '0.0000')];
        }
        if (! in_array($type, ['fixed', 'percentage'], true)) {
            throw ValidationException::withMessages(['manual_discount_type' => __('pos.validation.manual_discount_invalid')]);
        }
        $bases = array_map(fn (array $item): BigDecimal => BigDecimal::of($item['subtotal'])->minus($item['discount_amount']), $items);
        $remaining = array_reduce($bases, fn (BigDecimal $sum, BigDecimal $base): BigDecimal => $sum->plus($base), BigDecimal::zero());
        $amount = $type === 'percentage'
            ? $remaining->multipliedBy($normalizedValue)->dividedBy('100', 4, RoundingMode::HalfUp)
            : BigDecimal::of($normalizedValue)->toScale(4);
        if (($type === 'percentage' && BigDecimal::of($normalizedValue)->isGreaterThan('100')) || $amount->isGreaterThan($remaining)) {
            throw ValidationException::withMessages(['manual_discount_value' => __('pos.validation.manual_discount_exceeds_total')]);
        }
        $allocations = [];
        $allocated = BigDecimal::zero();
        $last = array_key_last($items);
        foreach ($bases as $index => $base) {
            $amountRemaining = BigDecimal::max('0', $amount->minus($allocated));
            $allocation = $index === $last ? $amountRemaining
                : ($remaining->isZero() ? BigDecimal::zero() : $amount->multipliedBy($base)->dividedBy($remaining, 4, RoundingMode::HalfUp));
            $allocation = BigDecimal::min($allocation, $amountRemaining, $base)->toScale(4);
            $allocations[] = (string) $allocation;
            $allocated = $allocated->plus($allocation);
        }

        return ['type' => $type, 'value' => $normalizedValue, 'amount' => (string) $amount->toScale(4), 'allocations' => $allocations];
    }

    /**
     * @param  array{search: string, category_id: int|null, brand_id: int|null, size_id: int|null, color_id: int|null}  $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, last_page: int, variant_models?: array<int, ProductVariant>}
     */
    private function queryProductPage(int $locationId, array $filters, int $page, int $perPage = self::PER_PAGE, bool $includeVariantModels = false): array
    {
        $availability = function (Builder|Relation $query) use ($filters): void {
            $query->where('product_variants.is_active', true)
                ->whereNull('unallocated_product_id')
                ->when($filters['size_id'] !== null, fn (Builder $variants) => $variants->where('size_id', $filters['size_id']))
                ->when($filters['color_id'] !== null, fn (Builder $variants) => $variants->where('color_id', $filters['color_id']));
        };
        $query = Product::query()
            ->where('products.is_active', true)
            ->where('products.status', 'active')
            ->when($filters['category_id'] !== null, fn (Builder $products) => $products->where('category_id', $filters['category_id']))
            ->when($filters['brand_id'] !== null, fn (Builder $products) => $products->where('brand_id', $filters['brand_id']))
            ->whereHas('variants', $availability)
            ->when($filters['search'] !== '', function (Builder $products) use ($availability, $filters): void {
                $term = '%'.$filters['search'].'%';
                $products->where(function (Builder $search) use ($term, $availability): void {
                    $search->where('products.name', 'like', $term)
                        ->orWhere('products.default_sku', 'like', $term)
                        ->orWhereHas('variants', function (Builder $variants) use ($term, $availability): void {
                            $availability($variants);
                            $variants->where(fn (Builder $codes) => $codes
                                ->where('sku', 'like', $term)
                                ->orWhere('barcode', 'like', $term));
                        });
                });
            })
            ->with([
                'brand:id,name,icon',
                'category:id,name',
                'images' => fn ($images) => $images->where('disk', 'public')->with('variant:id,product_id,color_id,unallocated_product_id')
                    ->orderByRaw('product_variant_id IS NULL DESC')->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id'),
                'variants' => function (Relation $variants) use ($availability, $locationId): void {
                    $availability($variants);
                    $variants->with([
                        'size:id,name',
                        'color:id,name,hex_code',
                        'stockBalances' => fn ($stock) => $stock
                            ->select(['id', 'variant_id', 'location_id', 'quantity_available'])
                            ->where('location_id', $locationId),
                    ])->orderBy('id');
                },
            ])
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM stock_balances AS available_stock WHERE available_stock.variant_id IN (SELECT eligible_variants.id FROM product_variants AS eligible_variants WHERE eligible_variants.product_id = products.id AND eligible_variants.is_active = 1 AND eligible_variants.unallocated_product_id IS NULL) AND available_stock.location_id = ? AND available_stock.quantity_available > 0) THEN 0 ELSE 1 END', [$locationId])
            ->orderBy('products.name')
            ->orderBy('products.id');
        $paginator = $query->paginate($perPage, [
            'products.id',
            'products.brand_id',
            'products.category_id',
            'products.name',
            'products.default_sku',
            'products.has_fixed_selling_price',
            'products.sale_price',
        ], 'page', $page);
        $discountsByProduct = $this->eligibleDiscounts($paginator->getCollection()->modelKeys());
        $variantModelsById = [];
        $items = $paginator->getCollection()->map(function (Product $product) use ($discountsByProduct, &$variantModelsById, $includeVariantModels): array {
            return [
                'id' => (int) $product->id,
                'name' => $product->name,
                'sku' => $product->default_sku,
                'brand' => $product->brand?->name,
                'brand_icon' => filled($product->brand?->icon)
                    ? app(CommercialMedia::class)->publicUrl($product->brand->icon, 'brands/icons/')
                    : null,
                'category' => $product->category?->name,
                'image' => app(CommercialMedia::class)->productUrl($product, 480),
                'variants' => $product->variants->sortBy(fn (ProductVariant $variant): int => (float) ($variant->stockBalances->first()?->quantity_available ?? 0) > 0 ? 0 : 1)->values()->map(function (ProductVariant $variant) use ($product, &$variantModelsById, $includeVariantModels): array {
                    $variant->setRelation('product', $product);
                    if ($includeVariantModels) {
                        $variantModelsById[(int) $variant->id] = $variant;
                    }

                    return [
                        'id' => (int) $variant->id,
                        'label' => $variant->displayName(),
                        'size' => $variant->size?->name,
                        'color' => $variant->color?->name,
                        'color_hex' => $variant->color?->hex_code,
                        'sku' => $variant->sku,
                        'barcode' => $variant->barcode,
                        'price' => app(SellingPriceResolver::class)->resolve($variant),
                        'available' => $variant->stockBalances->first()?->quantity_available ?? '0.0000',
                        'image' => app(CommercialMedia::class)->variantUrl($variant, 480),
                    ];
                })->all(),
                'discounts' => array_values($discountsByProduct[(int) $product->id] ?? []),
            ];
        })->all();

        $result = [
            'items' => $items,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ];

        if ($includeVariantModels) {
            $result['variant_models'] = $variantModelsById;
        }

        return $result;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<int, array{id: int, name: string, value: string}>>
     */
    private function eligibleDiscounts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return app(CommercialDefinitions::class)->eligible('discounts', 'sales')
            ->where('type', 'percentage')
            ->where('is_stackable', false)
            ->where('value', '<=', 100)
            ->whereHas('products', fn (Builder $products) => $products->whereIn('products.id', $productIds))
            ->with(['products' => fn ($products) => $products->whereIn('products.id', $productIds)])
            ->orderBy('id')
            ->get()
            ->reduce(function (array $map, $discount): array {
                foreach ($discount->products as $product) {
                    $map[(int) $product->id][(int) $discount->id] = [
                        'id' => (int) $discount->id,
                        'name' => $discount->name,
                        'value' => (string) $discount->value,
                    ];
                }

                return $map;
            }, []);
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, list<int>>
     */
    private function eligibleTaxIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return app(CommercialDefinitions::class)->eligible('taxes', 'sales')
            ->whereHas('products', fn (Builder $products) => $products->whereIn('products.id', $productIds))
            ->with(['products' => fn ($products) => $products->whereIn('products.id', $productIds)])
            ->orderBy('id')
            ->get()
            ->reduce(function (array $map, $tax): array {
                foreach ($tax->products as $product) {
                    $map[(int) $product->id][] = (int) $tax->id;
                }

                return $map;
            }, []);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function attributeOptions(string $table, string $foreignKey): array
    {
        return DB::table($table)
            ->join('product_variants', 'product_variants.'.$foreignKey, '=', $table.'.id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.unallocated_product_id')
            ->where('products.is_active', true)
            ->where('products.status', 'active')
            ->where($table.'.is_active', true)
            ->orderBy($table.'.name')
            ->distinct()
            ->get([$table.'.id', $table.'.name'])
            ->map(fn ($row): array => ['id' => (int) $row->id, 'name' => $row->name])
            ->all();
    }
}
