<?php

namespace App\Modules\Products\Filament\Resources\Products\Schemas;

use App\Filament\ReadModelCache;
use App\Models\QuantityFormatter;
use App\Modules\InventoryCosting\Services\ProfitabilityCalculator;
use App\Modules\Products\Filament\ProductMutation;
use App\Modules\Products\Filament\Resources\Colors\Schemas\ColorForm;
use App\Modules\Products\Filament\Resources\Sizes\Schemas\SizeForm;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductCatalogManager;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn as RepeaterTableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\GridDirection;
use Illuminate\Support\HtmlString;

class ProductVariantFields
{
    /** @return array<int, mixed> */
    public static function matrix(bool $duringProductCreation = false): array
    {
        $sharedPrefix = $duringProductCreation ? 'variant_' : '';
        $access = app(ProductsAccess::class);
        $canViewReferenceCost = $access->referenceCost(auth()->user());
        $canUpdatePrices = $access->allows(auth()->user(), 'products.update_prices');
        $canUpdateReferenceCost = $access->allows(auth()->user(), 'products.update_reference_cost');
        /** @var array<int, array{name: string, hex_code: ?string, label: string}>|null $colorCatalog */
        $colorCatalog = null;
        /** @var array<int, string>|null $sizeCatalog */
        $sizeCatalog = null;
        $loadColorCatalog = static function () use (&$colorCatalog, $access): array {
            if ($colorCatalog === null) {
                $colorCatalog = $access->allows(auth()->user(), 'products.variants.create')
                    ? app(ReadModelCache::class)->remember('catalog', ['variant-builder', 'colors'], fn (): array => Color::query()
                        ->where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'hex_code'])
                        ->mapWithKeys(fn (Color $color): array => [$color->getKey() => [
                            'name' => $color->name,
                            'hex_code' => $color->hex_code,
                            'label' => view('components.inventory-color', ['color' => $color])->render(),
                        ]])->all())
                    : [];
            }

