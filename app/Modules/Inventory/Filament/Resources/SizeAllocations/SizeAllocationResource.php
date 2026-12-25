<?php

namespace App\Modules\Inventory\Filament\Resources\SizeAllocations;

use App\Filament\ActionMenu;
use App\Filament\RequestDisplayData;
use App\Models\NumericFormatter;
use App\Models\QuantityFormatter;
use App\Modules\Inventory\Filament\InventoryFilters;
use App\Modules\Inventory\Filament\Resources\SizeAllocations\Pages\CreateSizeAllocation;
use App\Modules\Inventory\Filament\Resources\SizeAllocations\Pages\EditSizeAllocation;
use App\Modules\Inventory\Filament\Resources\SizeAllocations\Pages\ListSizeAllocations;
use App\Modules\Inventory\Filament\Resources\SizeAllocations\Pages\ViewSizeAllocation;
use App\Modules\Inventory\Models\SizeAllocation;
use App\Modules\Inventory\Models\SizeAllocationItem;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\SizeAllocationPresentation;
use App\Modules\Inventory\Services\SizeAllocationService;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class SizeAllocationResource extends Resource
{
    protected static ?string $model = SizeAllocation::class;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string
    {
        return __('Inventory');
    }

    public static function getModelLabel(): string
    {
        return __('Size Allocation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Size Allocations');
    }

    public static function getNavigationItems(): array
    {
        return static::canAccess() ? parent::getNavigationItems() : [];
    }

    public static function getEloquentQuery(): Builder
    {
        return app(InventoryAccess::class)->scope(parent::getEloquentQuery(), auth()->user(), InventoryPermissions::ALLOCATIONS_VIEW)
            ->with(['product.images', 'product.brand', 'sourceVariant.images', 'sourceVariant.product.images', 'sourceVariant.product.brand', 'location', 'items.variant.size', 'items.variant.color',
                'items.movements' => fn ($q) => $q->select(['id', 'uuid', 'reference_type', 'reference_id'])]);
    }

    public static function form(Schema $schema): Schema
    {
        $presentation = app(SizeAllocationPresentation::class);
        $context = fn (Get $get, ?SizeAllocation $record): array => ['context' => $presentation->context(auth()->user(), $get('') ?? [], $record)];

        return $schema->components([
            View::make('components.size-allocation-workflow')->viewData($context),
            Section::make(__('Allocation context'))->description(__('Choose the brand, product and source stock before distributing quantities.'))
                ->extraAttributes(['class' => 'allocation-selectors'])->columns(['default' => 1, 'md' => 2, 'xl' => 5])->schema([
                    Select::make('brand_id')->label('1. '.__('Brand'))->required()->searchable()->preload()->live()->dehydrated(false)
                        ->default(fn (): ?string => isset($presentation->brands(auth()->user())['none']) ? 'none' : null)
                        ->placeholder(__('Select Brand'))
                        ->options(fn (?SizeAllocation $record): array => $presentation->brands(auth()->user(), record: $record))
                        ->getSearchResultsUsing(fn (string $search, ?SizeAllocation $record): array => $presentation->brands(auth()->user(), $search, $record))
                        ->getOptionLabelUsing(fn ($value, ?SizeAllocation $record): ?string => $presentation->brandLabel(auth()->user(), $value, $record))
                        ->noOptionsMessage(__('No eligible brands. Receive unallocated stock at an authorized location first.'))
                        ->noSearchResultsMessage(__('No eligible brands match your search.'))
                        ->helperText(fn (?SizeAllocation $record): ?string => $presentation->brands(auth()->user(), record: $record) === [] ? __('No eligible brands. Receive unallocated stock at an authorized location first.') : null)
                        ->disabledOn('edit')->afterStateUpdated(function (Set $set): void {
                            $set('product_id', null);
                            $set('location_id', null);
                            $set('allocation_colors', []);
                            $set('allocation_sizes', []);
                            $set('items', []);
                        }),
                    Select::make('product_id')->label('2. '.__('Product'))->required()->searchable()->preload()->live()
                        ->placeholder(__('Select Product'))->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || blank($get('brand_id')))->dehydrated()
                        ->options(fn (Get $get, ?SizeAllocation $record): array => $presentation->productOptions(auth()->user(), $get('brand_id'), record: $record))
                        ->getSearchResultsUsing(fn (Get $get, string $search, ?SizeAllocation $record): array => $presentation->productOptions(auth()->user(), $get('brand_id'), $search, $record))
                        ->getOptionLabelUsing(fn (Get $get, $value, ?SizeAllocation $record): ?string => $presentation->productLabel(auth()->user(), $get('brand_id'), $value, $record))
                        ->noOptionsMessage(__('No products with available unallocated stock for this brand.'))
                        ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                            $set('location_id', null);
                            $items = self::grid($state);
                            $set('allocation_colors', self::colorsFromGrid($items));
                            $set('allocation_sizes', self::sizesFromGrid($items));
                            $set('items', $items);
                        }),
                    Select::make('allocation_colors')->label('3. '.__('Colors'))->multiple()->searchable()->preload()->live()->dehydrated(false)->allowHtml()
                        ->placeholder(__('Select colors'))->options(fn (Get $get, ?SizeAllocation $record): array => $presentation->colors(auth()->user(), $get('product_id'), $record))
                        ->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || blank($get('product_id')))
                        ->afterStateUpdated(fn (Set $set, Get $get, ?SizeAllocation $record) => $set('items', self::grid($get('product_id'), $get('allocation_colors') ?? [], $get('allocation_sizes') ?? [], $get('items') ?? [], $record))),
                    Select::make('allocation_sizes')->label('4. '.__('Sizes'))->multiple()->searchable()->preload()->live()->dehydrated(false)
                        ->placeholder(__('Select sizes'))->options(fn (Get $get, ?SizeAllocation $record): array => $presentation->sizes(auth()->user(), $get('product_id'), $record))
                        ->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || blank($get('product_id')))
                        ->afterStateUpdated(fn (Set $set, Get $get, ?SizeAllocation $record) => $set('items', self::grid($get('product_id'), $get('allocation_colors') ?? [], $get('allocation_sizes') ?? [], $get('items') ?? [], $record))),
                    Select::make('location_id')->label('5. '.__('Location'))->required()->searchable()->preload()->live()
                        ->placeholder(__('Select source location'))->default(fn () => getPermissionsTeamId())
                        ->options(fn (Get $get, ?SizeAllocation $record): array => $presentation->locations(auth()->user(), $get('product_id'), $record))
                        ->getSearchResultsUsing(fn (Get $get, string $search, ?SizeAllocation $record): array => $presentation->locations(auth()->user(), $get('product_id'), $record, $search))
                        ->getOptionLabelUsing(fn (Get $get, $value, ?SizeAllocation $record): ?string => $presentation->locations(auth()->user(), $get('product_id'), $record, selectedId: $value)[$value] ?? null)
                        ->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || blank($get('product_id')))->dehydrated()
                        ->noOptionsMessage(__('No available unallocated stock at your authorized locations.'))
                        ->afterStateUpdated(fn (Set $set, Get $get, ?SizeAllocation $record) => $set('items', self::grid($get('product_id'), $get('allocation_colors') ?? [], $get('allocation_sizes') ?? [], $get('items') ?? [], $record))),
                ]),
            View::make('components.size-allocation-stock')->viewData($context),
            Grid::make(['default' => 1, 'lg' => 12])->extraAttributes(['class' => 'allocation-workspace'])->schema([
                Section::make(__('Allocate quantities by size'))->description(__('Select existing colors and sizes, then enter whole-piece quantities for each combination.'))
                    ->extraAttributes([
                        'class' => 'allocation-grid-card',
                        'data-allocation-size-label' => __('Size'),
                        'data-allocation-sizes-label' => __('Sizes'),
                    ])->columnSpan(['default' => 1, 'lg' => 8])->schema([
                        Repeater::make('items')->hiddenLabel()->defaultItems(0)->minItems(1)->maxItems(SizeAllocationService::maxCombinations())->reorderable(false)->addable(false)->deletable(false)
                            ->rules([fn (Get $get, ?SizeAllocation $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record, $presentation): void {
                                $state = $get('') ?? [];
                                $state['items'] = $value ?? [];
                                $context = $presentation->context(auth()->user(), $state, $record);
                                if ($context['too_many_combinations']) {
                                    $fail(__('Selection exceeds the :limit-combination allocation limit. Reduce selected colors or sizes.', ['limit' => SizeAllocationService::maxCombinations()]));
                                } elseif ($context['over_allocated']) {
                                    $fail(__('Allocation exceeds available unallocated stock at this location.'));
                                } elseif (! $context['is_valid']) {
                                    $fail(__('Choose eligible source stock and enter positive whole-piece quantities.'));
                                }
                            }])
                            ->table([TableColumn::make(__('Color / Size')), TableColumn::make(__('Allocate pieces')), TableColumn::make(__('Current available stock')), TableColumn::make(__('Quantity after allocation'))])
                            ->schema([
                                Hidden::make('variant_id')->nullable()->hidden()->dehydratedWhenHidden(),
                                Hidden::make('size_id')->required()->hidden()->dehydratedWhenHidden(),
                                Hidden::make('color_id')->nullable()->hidden()->dehydratedWhenHidden(),
                                TextEntry::make('size_display')->hiddenLabel()->state('variant')->formatStateUsing(fn (Get $get, ?SizeAllocation $record) => view('components.allocation-variant', ['variant' => self::presentationVariants($get, $record)->get($get('variant_id')), 'colorId' => $get('color_id'), 'colorName' => $get('color_label'), 'sizeName' => $get('size_label')])),
                                TextInput::make('quantity')->hiddenLabel()->required()->type('number')->step('1')->integer()->minValue(0)
                                    ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))->live(onBlur: true)
                                    ->rules(['regex:/^\d{1,14}(?:\.0{1,4})?$/D'])
                                    ->prefixAction(fn (): Action => Action::make('decrease')->label(__('Decrease quantity'))->icon('heroicon-m-minus')
                                        ->action(fn (TextInput $component, Get $get, Set $set) => $set($component, self::changeQuantity($get($component), -1))))
                                    ->suffixAction(fn (): Action => Action::make('increase')->label(__('Increase quantity'))->icon('heroicon-m-plus')
                                        ->action(fn (TextInput $component, Get $get, Set $set) => $set($component, self::changeQuantity($get($component), 1)))),
                                TextEntry::make('target_available')->hiddenLabel()->state(fn (Get $get): string => QuantityFormatter::format(self::balance($get)?->quantity_available ?? '0')),
                                TextEntry::make('target_after')->hiddenLabel()->state(function (Get $get): string {
                                    $quantity = (string) ($get('quantity') ?? '');

                                    return preg_match('/^\d{1,14}(?:\.0{1,4})?$/D', $quantity)
                                        ? QuantityFormatter::format((string) BigDecimal::of(self::balance($get)?->quantity_on_hand ?? '0')->plus($quantity)) : '—';
                                }),
                            ]),
                        Textarea::make('notes')->label(__('Notes / reference'))->rows(2)->maxLength(10000),
                        Text::make(__('Selected combinations are created as variants when this draft is saved. Stock moves only when the allocation is posted.')),
                        Text::make(__('Selection exceeds the :limit-combination allocation limit. Reduce selected colors or sizes.', ['limit' => SizeAllocationService::maxCombinations()]))
                            ->visible(fn (Get $get): bool => self::combinationLimitExceeded($get)),
                    ]),
                View::make('components.size-allocation-summary')->viewData($context)->columnSpan(['default' => 1, 'lg' => 4]),
            ]),
        ])->columns(1)->extraAttributes(['class' => 'allocation-form']);
    }

    public static function changeQuantity(mixed $quantity, int $change): string
    {
        if (! preg_match('/^\d{1,14}(?:\.0{1,4})?$/D', (string) $quantity)) {
            return '0';
        }

        return (string) BigDecimal::max(BigDecimal::of((string) $quantity)->plus($change), BigDecimal::zero())->toScale(0);
    }

    public static function eligibleProducts(): Builder
    {
        return app(SizeAllocationPresentation::class)->products(auth()->user());
    }

    private static function balance(Get $get): ?StockBalance
    {
        $locationId = $get('../../location_id');
        $variantIds = collect($get('../../items') ?? [])->pluck('variant_id')->filter()->unique()->sort()->values()->all();
        $balances = RequestDisplayData::remember('allocation-balances:'.json_encode([$locationId, $variantIds], JSON_THROW_ON_ERROR),
            fn () => app(InventoryAccess::class)->scope(StockBalance::query(), auth()->user(), InventoryPermissions::ALLOCATIONS_VIEW)
                ->whereIn('variant_id', $variantIds)->where('location_id', $locationId)->get()->keyBy('variant_id'));

        return $balances->get($get('variant_id'));
    }

    private static function presentationVariants(Get $get, ?SizeAllocation $record): Collection
    {
        $productId = $get('../../product_id');
        $variantIds = collect($get('../../items') ?? [])->pluck('variant_id')->filter(fn ($id): bool => is_scalar($id) && ctype_digit((string) $id))->unique()->sort()->values()->all();
        $key = 'fox.allocation-color.'.hash('sha256', json_encode([$productId, $record?->getKey(), $variantIds], JSON_THROW_ON_ERROR));
        if (! request()->attributes->has($key)) {
            $variants = app(SizeAllocationPresentation::class)->targets(auth()->user(), $productId, record: $record)
                ->whereKey($variantIds)->with(['color', 'size', 'images'])->get()->keyBy('id');
            request()->attributes->set($key, $variants);
        }

        return request()->attributes->get($key);
    }

    public static function grid(
        mixed $productId,
        ?array $colorIds = null,
        ?array $sizeIds = null,
        array $currentItems = [],
        ?SizeAllocation $record = null,
    ): array {
        return app(SizeAllocationPresentation::class)->grid(auth()->user(), $productId, $colorIds, $sizeIds, $currentItems, $record);
    }

    public static function colorsFromGrid(array $items): array
    {
        return collect($items)->pluck('color_id')->map(fn ($id) => $id === null ? 'none' : (string) $id)->unique()->values()->all();
    }

    public static function sizesFromGrid(array $items): array
    {
        return collect($items)->pluck('size_id')->map(fn ($id): string => (string) $id)->unique()->values()->all();
    }

    private static function combinationLimitExceeded(Get $get): bool
    {
        return SizeAllocationPresentation::combinationCount($get('allocation_colors'), $get('allocation_sizes')) > SizeAllocationService::maxCombinations();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            View::make('components.document-overview')->columnSpanFull(),
            TextEntry::make('reference')->label(__('Reference')),
            TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn (string $state): string => __(ucfirst($state))),
            TextEntry::make('product.name')->label(__('Product')),
            TextEntry::make('location.name')->label(__('Location')),
            TextEntry::make('createdBy.name')->label(__('Created by')),
            TextEntry::make('postedBy.name')->label(__('Posted by')),
            TextEntry::make('posted_at')->label(__('Posted at'))->dateTime(),
            TextEntry::make('notes')->label(__('Notes')),
            RepeatableEntry::make('items')->label(__('Allocated sizes'))->extraAttributes(['class' => 'erp-document-evidence'])
                ->table(array_map(fn ($label) => RepeatableEntry\TableColumn::make(__($label))->wrapHeader(),
                    ['SKU', 'Size', 'Color', 'Quantity', 'Linked stock movements']))->schema([
                        TextEntry::make('variant.sku')->label(__('SKU')),
                        TextEntry::make('variant.size.name')->label(__('Size')),
                        TextEntry::make('variant.color.name')->label(__('Color')),
                        TextEntry::make('quantity')->label(__('Quantity')),
                        TextEntry::make('movement_references')->label(__('Linked stock movements'))
                            ->state(fn ($record): string => $record->movements->pluck('display_reference')->implode(', ')),
                    ])->columnSpanFull(),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return InventoryFilters::configure($table)->columns([
            TextColumn::make('reference')->label(__('Reference'))->searchable(),
            TextColumn::make('product.name')->label(__('Product'))->searchable()->width('22rem')
                ->formatStateUsing(fn ($state, SizeAllocation $record) => view('components.inventory-product', ['variant' => $record->sourceVariant, 'title' => $state, 'truncateName' => true])),
            TextColumn::make('location.name')->label(__('Location')),
            TextColumn::make('allocated_quantity')->label(__('Allocated pieces'))->badge()->color('info')->alignEnd()
                ->state(fn (SizeAllocation $record): string => QuantityFormatter::format((string) $record->items->reduce(fn (BigDecimal $total, SizeAllocationItem $item): BigDecimal => $total->plus($item->quantity), BigDecimal::zero()))),
            TextColumn::make('status')->label(__('Document status'))->badge()->formatStateUsing(fn (string $state): string => __(ucfirst($state))),
            TextColumn::make('created_at')->label(__('Created at'))->dateTime(),
            TextColumn::make('posted_at')->label(__('Posted at'))->dateTime()->placeholder('—'),
        ])->filters([
            ...InventoryFilters::catalog(InventoryPermissions::ALLOCATIONS_VIEW, 'allocations', 'product_id', color: true),
            SelectFilter::make('status')->label(__('Document status'))->options(['draft' => __('Draft'), 'posted' => __('Posted'), 'cancelled' => __('Cancelled')]),
        ])->recordActions(ActionMenu::forTable([ViewAction::make(), EditAction::make()]))->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSizeAllocations::route('/'), 'create' => CreateSizeAllocation::route('/create'),
            'view' => ViewSizeAllocation::route('/{record}'), 'edit' => EditSizeAllocation::route('/{record}/edit'),
        ];
    }
}
