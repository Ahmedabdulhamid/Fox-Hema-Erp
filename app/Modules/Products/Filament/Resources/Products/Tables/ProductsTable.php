<?php

namespace App\Modules\Products\Filament\Resources\Products\Tables;

use App\Filament\ActionMenu;
use App\Models\MoneyFormatter;
use App\Models\QuantityFormatter;
use App\Modules\Products\Filament\ProductLifecycleActions;
use App\Modules\Products\Filament\Resources\Products\ProductResource;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductExport as ExportRecord;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Products\Services\ProductExport;
use App\Modules\Products\Services\ProductImportAccess;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table->modifyQueryUsing(function (Builder $query): Builder {
            $query->with(['images' => fn ($images) => $images->where('disk', 'public')->with('variant:id,product_id,color_id,unallocated_product_id')
                ->orderByRaw('product_variant_id IS NULL DESC')->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id')])->withMin('variants', 'sale_price')->withMax('variants', 'sale_price');
            $query->addSelect(['stock_quantity' => DB::table('stock_balances')->join('product_variants', 'product_variants.id', '=', 'stock_balances.variant_id')->selectRaw('COALESCE(SUM(stock_balances.quantity_on_hand), 0)')->whereColumn('product_variants.product_id', 'products.id')]);
            if (app(ProductsAccess::class)->referenceCost(auth()->user())) {
                $query->withMin('variants', 'cost_price');
            }

            return $query;
        })->columns([
            ImageColumn::make('thumbnail')->label(__('Image'))->getStateUsing(function (Product $record): ?string {
                $media = app(CommercialMedia::class);

                return $media->productImagePath($media->productPath($record), 128);
            })
                ->disk('public')->defaultImageUrl(asset('images/product-placeholder.svg'))->imageSize(48),
            TextColumn::make('name')->label(__('Name'))->searchable(query: function (Builder $query, string $search): Builder {
                return $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')->orWhere('default_sku', 'like', '%'.$search.'%')->orWhereHas('variants', fn (Builder $variants): Builder => $variants->where('sku', 'like', '%'.$search.'%')->orWhere('barcode', 'like', '%'.$search.'%'));
                });
            })->sortable()->limit(48)->tooltip(fn (Product $record): string => $record->name),
            IconColumn::make('is_active')->toggleable(isToggledHiddenByDefault: true)->label(__('Active'))->boolean(),
            TextColumn::make('default_sku')->label(__('Catalog SKU')),
            TextColumn::make('brand.name')->toggleable(isToggledHiddenByDefault: true)->label(__('Brand')),
            TextColumn::make('category.name')->toggleable(isToggledHiddenByDefault: true)->label(__('Category')),
            TextColumn::make('variants_min_sale_price')->label(__('Sale price from'))->state(fn ($record) => $record->has_fixed_selling_price ? $record->sale_price : $record->variants_min_sale_price)->formatStateUsing(fn ($state): string => MoneyFormatter::precise($state))->placeholder(__('No variants')),
            TextColumn::make('variants_max_sale_price')->label(__('Sale price to'))->state(fn ($record) => $record->has_fixed_selling_price ? $record->sale_price : $record->variants_max_sale_price)->formatStateUsing(fn ($state): string => MoneyFormatter::precise($state))->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('variants_min_cost_price')->toggleable(isToggledHiddenByDefault: true)->label(__('Reference cost from'))->formatStateUsing(fn ($state): string => MoneyFormatter::precise($state))->visible(fn (): bool => app(ProductsAccess::class)->referenceCost(auth()->user())),
            TextColumn::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(ucfirst($state->value)))->badge()->color(fn ($state): string => match ($state->value) {
                'active' => 'success', 'draft' => 'warning', default => 'gray'
            }),
            TextColumn::make('stock_quantity')->label(__('product_lifecycle.stock_label'))->formatStateUsing(fn ($state): string => QuantityFormatter::format((string) ($state ?? 0)))->sortable(),
            TextColumn::make('variants_count')->label(__('Variants'))->counts('variants')])->filters([TernaryFilter::make('is_active')->label(__('Active')),
                SelectFilter::make('status')->label(__('Status'))->options(['draft' => __('Draft'), 'active' => __('Active'), 'archived' => __('Archived')]),
                SelectFilter::make('brand')->label(__('Brand'))->relationship('brand', 'name')->searchable()->preload(),
                SelectFilter::make('category')->label(__('Category'))->relationship('category', 'name')->searchable()->preload(),
                Filter::make('missing_variants')->label(__('Missing variants'))->query(fn (Builder $query): Builder => $query->doesntHave('variants'))])->defaultSort('name')->recordAction(null)->recordActions(ActionMenu::forTable([
                    ViewAction::make(), EditAction::make(), ...ProductLifecycleActions::productActions(),
                ]))->headerActions([
                    ActionGroup::make([
                        Action::make('importExcel')->label(__('product_import.title'))->icon('heroicon-o-arrow-up-tray')
                            ->visible(fn (): bool => app(ProductImportAccess::class)->allows(auth()->user()))
                            ->url(fn (): string => ProductResource::getUrl('import')),
                        Action::make('exportAll')->label(__('product_export.all'))->icon('heroicon-o-arrow-down-tray')
                            ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.view'))
                            ->action(fn () => self::exportProducts(ProductResource::getEloquentQuery())),
                        Action::make('exportHistory')->label(__('product_export.history'))->icon('heroicon-o-clock')
                            ->modalContent(fn () => view('products.export-history', ['exports' => ExportRecord::where('actor_id', auth()->id())
                                ->where('location_id', getPermissionsTeamId())->latest('id')->limit(20)->get()]))
                            ->modalSubmitAction(false)->modalCancelActionLabel(__('Close')),
                    ])->label(__('Excel'))->icon('heroicon-o-table-cells')->button()->color('gray'),
                ])->toolbarActions([
                    BulkActionGroup::make([
                        ...ProductLifecycleActions::productBulkActions(),
                        BulkAction::make('exportSelected')->label(__('product_export.selected'))->icon('heroicon-o-arrow-down-tray')
                            ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.view'))
                            ->fetchSelectedRecords(false)
                            ->action(fn (BulkAction $action) => self::exportProducts($action->getSelectedRecordsQuery()))
                            ->deselectRecordsAfterCompletion(),
                    ])->label(__('product_lifecycle.bulk.selected_actions')),
                ]);
    }

    private static function exportProducts(Builder $query): void
    {
        try {
            app(ProductExport::class)->request(auth()->user(), $query);
            Notification::make()->title(__('product_export.queued'))->success()->send();
        } catch (ValidationException $exception) {
            Notification::make()->title(__('product_export.failed'))->body(implode(' ', $exception->validator->errors()->all()))->danger()->send();

        }
    }
}
