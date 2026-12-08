<?php

namespace App\Modules\Products\Filament;

use App\Models\QuantityFormatter;
use App\Modules\Products\Enums\ProductStatus;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Services\ProductLifecycleManager;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductLifecycleActions
{
    /** @return list<Action> */
    public static function productActions(): array
    {
        return [
            Action::make('archive')->label(__('product_lifecycle.archive'))->icon('heroicon-o-archive-box')->color('warning')
                ->visible(fn (Product $record): bool => $record->status !== ProductStatus::Archived && auth()->user()->can('update', $record))
                ->requiresConfirmation()->modalHeading(__('product_lifecycle.archive_product_heading'))
                ->modalDescription(fn (Product $record): string => self::archiveDescription($record))
                ->action(fn (Product $record) => self::run(fn () => app(ProductLifecycleManager::class)->archiveProduct(auth()->user(), $record), 'product_archived', 'archive_blocked')),
            Action::make('reactivate')->label(__('product_lifecycle.reactivate'))->icon('heroicon-o-arrow-path')->color('success')
                ->visible(fn (Product $record): bool => $record->status === ProductStatus::Archived && auth()->user()->can('update', $record))
                ->requiresConfirmation()->modalHeading(__('product_lifecycle.reactivate_heading'))
                ->action(fn (Product $record) => self::run(fn () => app(ProductLifecycleManager::class)->reactivateProduct(auth()->user(), $record), 'product_reactivated', 'reactivate_blocked')),
            Action::make('permanentDelete')->label(__('product_lifecycle.delete'))->icon('heroicon-o-trash')->color('danger')
                ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.view')
                    && app(ProductsAccess::class)->allows(auth()->user(), 'products.delete'))
                ->requiresConfirmation(fn (Product $record): bool => app(ProductLifecycleManager::class)->canDeleteProduct($record))
                ->modalHeading(__('product_lifecycle.delete_heading'))->modalDescription(__('product_lifecycle.delete_description'))
                ->action(fn (Product $record) => self::run(fn () => app(ProductLifecycleManager::class)->deleteProduct(auth()->user(), $record), 'deleted', 'delete_blocked')),
        ];
    }

    /** @return list<Action> */
    public static function variantActions(): array
    {
        return [
            Action::make('archive')->label(__('product_lifecycle.archive'))->icon('heroicon-o-archive-box')->color('warning')
                ->visible(fn (ProductVariant $record): bool => $record->is_active && ! $record->isUnallocated() && auth()->user()->can('update', $record))
                ->requiresConfirmation()->modalHeading(__('product_lifecycle.archive_variant_heading'))
                ->modalDescription(fn (ProductVariant $record): string => self::archiveDescription($record))
                ->action(fn (ProductVariant $record) => self::run(fn () => app(ProductLifecycleManager::class)->archiveVariant(auth()->user(), $record), 'variant_archived', 'archive_blocked')),
            Action::make('reactivate')->label(__('product_lifecycle.reactivate'))->icon('heroicon-o-arrow-path')->color('success')
                ->visible(fn (ProductVariant $record): bool => ! $record->is_active && ! $record->isUnallocated() && auth()->user()->can('update', $record))
                ->requiresConfirmation()->modalHeading(__('product_lifecycle.reactivate_heading'))
                ->action(fn (ProductVariant $record) => self::run(fn () => app(ProductLifecycleManager::class)->reactivateVariant(auth()->user(), $record), 'variant_reactivated', 'reactivate_blocked')),
            Action::make('permanentDelete')->label(__('product_lifecycle.delete'))->icon('heroicon-o-trash')->color('danger')
                ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.view')
                    && app(ProductsAccess::class)->allows(auth()->user(), 'products.variants.delete'))
                ->requiresConfirmation(fn (ProductVariant $record): bool => app(ProductLifecycleManager::class)->canDeleteVariant($record))
                ->modalHeading(__('product_lifecycle.delete_heading'))->modalDescription(__('product_lifecycle.delete_description'))
                ->action(fn (ProductVariant $record) => self::run(fn () => app(ProductLifecycleManager::class)->deleteVariant(auth()->user(), $record), 'deleted', 'delete_blocked')),
        ];
    }

    /** @return list<BulkAction> */
    public static function productBulkActions(): array
    {
        return [
            self::bulk('archiveSelected', 'archive', 'archiveProduct'),
            self::bulk('reactivateSelected', 'reactivate', 'reactivateProduct'),
            self::bulk('deleteSelected', 'delete', 'deleteProduct', 'danger'),
        ];
    }

    private static function bulk(string $name, string $label, string $method, string $color = 'gray'): BulkAction
    {
        return BulkAction::make($name)->label(__('product_lifecycle.bulk.'.$label))->color($color)->requiresConfirmation()
            ->visible(fn (): bool => app(ProductsAccess::class)->allows(auth()->user(), 'products.view')
                && app(ProductsAccess::class)->allows(auth()->user(), $method === 'deleteProduct' ? 'products.delete' : 'products.update'))
            ->modalDescription($method === 'archiveProduct' ? __('product_lifecycle.bulk.archive_description') : null)
            ->action(function (Collection $records) use ($method): void {
                $successful = 0;
                $blocked = [];
                foreach ($records as $record) {
                    try {
                        app(ProductLifecycleManager::class)->{$method}(auth()->user(), $record);
                        $successful++;
                    } catch (ValidationException $exception) {
                        $blocked[] = $record->name.': '.implode(' ', array_merge(...array_values($exception->errors())));
                    }
                }
                Notification::make()->title(__('product_lifecycle.bulk.result', ['successful' => $successful, 'blocked' => count($blocked)]))
                    ->body($blocked === [] ? null : implode("\n", array_slice($blocked, 0, 10)))->color($blocked !== [] ? 'warning' : 'success')->send();
            })->deselectRecordsAfterCompletion();
    }

    private static function archiveDescription(Product|ProductVariant $record): string
    {
        $stock = DB::table('stock_balances')
            ->when($record instanceof ProductVariant, fn ($query) => $query->where('variant_id', $record->id))
            ->when($record instanceof Product, fn ($query) => $query
                ->join('product_variants', 'product_variants.id', '=', 'stock_balances.variant_id')
                ->where('product_variants.product_id', $record->id))
            ->selectRaw('COALESCE(SUM(quantity_on_hand), 0) AS on_hand, COALESCE(SUM(quantity_reserved), 0) AS reserved')
            ->first();

        return __('product_lifecycle.archive_description', [
            'on_hand' => QuantityFormatter::format((string) $stock->on_hand),
            'reserved' => QuantityFormatter::format((string) $stock->reserved),
        ]);
    }

    private static function run(callable $operation, string $successMessage, string $failureMessage): mixed
    {
        try {
            $result = $operation();
            Notification::make()->title(__('product_lifecycle.'.$successMessage))->success()->send();

            return $result;
        } catch (ValidationException $exception) {
            Notification::make()->title(__('product_lifecycle.'.$failureMessage))->body(implode(' ', array_merge(...array_values($exception->errors()))))->danger()->send();

            return null;
        }
    }
}
