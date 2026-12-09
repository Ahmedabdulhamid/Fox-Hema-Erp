<?php

namespace App\Modules\Products\Filament\Resources\Products\Schemas;

use App\Filament\ReadModelCache;
use App\Models\QuantityFormatter;
use App\Modules\Products\Enums\ProductStatus;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Products\Services\ProductAssignmentManager;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('product-configuration')->tabs([
                Tab::make(__('Product Information'))->icon('heroicon-o-cube')->schema([
                    Grid::make(['default' => 1, 'lg' => 3])->schema([
                        Section::make(__('Catalog information'))->icon('heroicon-o-book-open')->columns(2)->columnSpan(['default' => 1, 'lg' => 2])->schema([
                            TextInput::make('name')->label(__('Product name'))->required()->maxLength(255)->columnSpanFull(),
                            Select::make('brand_id')->label(__('Brand'))->relationship('brand', 'name')->searchable()->preload()->options(fn (): array => app(ReadModelCache::class)->options('catalog', Brand::query()->orderBy('name')->limit(50))),
                            Select::make('category_id')->label(__('Product category'))->relationship('category', 'name')->searchable()->preload()->live()->options(fn (): array => app(ReadModelCache::class)->options('catalog', Category::query()->orderBy('name')->limit(50))),
                            Select::make('status')->label(__('Status'))->options(['draft' => __('Draft'), 'active' => __('Active'), 'archived' => __('Archived')])
                                ->disableOptionWhen(fn (string $value): bool => $value === 'archived')
                                ->disabled(fn (?Product $record): bool => $record?->status === ProductStatus::Archived)
                                ->default('draft')->required()->live(),
                        ]),
                        Section::make(__('Product preview'))->icon('heroicon-o-eye')->columnSpan(['default' => 1, 'lg' => 1])->schema([
                            ImageEntry::make('preview_image')->hiddenLabel()->disk('public')->height(200)
                                ->state(fn (?Product $record): ?string => $record ? app(CommercialMedia::class)->productPath($record) : null)
                                ->defaultImageUrl(asset('images/product-placeholder.svg')),
                            TextEntry::make('preview_name')->hiddenLabel()->weight('bold')->state(fn (Get $get): string => $get('name') ?: __('New product')),
                            TextEntry::make('preview_status')->label(__('Status'))->badge()->color(fn (Get $get): string => match ($get('status')) {
                                'active' => 'success',
                                'archived' => 'gray',
                                default => 'warning',
                            })->state(fn (Get $get): string => __(ucfirst($get('status') ?: 'draft'))),
                        ]),
                    ]),
                    Section::make(__('Selling prices'))->icon('heroicon-o-currency-dollar')->columns(2)->schema([
                        Toggle::make('has_fixed_selling_price')->label(__('Fixed selling price'))->default(false)->live()
                            ->afterStateUpdated(function (bool $state, Get $get, Set $set): void {
                                if ($state) {
                                    return;
                                }
                                foreach ($get('variants') ?? [] as $key => $variant) {
                                    if (($variant['sale_price'] ?? null) === null || $variant['sale_price'] === '') {
                                        $set('variants.'.$key.'.sale_price', $get('sale_price') ?? '0.0000');
                                    }
                                }
                            })
                            ->disabled(fn (): bool => ! app(ProductsAccess::class)->allows(auth()->user(), 'products.update_prices'))
                            ->dehydrated(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.update_prices')),
                        TextInput::make('sale_price')->label(__('Shared selling price'))->type('number')->inputMode('decimal')->minValue(0)->step('0.0001')->live(debounce: 300)
                            ->formatStateUsing(fn (mixed $state): ?string => QuantityFormatter::formatInput($state))
                            ->rules(['numeric', 'decimal:0,4', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D'])
                            ->required(fn (Get $get): bool => (bool) $get('has_fixed_selling_price'))
                            ->visible(fn (Get $get): bool => (bool) $get('has_fixed_selling_price'))
                            ->disabled(fn (): bool => ! app(ProductsAccess::class)->allows(auth()->user(), 'products.update_prices'))
                            ->dehydrated(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.update_prices')),
                        Text::make(__('Individual prices are preserved when fixed pricing is enabled. Save the product before editing variant prices.')),
                    ]),
                    Section::make(__('Description'))->icon('heroicon-o-document-text')->schema([
                        RichEditor::make('description')->label(__('Product description'))->toolbarButtons([['bold', 'italic', 'underline', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList', 'blockquote'], ['undo', 'redo']])->columnSpanFull(),
                    ]),
                ]),
                Tab::make(__('Variants'))->icon('heroicon-o-squares-2x2')->visible(fn (string $operation): bool => $operation === 'create')->schema([
                    Text::make(__('Variant creation is unavailable for your account.'))->visible(fn (): bool => ! app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.create')),
                    Grid::make(['default' => 1])->columnSpanFull()->extraAttributes(['class' => 'fox-variant-tab'])
                        ->schema(ProductVariantFields::matrix(duringProductCreation: true))
                        ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.create')),
                ]),
                Tab::make(__('Taxes'))->icon('heroicon-o-receipt-percent')->schema([

                    ProductAssignmentSelect::make('taxes', 'tax_ids'),
                    Text::make(__('Assignments require an active module and assignment permissions.'))->visible(fn (): bool => ! app(ProductAssignmentManager::class)->canAssign(auth()->user(), 'taxes')),
                ]),
                Tab::make(__('Discounts'))->icon('heroicon-o-tag')->schema([
                    ProductAssignmentSelect::make('discounts', 'discount_ids'),
                    Text::make(__('Assignments require an active module and assignment permissions.'))->visible(fn (): bool => ! app(ProductAssignmentManager::class)->canAssign(auth()->user(), 'discounts')),
                ]),
                Tab::make(__('Images'))->icon('heroicon-o-photo')->visible(fn (string $operation): bool => $operation === 'create')->schema([
                    Text::make(__('Image creation is unavailable for your account.'))->visible(fn (): bool => ! app(ProductsAccess::class)->allows(auth()->user(), 'products.images.create')),
                    Repeater::make('images')->label(__('product_lifecycle.images.color_groups'))->defaultItems(0)->addActionLabel(__('product_lifecycle.images.add_color_group'))->columns(2)->reorderable(false)->compact()
                        ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.images.create'))->schema([
                            Select::make('color_id')->label(__('Color'))->options(fn (Get $get): array => Color::query()->whereIn('id', collect($get('../../variants') ?? [])->pluck('color_id')->filter()->unique())->orderBy('sort_order')->pluck('name', 'id')->all())->searchable()->preload()->helperText(__('product_lifecycle.images.general_hint')),
                            ProductImageFields::multipleUpload()->label(__('product_lifecycle.images.upload'))->required()->columnSpanFull(),
                            ...ProductImageFields::metadata(),
                        ]),
                ]),
            ])->columnSpanFull(),
        ]);
    }
}