            return $colorCatalog;
        };
        $loadSizeCatalog = static function () use (&$sizeCatalog, $access): array {
            if ($sizeCatalog === null) {
                $sizeCatalog = $access->allows(auth()->user(), 'products.variants.create')
                    ? app(ReadModelCache::class)->remember('catalog', ['variant-builder', 'sizes'], fn (): array => Size::query()
                        ->where('is_active', true)->orderBy('sort_order')->get(['id', 'name'])
                        ->mapWithKeys(fn (Size $size): array => [$size->getKey() => $size->name])->all())
                    : [];
            }

            return $sizeCatalog;
        };
        $sync = static function (array $colorIds, array $sizeIds, array $matrixState, Set $set) use ($loadColorCatalog, $loadSizeCatalog, $sharedPrefix): void {
            self::syncMatrix(
                $set,
                $colorIds,
                $sizeIds,
                $colorIds === [] ? [] : $loadColorCatalog(),
                $sizeIds === [] ? [] : $loadSizeCatalog(),
                $matrixState,
                $sharedPrefix,
            );
        };
        $syncFromFormState = static function (array $colorIds, array $sizeIds, Get $get, Set $set) use ($duringProductCreation, $sync, $sharedPrefix): void {
            $sync($colorIds, $sizeIds, [
                'variants' => $get('variants'),
                $sharedPrefix.'sale_price' => $duringProductCreation ? $get('sale_price') : $get($sharedPrefix.'sale_price'),
                $sharedPrefix.'cost_price' => $duringProductCreation ? null : $get($sharedPrefix.'cost_price'),
                $sharedPrefix.'is_active' => $duringProductCreation ? true : $get($sharedPrefix.'is_active'),
            ], $set);
        };
        $readMatrixState = static function (CheckboxList $component, mixed $livewire): array {
            $state = data_get($livewire, $component->getContainer()->getStatePath(), []);

            return is_array($state) ? $state : [];
        };
        $colors = CheckboxList::make('color_ids')->label(__('Colors'))
            ->options(fn (): array => array_map(fn (array $color): string => $color['label'], $loadColorCatalog()))
            ->allowHtml()->gridDirection(GridDirection::Row)
            ->extraAttributes(['class' => 'fox-variant-chip-options fox-variant-color-options'])
            ->live(debounce: 250)
            ->afterStateUpdated(function (mixed $state, CheckboxList $component, $livewire, Set $set) use ($readMatrixState, $sync): void {
                $matrixState = $readMatrixState($component, $livewire);
                $sync(
                    self::selectedIds($state),
                    self::selectedIds($matrixState['size_ids'] ?? []),
                    $matrixState,
                    $set,
                );
            });
        $sizes = CheckboxList::make('size_ids')->label(__('Sizes'))
            ->options(fn (): array => $loadSizeCatalog())
            ->gridDirection(GridDirection::Row)
            ->extraAttributes(['class' => 'fox-variant-chip-options fox-variant-size-options'])
            ->live(debounce: 250)
            ->afterStateUpdated(function (mixed $state, CheckboxList $component, $livewire, Set $set) use ($readMatrixState, $sync): void {
                $matrixState = $readMatrixState($component, $livewire);
                $sync(
                    self::selectedIds($matrixState['color_ids'] ?? []),
                    self::selectedIds($state),
                    $matrixState,
                    $set,
                );
            });

        $colors->hintActions([
            Action::make('selectAllColors')->label(__('product_lifecycle.select_all'))->link()->size('xs')
                ->action(function (Get $get, Set $set) use ($loadColorCatalog, $syncFromFormState): void {
                    $colorIds = array_keys($loadColorCatalog());
                    $set('color_ids', $colorIds);
                    $syncFromFormState($colorIds, self::selectedIds($get('size_ids')), $get, $set);
                }),
            Action::make('clearColors')->label(__('product_lifecycle.clear'))->link()->size('xs')
                ->action(fn (Get $get, Set $set) => $syncFromFormState(
                    [],
                    self::selectedIds($get('size_ids')),
                    $get,
                    $set,
                )),
            Action::make('createColor')->label(__('product_lifecycle.create_color'))->icon('heroicon-o-plus')->iconButton()->color('gray')->size('xs')
                ->schema(ColorForm::components())
                ->authorize(fn (): bool => auth()->user()?->can('create', Color::class) ?? false)
                ->action(function (array $data, Get $get, Set $set) use (&$colorCatalog, $syncFromFormState): void {
                    $color = ProductMutation::run(
                        fn () => app(ProductCatalogManager::class)->save(auth()->user(), Color::class, $data),
                        'data',
                    );
                    $colorCatalog = null;
                    $colorIds = self::selectedIds([...self::selectedIds($get('color_ids')), $color->getKey()]);
                    $set('color_ids', $colorIds);
                    $syncFromFormState($colorIds, self::selectedIds($get('size_ids')), $get, $set);
                }),
        ]);
        $sizes->hintActions([
            Action::make('selectAllSizes')->label(__('product_lifecycle.select_all'))->link()->size('xs')
                ->action(function (Get $get, Set $set) use ($loadSizeCatalog, $syncFromFormState): void {
                    $sizeIds = array_keys($loadSizeCatalog());
                    $set('size_ids', $sizeIds);
                    $syncFromFormState(self::selectedIds($get('color_ids')), $sizeIds, $get, $set);
                }),
            Action::make('clearSizes')->label(__('product_lifecycle.clear'))->link()->size('xs')
                ->action(fn (Get $get, Set $set) => $syncFromFormState(
                    self::selectedIds($get('color_ids')),
                    [],
                    $get,
                    $set,
                )),
            Action::make('createSize')->label(__('product_lifecycle.create_size'))->icon('heroicon-o-plus')->iconButton()->color('gray')->size('xs')
                ->schema(SizeForm::components())
                ->authorize(fn (): bool => auth()->user()?->can('create', Size::class) ?? false)
                ->action(function (array $data, Get $get, Set $set) use (&$sizeCatalog, $syncFromFormState): void {
                    $size = ProductMutation::run(
                        fn () => app(ProductCatalogManager::class)->save(auth()->user(), Size::class, $data),
                        'data',
                    );
                    $sizeCatalog = null;
                    $sizeIds = self::selectedIds([...self::selectedIds($get('size_ids')), $size->getKey()]);
                    $set('size_ids', $sizeIds);
                    $syncFromFormState(self::selectedIds($get('color_ids')), $sizeIds, $get, $set);
                }),
        ]);

        $tableColumns = static function () use ($canViewReferenceCost): array {
            $columns = [
                RepeaterTableColumn::make(__('product_lifecycle.color'))->width('16rem'),
                RepeaterTableColumn::make(__('product_lifecycle.size'))->width('8rem'),
                RepeaterTableColumn::make(__('product_lifecycle.custom_sale_price'))->width('8rem'),
            ];
            $columns[] = RepeaterTableColumn::make(__('Sale price'))->width('10rem');
            if ($canViewReferenceCost) {
                $columns[] = RepeaterTableColumn::make(__('product_lifecycle.reference_cost'))->width('10rem');
            }
            $columns[] = RepeaterTableColumn::make(__('product_lifecycle.active_status'))->alignCenter()->width('7rem');

            return $columns;
        };

        $sharedFields = [
            TextInput::make($sharedPrefix.'sale_price')->label(__('Shared selling price'))->numeric()->minValue(0)->step('0.0001')->default('0')->live(onBlur: true)
                ->disabled(! $canUpdatePrices)->dehydrated($canUpdatePrices),
        ];
        if ($canViewReferenceCost) {
            $sharedFields[] = TextInput::make($sharedPrefix.'cost_price')->label(__('product_lifecycle.shared_reference_cost'))->numeric()->minValue(0)->step('0.0001')->live(onBlur: true)
                ->disabled(! $canUpdateReferenceCost)->dehydrated($canUpdateReferenceCost);
        }
        $sharedFields[] = Toggle::make($sharedPrefix.'is_active')->label(__('product_lifecycle.shared_active_status'))->default(true);
        $sharedFields[] = SchemaActions::make([
            Action::make('applySharedValues')
                ->label(__('product_lifecycle.apply_to_all'))
                ->action(fn (Get $get, Set $set) => self::applySharedValues(
                    $get,
                    $set,
                    $sharedPrefix,
                    $canUpdatePrices,
                    $canViewReferenceCost && $canUpdateReferenceCost,
                )),
        ])->alignEnd();

        $fields = [
            $colors,
            $sizes,
            Hidden::make('variant_count')->default(0)->dehydrated(false),
        ];
        if (! $duringProductCreation) {
            $fields[] = Grid::make(['default' => 1, 'md' => $canViewReferenceCost ? 4 : 3])->columnSpanFull()->schema($sharedFields);
        }
        if (! $duringProductCreation && $canViewReferenceCost) {
            $fields[] = View::make('components.profitability-summary')->columnSpanFull()
                ->viewData(fn (Get $get): array => [
                    'profitability' => app(ProfitabilityCalculator::class)->preview(
                        $get($sharedPrefix.'sale_price'),
                        $get($sharedPrefix.'cost_price'),
                    ),
                    'source' => __('product_lifecycle.profitability_preview_source'),
                    'compact' => true,
                ]);
        }
        $variantRepeater = Repeater::make('variants')->label(fn (Get $get): HtmlString => new HtmlString(
            e(__('product_lifecycle.review_variants')).'<span class="fox-variant-count" aria-label="'.e(__('product_lifecycle.total_variants')).'">'.(int) ($get('variant_count') ?? 0).'</span>',
        ))
            ->table($tableColumns)
            ->schema(self::make(duringProductCreation: true, matrixRow: true))
            ->defaultItems(0)->compact()->reorderable(false)->addable(false)->columnSpanFull()
            ->extraAttributes(['class' => 'fox-variant-matrix'])
            ->afterStateUpdated(fn (mixed $state, Set $set) => $set('variant_count', count((array) $state)))
            ->deleteAction(fn (Action $action): Action => $action
                ->label(__('product_lifecycle.remove_variant'))
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->size('xs'));
        $fields[] = $variantRepeater;

        return [
            Grid::make(['default' => 1, 'md' => 2])
                ->columnSpanFull()
                ->extraAttributes(fn (Get $get): array => [
                    'class' => 'fox-variant-builder '.(($duringProductCreation && ! (bool) $get('has_fixed_selling_price')) ? 'fox-variant-builder--without-custom-price' : ''),
                    'dir' => app()->isLocale('ar') ? 'rtl' : 'ltr',
                ])
                ->schema($fields),
        ];
    }

    public static function make(bool $duringProductCreation = false, bool $batchVariantCreation = false, bool $matrixRow = false): array
    {
        $access = app(ProductsAccess::class);
        if ($matrixRow) {
            $fields = [
                Hidden::make('color_id'),
                Hidden::make('size_id'),
                Hidden::make('color_name')->dehydrated(false),
                Hidden::make('size_name')->dehydrated(false),
                Hidden::make('color_hex')->dehydrated(false),
                View::make('components.inventory-color')->viewData(fn (Get $get): array => [
                    'name' => $get('color_name') ?? __('No color'),
                    'hex' => $get('color_hex'),
                ]),
                TextEntry::make('size_name')->hiddenLabel(),
            ];
        } else {
            $size = self::withInlineCreation(
                Select::make('size_id')->label($batchVariantCreation ? __('Sizes') : __('Size'))->searchable()->preload(),
                Size::class,
                SizeForm::components(),
            );
            $color = self::withInlineCreation(
                Select::make('color_id')->label(__('Color'))->searchable()->preload()->allowHtml()->getOptionLabelFromRecordUsing(fn (Color $record): string => view('components.inventory-color', ['color' => $record])->render()),
                Color::class,
                ColorForm::components(),
            );
            if ($duringProductCreation || $batchVariantCreation) {
                $size->options(fn (): array => Size::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all());
                $color->options(fn (): array => Color::where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'hex_code'])->mapWithKeys(fn (Color $record): array => [$record->id => view('components.inventory-color', ['color' => $record])->render()])->all());
            } else {
                $size->relationship('size', 'name', modifyQueryUsing: fn ($query, ?ProductVariant $record) => $query->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $record?->size_id)));
                $color->relationship('color', 'name', modifyQueryUsing: fn ($query, ?ProductVariant $record) => $query->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $record?->color_id)));
            }
            if ($batchVariantCreation) {
                $size->multiple();
            }
            $fields = $batchVariantCreation ? [$color, $size] : [$size, $color];
        }
        if (! $duringProductCreation && ! $matrixRow) {
            $fields[] = TextEntry::make('identifier_sku')->label(__('SKU'))->state(fn (?ProductVariant $record): ?string => $record?->sku)->visible(fn (?ProductVariant $record): bool => $record?->exists ?? false)->copyable();
            $fields[] = TextEntry::make('identifier_barcode')->label(__('Barcode'))->formatStateUsing(fn ($state) => view('components.barcode-preview', ['value' => $state]))->state(fn (?ProductVariant $record): ?string => $record?->barcode)->visible(fn (?ProductVariant $record): bool => $record?->exists ?? false)->copyable();
        }
        $fixed = fn ($livewire, Get $get): bool => $duringProductCreation ? (bool) $get('../../has_fixed_selling_price') : $livewire->usesUnifiedPrice();
        $shared = fn ($livewire, Get $get): mixed => $duringProductCreation ? $get('../../sale_price') : $livewire->sharedSellingPrice();
        $customSalePrice = Toggle::make('has_custom_sale_price')->label(__('product_lifecycle.custom_sale_price'))->default(false)->live()
            ->visible(fn ($livewire, Get $get): bool => $fixed($livewire, $get))
            ->disabled(fn (): bool => ! $access->allows(auth()->user(), 'products.update_prices'))
            ->dehydrated(fn (): bool => $access->allows(auth()->user(), 'products.update_prices'));
        if ($matrixRow) {
            $customSalePrice->hiddenLabel();
        }
        $fields[] = $customSalePrice;
        $salePrice = TextInput::make('sale_price')->label(__('Sale price'))->type('number')->inputMode('decimal')->minValue(0)->step('0.0001')->live(onBlur: true)
            ->formatStateUsing(fn (mixed $state): ?string => QuantityFormatter::formatInput($state))
            ->rules(['numeric', 'decimal:0,4', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D'])
            ->default(fn ($livewire, Get $get): mixed => $shared($livewire, $get) ?? '0');
        $salePrice->view('components.variant-selling-price', fn ($livewire, Get $get): array => [
            'unified' => $fixed($livewire, $get),
            'custom' => (bool) $get('has_custom_sale_price'),
            'sharedPrice' => $shared($livewire, $get),
        ]);
        $salePrice
            ->disabled(fn ($livewire, Get $get): bool => ! $access->allows(auth()->user(), 'products.update_prices') || ($fixed($livewire, $get) && ! $get('has_custom_sale_price')))
            ->dehydrated(fn ($livewire, Get $get): bool => $access->allows(auth()->user(), 'products.update_prices') && (! $fixed($livewire, $get) || (bool) $get('has_custom_sale_price')));
        if ($matrixRow) {
            $salePrice->hiddenLabel();
        }
        $fields[] = $salePrice;
        $active = Toggle::make('is_active')->label(__('Active'))->default(true)
            ->disabled(fn (?ProductVariant $record): bool => $record?->exists ?? false);
        if ($matrixRow) {
            $active->hiddenLabel();
        }
        if ($access->referenceCost(auth()->user())) {
            $costPrice = TextInput::make('cost_price')->label(__('Reference cost (not accounting valuation)'))->numeric()->minValue(0)->step('0.0001')->live(onBlur: true)->formatStateUsing(fn (mixed $state): ?string => QuantityFormatter::formatInput($state))->disabled(! $access->allows(auth()->user(), 'products.update_reference_cost'))->dehydrated($access->allows(auth()->user(), 'products.update_reference_cost'));
            if ($matrixRow) {
                $costPrice->hiddenLabel();
            }
            if ($matrixRow) {
                $fields[] = $costPrice;
            } else {
                $fields[] = $active;
                $fields[] = $costPrice;
                $fields[] = View::make('components.profitability-summary')->columnSpanFull()
                    ->viewData(fn ($livewire, Get $get): array => ['profitability' => app(ProfitabilityCalculator::class)->preview(
                        $fixed($livewire, $get) && ! $get('has_custom_sale_price') ? $shared($livewire, $get) : $get('sale_price'), $get('cost_price'),
                    ), 'source' => __('Reference unit cost; before configured discounts and taxes')]);
            }
        } elseif (! $matrixRow) {
            $fields[] = $active;
        }

        if ($matrixRow) {
            $fields[] = $active;
        }

        return $fields;
    }

    private static function withInlineCreation(Select $select, string $model, array $schema): Select
    {
        return $select
            ->createOptionForm($schema)
            ->createOptionAction(fn (Action $action): Action => $action->authorize(
                fn (): bool => auth()->user()?->can('create', $model) ?? false,
            ))
            ->createOptionUsing(function (array $data) use ($model): int {
                $record = ProductMutation::run(
                    fn () => app(ProductCatalogManager::class)->save(auth()->user(), $model, $data),
                    'data',
                );

                return $record->getKey();
            });
    }

    /** @return list<int> */
    private static function selectedIds(mixed $state): array
    {
        if (is_string($state)) {
            $decodedState = json_decode($state, true);
            $state = is_array($decodedState) ? $decodedState : [$state];
        } elseif (is_int($state)) {
            $state = [$state];
        }

        if (! is_array($state)) {
            return [];
        }

        $ids = array_map(
            fn (int|string $id): int => (int) $id,
            array_filter($state, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))),
        );

        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));
    }

    /**
     * @param  list<int>  $colorIds
     * @param  list<int>  $sizeIds
     * @param  array<int|string, array{name: string, hex_code: ?string, label: string}>  $colors
     * @param  array<int|string, string>  $sizes
     */
    private static function syncMatrix(
        Set $set,
        array $colorIds,
        array $sizeIds,
        array $colors,
        array $sizes,
        array $matrixState,
        string $sharedPrefix,
    ): void {
        $colorIds = array_values(array_filter($colorIds, fn (int|string $id): bool => array_key_exists($id, $colors)));
        $sizeIds = array_values(array_filter($sizeIds, fn (int|string $id): bool => array_key_exists($id, $sizes)));

        if ($colorIds === [] && $sizeIds === []) {
            $set('variants', []);
            $set('variant_count', 0);

            return;
        }

        $existing = collect((array) ($matrixState['variants'] ?? []))->keyBy(
            fn (array $variant): string => ($variant['color_id'] ?? 'none').':'.($variant['size_id'] ?? 'none'),
        );
        $variants = [];
        foreach ($colorIds === [] ? [null] : $colorIds as $colorId) {
            foreach ($sizeIds === [] ? [null] : $sizeIds as $sizeId) {
                $key = ($colorId ?? 'none').':'.($sizeId ?? 'none');
                $existingVariant = $existing->get($key, []);
                $color = $colorId === null ? null : ($colors[$colorId] ?? null);
                $variants[] = [
                    ...$existingVariant,
                    'color_id' => $colorId,
                    'size_id' => $sizeId,
                    'color_name' => $color['name'] ?? __('No color'),
                    'color_hex' => $color['hex_code'] ?? null,
                    'size_name' => $sizeId === null ? __('No size') : ($sizes[$sizeId] ?? __('No size')),
                    'has_custom_sale_price' => $existingVariant['has_custom_sale_price'] ?? false,
                    'sale_price' => $existingVariant['sale_price'] ?? $matrixState[$sharedPrefix.'sale_price'] ?? '0',
                    'cost_price' => $existingVariant['cost_price'] ?? $matrixState[$sharedPrefix.'cost_price'] ?? null,
                    'is_active' => $existingVariant['is_active'] ?? (bool) ($matrixState[$sharedPrefix.'is_active'] ?? true),
                ];
            }
        }
        $set('variants', $variants);
        $set('variant_count', count($variants));
    }

    private static function applySharedValues(
        Get $get,
        Set $set,
        string $sharedPrefix,
        bool $canUpdatePrices,
        bool $canUpdateReferenceCost,
    ): void {
        $values = [
            'is_active' => (bool) ($get($sharedPrefix.'is_active') ?? true),
        ];
        if ($canUpdatePrices) {
            $values['sale_price'] = $get($sharedPrefix.'sale_price');
        }
        if ($canUpdateReferenceCost) {
            $values['cost_price'] = $get($sharedPrefix.'cost_price');
        }

        $variants = (array) $get('variants');
        foreach ($variants as &$variant) {
            if (! is_array($variant)) {
                continue;
            }

            foreach ($values as $field => $value) {
                $variant[$field] = $value;
            }
        }
        unset($variant);

        $set('variants', $variants);
    }
}
