<?php

namespace App\Modules\Products\Filament\Resources\Products\RelationManagers;

use App\Modules\Products\Filament\ProductMutation;
use App\Modules\Products\Filament\Resources\Products\Schemas\ProductImageFields;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Services\ProductImageManager;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;

class ImagesRelationManager extends RelationManager
{
    protected static string $relationship = 'images';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Images');
    }

    protected static function getModelLabel(): ?string
    {
        return __('Image');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('view', $ownerRecord) ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            ProductImageFields::upload()->required(fn (string $operation): bool => $operation === 'create'),
            Select::make('product_variant_id')->label(__('Variant (optional)'))->options(fn (): array => $this->getOwnerRecord()->variants()->with(['size', 'color'])->get()
                ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->id => view('components.variant-summary', ['variant' => $variant])->render()])->all())->searchable()->allowHtml(),
            ...ProductImageFields::metadata(),
        ]);
    }

    public function table(Table $table): Table
    {
        $access = app(ProductsAccess::class);

        return $table->recordTitleAttribute('alt_text')->defaultSort('sort_order')->modifyQueryUsing(fn ($query) => $query
            ->whereIn('product_images.id', ProductImage::query()->selectRaw('MIN(id)')->groupBy('product_id', 'disk', 'path'))
            ->with(['variant.color', 'product.images.variant.size', 'product.images.variant.color']))->columns([
                ImageColumn::make('path')->label(__('Image'))->disk(fn (ProductImage $record): string => $record->disk)->imageSize(56),
                TextColumn::make('color')->label(__('Color'))->state(function (ProductImage $record): HtmlString|string {
                    $color = $record->variant?->color;
                    if ($color === null) {
                        return __('General product');
                    }

                    return new HtmlString('<span class="inline-flex items-center gap-2"><span class="size-4 rounded-full border border-gray-300 dark:border-gray-600" style="background-color:'.e($color->hex_code ?: '#d1d5db').'"></span>'.e($color->name).'</span>');
                })->html(),
                TextColumn::make('sizes')->label(__('product_lifecycle.images.sizes'))->state(fn (ProductImage $record): string => $record->product->images
                    ->where('disk', $record->disk)->where('path', $record->path)->pluck('variant.size.name')->filter()->unique()->join(', ') ?: '—')->wrap(),
                TextColumn::make('alt_text')->label(__('Alternative text'))->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_primary')->label(__('Primary image'))->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sort_order')->label(__('Sort order'))->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])->headerActions([
                ActionGroup::make([
                    Action::make('editColorImages')->label(__('product_lifecycle.images.edit_color'))->icon('heroicon-o-swatch')
                        ->modalHeading(__('product_lifecycle.images.edit_color'))
                        ->modalSubmitActionLabel(__('product_lifecycle.images.save'))
                        ->schema([
                            Select::make('color_id')->label(__('Color'))->options(fn (): array => Color::query()
                                ->whereIn('id', $this->getOwnerRecord()->variants()->whereNotNull('color_id')->select('color_id'))
                                ->orderBy('sort_order')->pluck('name', 'id')->all())->required()->searchable()->preload(),
                            ProductImageFields::multipleUpload()->label(__('product_lifecycle.images.upload'))->required(),
                            TextInput::make('alt_text')->label(__('Alternative text'))->maxLength(255),
                            TextInput::make('sort_order')->label(__('Sort order'))->integer()->minValue(0)->maxValue(4294967295)->default(0)->required(),
                            Toggle::make('replace_variant_images')->label(__('product_lifecycle.images.replace_variant_images'))->default(false),
                        ])->authorize(fn (): bool => $access->allows(auth()->user(), 'products.images.update')
                            && $access->allows(auth()->user(), 'products.images.create'))
                        ->action(fn (array $data) => ProductMutation::run(
                            fn () => app(ProductImageManager::class)->replaceColorImages(auth()->user(), $this->getOwnerRecord(), $data),
                            $this->getMountedActionSchema()?->getStatePath(),
                        )),
                    Action::make('editVariantImages')->label(__('product_lifecycle.images.edit_variant'))->icon('heroicon-o-pencil-square')
                        ->modalHeading(__('product_lifecycle.images.edit_variant'))
                        ->modalSubmitActionLabel(__('product_lifecycle.images.save'))
                        ->schema([
                            Select::make('product_variant_id')->label(__('Variant'))->options(fn (): array => $this->getOwnerRecord()->variants()
                                ->whereNull('unallocated_product_id')->with(['size', 'color'])->orderBy('id')->get()
                                ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->id => view('components.variant-summary', ['variant' => $variant])->render()])->all())
                                ->required()->searchable()->preload()->allowHtml(),
                            ProductImageFields::multipleUpload()->label(__('product_lifecycle.images.upload'))->required(),
                            TextInput::make('alt_text')->label(__('Alternative text'))->maxLength(255),
                            TextInput::make('sort_order')->label(__('Sort order'))->integer()->minValue(0)->maxValue(4294967295)->default(0)->required(),
                        ])->authorize(fn (): bool => $access->allows(auth()->user(), 'products.images.update')
                            && $access->allows(auth()->user(), 'products.images.create'))
                        ->action(fn (array $data) => ProductMutation::run(
                            fn () => app(ProductImageManager::class)->replaceVariantImages(auth()->user(), $this->getOwnerRecord(), $data),
                            $this->getMountedActionSchema()?->getStatePath(),
                        )),
                    Action::make('addGeneralImages')->label(__('product_lifecycle.images.add_general'))->icon('heroicon-o-photo')
                        ->modalHeading(__('product_lifecycle.images.add_general'))
                        ->modalSubmitActionLabel(__('product_lifecycle.images.save'))
                        ->schema([
                            ProductImageFields::multipleUpload()->label(__('product_lifecycle.images.upload'))->required(),
                            ...ProductImageFields::metadata(),
                        ])->authorize(fn (): bool => $access->allows(auth()->user(), 'products.images.create'))
                        ->action(fn (array $data) => ProductMutation::run(
                            fn () => app(ProductImageManager::class)->saveManyForColor(auth()->user(), $this->getOwnerRecord(), $data),
                            $this->getMountedActionSchema()?->getStatePath(),
                        )),
                ])->label(__('product_lifecycle.images.edit_images'))->icon('heroicon-o-photo')->button(),
            ])->emptyStateHeading(__('product_lifecycle.images.no_images'))->recordActions([
                Action::make('setProductCover')->label(__('product_lifecycle.images.set_product_cover'))->icon('heroicon-o-photo')->iconButton()
                    ->tooltip(__('product_lifecycle.images.set_product_cover'))
                    ->visible(fn (): bool => $access->allows(auth()->user(), 'products.images.update'))
                    ->action(fn (ProductImage $record): ProductImage => ProductMutation::run(
                        fn () => app(ProductImageManager::class)->setProductCover(auth()->user(), $this->getOwnerRecord(), $record),
                    )),
                EditAction::make()->label(__('Edit'))->iconButton()->tooltip(__('Edit'))->mutateRecordDataUsing(fn (array $data): array => Arr::only($data, ['product_variant_id', 'alt_text', 'sort_order', 'is_primary']))->using(fn (ProductImage $record, array $data): ProductImage => ProductMutation::run(fn () => app(ProductImageManager::class)->save(auth()->user(), $this->getOwnerRecord(), $data, $record), $this->getMountedActionSchema()?->getStatePath())),
                DeleteAction::make()->label(__('Remove'))->iconButton()->tooltip(__('Remove'))->using(fn (ProductImage $record): bool => ProductMutation::run(fn () => app(ProductImageManager::class)->deleteShared(auth()->user(), $this->getOwnerRecord(), $record))),
            ]);
    }
}
