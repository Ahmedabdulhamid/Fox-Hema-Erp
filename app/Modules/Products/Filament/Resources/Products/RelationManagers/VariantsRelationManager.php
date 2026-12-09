<?php

namespace App\Modules\Products\Filament\Resources\Products\RelationManagers;

use App\Models\MoneyFormatter;
use App\Models\QuantityFormatter;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\ProductInventorySummary;
use App\Modules\InventoryCosting\Services\ProfitabilityCalculator;
use App\Modules\Products\Filament\MasterDetail;
use App\Modules\Products\Filament\ProductLifecycleActions;
use App\Modules\Products\Filament\ProductMutation;
use App\Modules\Products\Filament\Resources\Products\Schemas\ProductInfolist;
use App\Modules\Products\Filament\Resources\Products\Schemas\ProductVariantFields;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductLifecycleManager;
use App\Modules\Products\Services\ProductsAccess;
use App\Modules\Products\Services\ProductVariantManager;
use App\Modules\Products\Services\SellingPriceResolver;
use App\Modules\Products\Services\UnallocatedVariantService;
use App\Modules\Products\Services\VariantInventoryValuation;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Reactive;

class VariantsRelationManager extends RelationManager
{
    protected static string $relationship = 'variants';

    /** @var array<string, int>|null */
    private ?array $variantCountsByColor = null;

