<?php

namespace App\Modules\Products\Filament\Resources\Products\Schemas;

use App\Filament\ReadModelCache;
use App\Models\QuantityFormatter;
use App\Modules\InventoryCosting\Services\ProfitabilityCalculator;
use App\Modules\Products\Filament\ProductMutation;
use App\Modules\Products\Filament\Resources\Colors\Schemas\ColorForm;
use App\Modules\Products\Filament\Resources\Sizes\Schemas\SizeForm;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductCatalogManager;
use App\Modules\Products\Services\ProductLifecycleManager;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn as RepeaterTableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Illuminate\Support\HtmlString;

class ProductVariantFields
{
    /** @return array<int, mixed> */
    public static function matrix(
        bool $duringProductCreation = false,
        array $existingCombinationKeys = [],
        array $existingVariants = [],
        array $excludedCombinationKeys = [],
        ?array $knownColorIds = null,
        ?array $knownSizeIds = null,
        ?Product $product = null,
    ): array {
        $sharedPrefix = $duringProductCreation ? 'variant_' : '';
        $isEditMode = $product !== null;
        $knownColorIds ??= collect($existingVariants)->pluck('color_id')->filter()->unique()->values()->all();
        $knownSizeIds ??= collect($existingVariants)->pluck('size_id')->filter()->unique()->values()->all();
        sort($knownColorIds);
        sort($knownSizeIds);
        if ($existingCombinationKeys === [] && $existingVariants !== []) {
            $existingCombinationKeys = collect($existingVariants)
                ->map(fn (array $variant): string => ($variant['color_id'] ?? 'none').':'.($variant['size_id'] ?? 'none'))->all();
        }
        $access = app(ProductsAccess::class);
        $canViewReferenceCost = $access->referenceCost(auth()->user());
        /** @var array<int, array{name: string, hex_code: ?string, label: string}>|null $colorCatalog */
        $colorCatalog = null;
        /** @var array<int, string>|null $sizeCatalog */
        $sizeCatalog = null;
        $loadColorCatalog = static function () use (&$colorCatalog, $knownColorIds): array {
            if ($colorCatalog === null) {
                $colorCatalog = app(ReadModelCache::class)->remember('catalog', ['variant-builder', 'colors', $knownColorIds], fn (): array => Color::query()
                    ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $knownColorIds))
                    ->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'hex_code'])
                    ->mapWithKeys(fn (Color $color): array => [$color->getKey() => [
                        'name' => $color->name,
                        'hex_code' => $color->hex_code,
                        'label' => view('components.inventory-color', ['color' => $color])->render(),
                    ]])->all());
            }

            return $colorCatalog;
        };
        $loadSizeCatalog = static function () use (&$sizeCatalog, $knownSizeIds): array {
            if ($sizeCatalog === null) {
                $sizeCatalog = app(ReadModelCache::class)->remember('catalog', ['variant-builder', 'sizes', $knownSizeIds], fn (): array => Size::query()
                    ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $knownSizeIds))
                    ->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
                    ->mapWithKeys(fn (Size $size): array => [$size->getKey() => $size->name])->all());
            }

            return $sizeCatalog;
        };
        $sync = static function (array $colorIds, array $sizeIds, array $matrixState, Set $set) use ($existingCombinationKeys, $existingVariants, $excludedCombinationKeys, $isEditMode, $knownColorIds, $knownSizeIds, $loadColorCatalog, $loadSizeCatalog, $sharedPrefix): void {
            self::syncMatrix(
                $set,
                $colorIds,
                $sizeIds,
                $colorIds === [] ? [] : $loadColorCatalog(),
                $sizeIds === [] ? [] : $loadSizeCatalog(),
                $matrixState,
                $sharedPrefix,
                $existingCombinationKeys,
                $existingVariants,
                $isEditMode,
                $knownColorIds,
                $knownSizeIds,
                $excludedCombinationKeys,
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
        $readMatrixState = static function (Select $component, mixed $livewire): array {
            $state = data_get($livewire, $component->getContainer()->getStatePath(), []);

            return is_array($state) ? $state : [];
        };
        $colors = Select::make('color_ids')->label(__('Colors'))
            ->options(fn (): array => array_map(fn (array $color): string => $color['label'], $loadColorCatalog()))
            ->multiple()->searchable()->preload()->allowHtml()->disabled(fn (): bool => ! $access->allows(auth()->user(), 'products.variants.create'))
            ->hint(fn (Get $get): string => __(':count selected', ['count' => count(self::selectedIds($get('color_ids')))]))
            ->helperText($isEditMode ? __('product_lifecycle.dimension_removal_help') : null)
            ->extraAttributes(['class' => 'fox-variant-multi-select fox-variant-color-select'])
            ->live(debounce: 250)
            ->afterStateUpdated(function (mixed $state, Select $component, $livewire, Set $set) use ($readMatrixState, $sync): void {
                $matrixState = $readMatrixState($component, $livewire);
                $sync(
                    self::selectedIds($state),
                    self::selectedIds($matrixState['size_ids'] ?? []),
                    $matrixState,
                    $set,
                );
            });
        $sizes = Select::make('size_ids')->label(__('Sizes'))
            ->options(fn (): array => $loadSizeCatalog())
            ->multiple()->searchable()->preload()->disabled(fn (): bool => ! $access->allows(auth()->user(), 'products.variants.create'))
            ->hint(fn (Get $get): string => __(':count selected', ['count' => count(self::selectedIds($get('size_ids')))]))
            ->helperText($isEditMode ? __('product_lifecycle.dimension_removal_help') : null)
            ->extraAttributes(['class' => 'fox-variant-multi-select fox-variant-size-select'])
            ->live(debounce: 250)
            ->afterStateUpdated(function (mixed $state, Select $component, $livewire, Set $set) use ($readMatrixState, $sync): void {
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
                ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.create'))
                ->action(function (Get $get, Set $set) use ($loadColorCatalog, $syncFromFormState): void {
                    $colorIds = array_keys($loadColorCatalog());
                    $set('color_ids', $colorIds);
                    $syncFromFormState($colorIds, self::selectedIds($get('size_ids')), $get, $set);
                }),
            Action::make('clearColors')->label(__('product_lifecycle.clear'))->link()->size('xs')
                ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.create'))
                ->action(fn (Get $get, Set $set) => $syncFromFormState(
                    [],
                    self::selectedIds($get('size_ids')),
                    $get,
                    $set,
                )),
            Action::make('createColor')->label(__('product_lifecycle.create_color'))->icon('heroicon-o-plus')->iconButton()->color('gray')->size('xs')
                ->schema(ColorForm::components())
                ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.create'))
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
                ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.create'))
                ->action(function (Get $get, Set $set) use ($loadSizeCatalog, $syncFromFormState): void {
                    $sizeIds = array_keys($loadSizeCatalog());
                    $set('size_ids', $sizeIds);
                    $syncFromFormState(self::selectedIds($get('color_ids')), $sizeIds, $get, $set);
                }),
            Action::make('clearSizes')->label(__('product_lifecycle.clear'))->link()->size('xs')
                ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.create'))
                ->action(fn (Get $get, Set $set) => $syncFromFormState(
                    self::selectedIds($get('color_ids')),
                    [],
                    $get,
                    $set,
                )),
            Action::make('createSize')->label(__('product_lifecycle.create_size'))->icon('heroicon-o-plus')->iconButton()->color('gray')->size('xs')
                ->schema(SizeForm::components())
                ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.create'))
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

        $tableColumns = static function () use ($canViewReferenceCost, $isEditMode): array {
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
            if ($isEditMode) {
                $columns[] = RepeaterTableColumn::make(__('product_lifecycle.variant_actions'))->alignCenter()->width('3.5rem');
            }

            return $columns;
        };

        $fields = [
            $colors,
            $sizes,
            Hidden::make('variant_count')->default(0)->dehydrated(false),
            View::make('products.variant-bulk-pricing')->viewData(fn ($livewire, Get $get): array => [
                'variants' => (array) $get('variants'),
                'statePath' => $duringProductCreation ? 'data.variants' : 'variantEditorData.variants',
                'canViewReferenceCost' => $canViewReferenceCost,
                'canUpdatePrices' => $access->allows(auth()->user(), 'products.update_prices'),
                'unifiedPricing' => $duringProductCreation ? (bool) $get('../../has_fixed_selling_price') : $livewire->usesUnifiedPrice(),
            ])->columnSpanFull(),
        ];
        $variantRepeater = Repeater::make('variants')->label(fn (Get $get): HtmlString => new HtmlString(
            e(__($isEditMode ? 'product_lifecycle.variants_to_edit' : ($existingCombinationKeys === [] ? 'product_lifecycle.review_variants' : 'product_lifecycle.variant_add.new_combinations'))).'<span class="fox-variant-count" aria-label="'.e(__('product_lifecycle.variant_add.new_combinations')).'">'.(int) ($get('variant_count') ?? 0).'</span>',
        ))
            ->table($tableColumns)
            ->schema(self::make(duringProductCreation: $duringProductCreation, matrixRow: true, product: $product))
            ->defaultItems(0)->compact()->reorderable(false)->addable(false)->columnSpanFull()
            ->extraAttributes(['class' => 'fox-variant-matrix'])
            ->afterStateUpdated(fn (mixed $state, Set $set) => $set('variant_count', count((array) $state)))
            ->deleteAction(fn (Action $action): Action => $action
                ->label(__('product_lifecycle.remove_variant'))
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->size('xs')
                ->visible(fn (Get $get): bool => ! $isEditMode || blank($get('variant_id')))
                ->before(function (array $arguments, Repeater $component): void {
                    $rows = (array) $component->getRawState();
                    $row = $rows[$arguments['item']] ?? null;
                    if (! is_array($row) || filled($row['variant_id'] ?? null)) {
                        return;
                    }

                    $key = ($row['color_id'] ?? 'none').':'.($row['size_id'] ?? 'none');
                    $livewire = $component->getLivewire();
                    $livewire->excludedVariantCombinationKeys = array_values(array_unique([
                        ...$livewire->excludedVariantCombinationKeys,
                        $key,
                    ]));
                }));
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

    public static function make(bool $duringProductCreation = false, bool $batchVariantCreation = false, bool $matrixRow = false, ?Product $product = null): array
    {
        $access = app(ProductsAccess::class);
        $isEditMode = $product !== null;
        if ($matrixRow) {
            $fields = [
                Hidden::make('variant_id'),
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
            $active->disabled(fn (): bool => ! $access->allows(
                auth()->user(),
                $isEditMode ? 'products.variants.update' : 'products.variants.create',
            ) || ($isEditMode && ! (auth()->user()?->can('update', $product) ?? false)));
        }
        if ($access->referenceCost(auth()->user())) {
            $costPrice = TextInput::make('cost_price')->label(__('product_lifecycle.reference_cost'))->numeric()->minValue(0)->step('0.0001')->live(onBlur: true)->formatStateUsing(fn (mixed $state): ?string => QuantityFormatter::formatInput($state))->disabled(! $access->allows(auth()->user(), 'products.update_reference_cost'))->dehydrated($access->allows(auth()->user(), 'products.update_reference_cost'));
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

        if ($matrixRow && $product !== null) {
            $fields[] = SchemaActions::make([
                ActionGroup::make([
                    Action::make('archiveVariant')->label(__('product_lifecycle.archive'))->icon('heroicon-o-archive-box')->color('warning')
                        ->visible(fn (Get $get): bool => (bool) $get('is_active')
                            && $access->allows(auth()->user(), 'products.variants.update')
                            && (auth()->user()?->can('update', $product) ?? false))
                        ->requiresConfirmation()->action(function (Get $get, Set $set) use ($product): void {
                            $variant = $product->variants()->whereKey($get('variant_id'))->firstOrFail();
                            ProductMutation::run(fn () => app(ProductLifecycleManager::class)->archiveVariant(auth()->user(), $variant), 'variantEditorData');
                            $set('is_active', false);
                            Notification::make()->title(__('product_lifecycle.variant_archived'))->success()->send();
                        }),
                    Action::make('reactivateVariant')->label(__('product_lifecycle.reactivate'))->icon('heroicon-o-arrow-path')->color('success')
                        ->visible(fn (Get $get): bool => ! (bool) $get('is_active')
                            && $access->allows(auth()->user(), 'products.variants.update')
                            && (auth()->user()?->can('update', $product) ?? false))
                        ->requiresConfirmation()->action(function (Get $get, Set $set) use ($product): void {
                            $variant = $product->variants()->whereKey($get('variant_id'))->firstOrFail();
                            ProductMutation::run(fn () => app(ProductLifecycleManager::class)->reactivateVariant(auth()->user(), $variant), 'variantEditorData');
                            $set('is_active', true);
                            Notification::make()->title(__('product_lifecycle.variant_reactivated'))->success()->send();
                        }),
                    Action::make('deleteVariant')->label(__('product_lifecycle.delete'))->icon('heroicon-o-trash')->color('danger')
                        ->visible(fn (): bool => $access->allows(auth()->user(), 'products.variants.delete'))
                        ->requiresConfirmation()->action(function (Get $get, $livewire) use ($product): void {
                            $variantId = (int) $get('variant_id');
                            $variant = $product->variants()->whereKey($variantId)->firstOrFail();
                            $key = ($variant->color_id ?? 'none').':'.($variant->size_id ?? 'none');
                            ProductMutation::run(fn () => app(ProductLifecycleManager::class)->deleteVariant(auth()->user(), $variant), 'variantEditorData');
                            $livewire->excludedVariantCombinationKeys = array_values(array_unique([
                                ...$livewire->excludedVariantCombinationKeys,
                                $key,
                            ]));
                            $livewire->variantEditorData['variants'] = array_values(array_filter(
                                $livewire->variantEditorData['variants'] ?? [],
                                fn (array $row): bool => (int) ($row['variant_id'] ?? 0) !== $variantId,
                            ));
                            $livewire->variantEditorData['variant_count'] = count($livewire->variantEditorData['variants']);
                            Notification::make()->title(__('product_lifecycle.deleted'))->success()->send();
                        }),
                ])
                    ->label(__('product_lifecycle.variant_actions'))
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->iconButton()
                    ->color('gray')
                    ->size('xs')
                    ->tooltip(__('product_lifecycle.variant_actions'))
                    ->dropdownPlacement('bottom-end')
                    ->visible(fn (Get $get): bool => filled($get('variant_id'))
                        && (($access->allows(auth()->user(), 'products.variants.update')
                                && (auth()->user()?->can('update', $product) ?? false))
                            || $access->allows(auth()->user(), 'products.variants.delete'))),
            ])->alignEnd();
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
        array $existingCombinationKeys = [],
        array $existingVariants = [],
        bool $isEditMode = false,
        array $knownColorIds = [],
        array $knownSizeIds = [],
        array $excludedCombinationKeys = [],
    ): void {
        $colorIds = array_values(array_filter($colorIds, fn (int|string $id): bool => array_key_exists($id, $colors)));
        $sizeIds = array_values(array_filter($sizeIds, fn (int|string $id): bool => array_key_exists($id, $sizes)));

        if (! $isEditMode && $colorIds === [] && $sizeIds === []) {
            $set('variants', []);
            $set('variant_count', 0);

            return;
        }

        $currentVariants = collect((array) ($matrixState['variants'] ?? []));
        $currentByCombination = $currentVariants->keyBy(
            fn (array $variant): string => ($variant['color_id'] ?? 'none').':'.($variant['size_id'] ?? 'none'),
        );
        $currentById = $currentVariants->filter(fn (array $variant): bool => filled($variant['variant_id'] ?? null))
            ->keyBy(fn (array $variant): int => (int) $variant['variant_id']);
        $variants = [];

        if ($isEditMode) {
            foreach ($existingVariants as $initialVariant) {
                $variantId = (int) $initialVariant['variant_id'];
                $colorId = $initialVariant['color_id'] ?? null;
                $sizeId = $initialVariant['size_id'] ?? null;
                if (($colorId !== null && ! in_array((int) $colorId, $colorIds, true))
                    || ($sizeId !== null && ! in_array((int) $sizeId, $sizeIds, true))) {
                    continue;
                }
                $variant = $currentById->get($variantId, $initialVariant);
                $color = $colorId === null ? null : ($colors[$colorId] ?? null);
                $variants[] = [
                    ...$initialVariant,
                    ...$variant,
                    'variant_id' => $variantId,
                    'color_id' => $colorId,
                    'size_id' => $sizeId,
                    'color_name' => $color['name'] ?? ($initialVariant['color_name'] ?? __('No color')),
                    'color_hex' => $color['hex_code'] ?? ($initialVariant['color_hex'] ?? null),
                    'size_name' => $sizeId === null ? __('No size') : ($sizes[$sizeId] ?? ($initialVariant['size_name'] ?? __('No size'))),
                ];
            }
        }

        $newColorIds = array_values(array_diff($colorIds, $knownColorIds));
        $newSizeIds = array_values(array_diff($sizeIds, $knownSizeIds));
        foreach ($colorIds === [] ? [null] : $colorIds as $colorId) {
            foreach ($sizeIds === [] ? [null] : $sizeIds as $sizeId) {
                $key = ($colorId ?? 'none').':'.($sizeId ?? 'none');
                if (in_array($key, $existingCombinationKeys, true)
                    || in_array($key, $excludedCombinationKeys, true)
                    || ($isEditMode
                        && ! in_array($colorId, $newColorIds, true)
                        && ! in_array($sizeId, $newSizeIds, true))) {
                    continue;
                }
                $existingVariant = $currentByCombination->get($key, []);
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
}