    /** @var array{unified: bool, shared: mixed}|null */
    #[Reactive]
    public ?array $pricingContext = null;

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

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Sellable variant'))->description(__('SKU and barcode are generated automatically when the variant is created. Prices are shared across locations.'))->columns(2)->schema(ProductVariantFields::make()),
        ]);
    }

    public function table(Table $table): Table
    {
        $canViewValuation = app(VariantInventoryValuation::class)->canView(auth()->user())
            && auth()->user()->can('view', $this->getOwnerRecord());
        $isSalePriceEditable = fn (ProductVariant $record): bool => ! $record->isUnallocated()
            && (! $this->usesUnifiedPrice() || $record->has_custom_sale_price)
            && auth()->user()->can('updateSalePrice', $record);

        return $table->extraAttributes(['class' => 'fox-product-variants-table'])
            ->heading(__('Variants & inventory identities'))->description(__('Unallocated pieces are separate inventory identities, not sellable size/color combinations.'))->emptyStateHeading(__('Add the first sellable variant'))->emptyStateDescription(__('Create a dimensionless variant for a simple product, or size/color variants for a variable product.'))->recordTitleAttribute('sku')->modifyQueryUsing(function (Builder $query): Builder {
                if (! app(ProductsAccess::class)->referenceCost(auth()->user())) {
                    $query->select(['product_variants.id', 'product_variants.uuid', 'product_id', 'unallocated_product_id', 'size_id', 'color_id', 'sku', 'barcode', 'sale_price', 'has_custom_sale_price', 'is_active', 'created_at', 'updated_at']);
                }

                return $query->with(['product.images', 'product.brand', 'images', 'size', 'color'])->withSum('stockBalances', 'quantity_on_hand');
            })->groups([
                Group::make('color.name')->label(__('Color'))->collapsible()->titlePrefixedWithLabel(false)
                    ->getTitleFromRecordUsing(fn (ProductVariant $record): string => $this->colorGroupTitle($record)),
                Group::make('size.name')->label(__('Size'))->collapsible()->titlePrefixedWithLabel(false)
                    ->getTitleFromRecordUsing(fn (ProductVariant $record): string => $record->size?->name ?? __('No size')),
            ])->defaultGroup('color.name')->collapsedGroupsByDefault()->columns([
                TextColumn::make('sku')->formatStateUsing(fn ($state, $record) => view('components.product-line-identity', ['variant' => $record, 'title' => $state]))
                    ->label(__('SKU'))->searchable()->width('12rem')->grow(false),
                TextColumn::make('barcode')->label(__('Barcode'))->searchable()->placeholder(__('No barcode'))
                    ->toggleable(isToggledHiddenByDefault: true)->width('12rem')->grow(false),
                TextColumn::make('variant_summary')->label(__('Variant'))->state('variant')
                    ->formatStateUsing(fn ($record) => view('components.variant-summary', ['variant' => $record]))
                    ->width('10rem')->grow(false),
                TextInputColumn::make('sale_price')->label(__('Effective selling price'))->width('8rem')->grow(false)
                    ->state(function (ProductVariant $record): mixed {
                        $price = $this->pricingContext === null
                            ? app(SellingPriceResolver::class)->resolve($record)
                            : ($this->usesUnifiedPrice() && ! $record->has_custom_sale_price ? $this->sharedSellingPrice() : $record->sale_price);

                        return is_numeric($price) ? QuantityFormatter::formatInput((string) $price) : $price;
                    })
                    ->type(fn (ProductVariant $record): string => $isSalePriceEditable($record) ? 'number' : 'text')
                    ->step('0.0001')->rules(['required', 'numeric', 'min:0', 'decimal:0,4'])
                    ->disabled(fn (ProductVariant $record): bool => ! $isSalePriceEditable($record))
                    ->updateStateUsing(fn (ProductVariant $record, mixed $state): string => ProductMutation::run(fn () => app(ProductVariantManager::class)->save(auth()->user(), $this->getOwnerRecord(), ['sale_price' => $state], $record))->sale_price),
                TextColumn::make('cost_price')->label(__('Reference cost'))
                    ->visible(fn (): bool => app(ProductsAccess::class)->referenceCost(auth()->user()))
                    ->formatStateUsing(fn ($state): string => MoneyFormatter::precise($state))->width('8rem')->grow(false),
                IconColumn::make('is_active')->label(__('Active'))->boolean()->alignCenter()->width('4rem')->grow(false),
                TextColumn::make('stock_balances_sum_quantity_on_hand')->label(__('product_lifecycle.stock_label'))->formatStateUsing(fn ($state): string => QuantityFormatter::format((string) ($state ?? 0)))->width('6rem')->grow(false),
                TextColumn::make('estimated_profitability')->label(__('Estimated profitability'))->toggleable(isToggledHiddenByDefault: true)->visible(fn (): bool => app(ProductsAccess::class)->referenceCost(auth()->user()))
                    ->state('estimated')->formatStateUsing(fn (ProductVariant $record) => view('components.profitability-summary', ['profitability' => app(ProfitabilityCalculator::class)->preview(
                        $this->usesUnifiedPrice() && ! $record->has_custom_sale_price ? $this->sharedSellingPrice() : $record->sale_price, $record->cost_price,
                    ), 'source' => __('Reference unit cost; before configured discounts and taxes')]))->width('10rem')->grow(false),
            ])->filters([TernaryFilter::make('is_active')->label(__('Active'))])->headerActions([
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
                    CreateAction::make()
                        ->modalSubmitActionLabel(__('Create variants'))
                        ->schema(ProductVariantFields::matrix())
                        ->using(function (array $data): ProductVariant {
                            $variants = $data['variants'] ?? [];
                            if ($variants === []) {
                                $variants[] = Arr::only($data, ['sale_price', 'cost_price', 'is_active']);
                            }

                            return ProductMutation::run(fn (): ProductVariant => DB::transaction(function () use ($variants): ProductVariant {
                                $createdVariant = null;
                                foreach ($variants as $variant) {
                                    $createdVariant = app(ProductVariantManager::class)->save(auth()->user(), $this->getOwnerRecord(), $variant);
                                }

                                return $createdVariant;
                            }), $this->getMountedActionSchema()?->getStatePath());
                        }),
                ])->label(__('Actions'))->icon('heroicon-m-ellipsis-vertical')->button(),
            ])->bulkActions([
                BulkAction::make('editSelectedVariants')->label(__('Edit selected variants'))->icon('heroicon-o-pencil-square')
                    ->schema([
                        TextInput::make('sale_price')->label(__('Sale price'))->numeric()->minValue(0)->step('0.0001')->formatStateUsing(fn (mixed $state): ?string => QuantityFormatter::formatInput($state)),
                        TextInput::make('cost_price')->label(__('Reference cost'))->numeric()->minValue(0)->step('0.0001')->formatStateUsing(fn (mixed $state): ?string => QuantityFormatter::formatInput($state))
                            ->visible(fn (): bool => app(ProductsAccess::class)->referenceCost(auth()->user())),
                        Select::make('is_active')->label(__('Active status'))->options(['keep' => __('Keep current'), '1' => __('Active'), '0' => __('Archived')])->default('keep')->required(),
                        Select::make('color_id')->label(__('Move to color'))->options(fn (): array => Color::query()->where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all())->searchable()->preload(),
                        Select::make('size_id')->label(__('Move single selected variant to size'))->options(fn (): array => Size::query()->where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all())->searchable()->preload(),
                    ])->action(function (Collection $records, array $data): void {
                        ProductMutation::run(fn () => DB::transaction(function () use ($records, $data): void {
                            if (filled($data['size_id'] ?? null) && $records->count() !== 1) {
                                throw ValidationException::withMessages(['size_id' => __('Choose one variant when changing size.')]);
                            }
                            foreach ($records as $record) {
                                $changes = array_filter([
                                    'sale_price' => $data['sale_price'] ?? null,
                                    'cost_price' => $data['cost_price'] ?? null,
                                    'color_id' => $data['color_id'] ?? null,
                                    'size_id' => $data['size_id'] ?? null,
                                ], static fn (mixed $value): bool => $value !== null && $value !== '');
                                if ($changes !== []) {
                                    app(ProductVariantManager::class)->save(auth()->user(), $this->getOwnerRecord(), $changes, $record);
                                }
                                if (($data['is_active'] ?? 'keep') !== 'keep' && (bool) $record->is_active !== (bool) $data['is_active']) {
                                    $data['is_active']
                                        ? app(ProductLifecycleManager::class)->reactivateVariant(auth()->user(), $record)
                                        : app(ProductLifecycleManager::class)->archiveVariant(auth()->user(), $record);
                                }
                            }
                        }), $this->getMountedActionSchema()?->getStatePath());
                    })->deselectRecordsAfterCompletion(),
            ])->recordActions([
                ActionGroup::make([
                    MasterDetail::action(fn (): array => ProductInfolist::variantDetails()),
                    Action::make('inventoryValuation')->label(__('Inventory Valuation'))->icon('heroicon-o-calculator')
                        ->visible($canViewValuation)
                        ->authorize(fn (ProductVariant $record): bool => (int) $record->product_id === (int) $this->getOwnerRecord()->id
                            && $canViewValuation)
                        ->modalHeading(__('Inventory Valuation'))->slideOver()->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                        ->modalContent(fn (ProductVariant $record) => view('components.variant-inventory-valuation-modal', ['variantId' => $record->id, 'productId' => $this->getOwnerRecord()->id])),
                    EditAction::make()->mutateRecordDataUsing(function (array $data): array {
                        if (! app(ProductsAccess::class)->referenceCost(auth()->user())) {
                            unset($data['cost_price']);
                        }

                        return $data;
                    })
                        ->using(fn (ProductVariant $record, array $data): ProductVariant => ProductMutation::run(fn () => app(ProductVariantManager::class)->save(auth()->user(), $this->getOwnerRecord(), $data, $record), $this->getMountedActionSchema()?->getStatePath())),
                    Action::make('barcodePreview')->label(__('Barcode preview'))->icon('heroicon-o-magnifying-glass-plus')
                        ->visible(fn (ProductVariant $record): bool => ! $record->isUnallocated())
                        ->authorize(fn (ProductVariant $record): bool => auth()->user()->can('view', $record) && auth()->user()->can('view', $this->getOwnerRecord()))
                        ->modalWidth('5xl')->modalSubmitAction(false)->modalContent(fn (ProductVariant $record) => view('components.variant-barcode', ['variant' => $record, 'compact' => false])),
                    Action::make('printBarcode')->label(__('Print barcode label'))->icon('heroicon-o-printer')
                        ->visible(fn (ProductVariant $record): bool => ! $record->isUnallocated())
                        ->authorize(fn (ProductVariant $record): bool => auth()->user()->can('view', $record) && auth()->user()->can('view', $this->getOwnerRecord()))
                        ->url(fn (ProductVariant $record): string => route('products.variants.barcode-label', $record))->openUrlInNewTab(),
                    ...ProductLifecycleActions::variantActions(),
                ])->label(__('More actions'))->icon('heroicon-m-ellipsis-vertical')->iconButton()->color('gray')->size('sm')->tooltip(__('More actions')),
            ]);
    }

    private function colorGroupTitle(ProductVariant $record): string
    {
        $this->variantCountsByColor ??= $this->getOwnerRecord()->variants()->selectRaw('color_id, COUNT(*) AS aggregate')
            ->groupBy('color_id')->pluck('aggregate', 'color_id')->map(fn (mixed $count): int => (int) $count)->all();
        $key = (string) ($record->color_id ?? '');
        $label = $record->color?->name ?? __('No color');

        return $label.' ('.($this->variantCountsByColor[$key] ?? 0).')';
    }
}
