<?php

namespace App\Modules\Products\Services;

use App\Filament\ReadModelCache;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Products\Enums\ProductStatus;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductLifecycleManager
{
    /** @return list<string> */
    public function archiveBlockers(ProductVariant $variant, bool $individual = true): array
    {
        return $individual && $variant->isUnallocated()
            ? [__('product_lifecycle.blockers.structural_variant')]
            : [];
    }

    /** @return list<string> */
    public function archiveProductBlockers(Product $product): array
    {
        return [];
    }

    public function archiveProduct(User $actor, Product $product): Product
    {
        $this->authorizeProductUpdate($actor, $product);

        return DB::transaction(function () use ($product): Product {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->reject($this->archiveProductBlockers($product));
            $product->forceFill(['status' => ProductStatus::Archived->value, 'is_active' => false])->save();
            $this->invalidateCatalog($product);

            return $product->refresh();
        });
    }

    public function reactivateProduct(User $actor, Product $product): Product
    {
        $this->authorizeProductUpdate($actor, $product);

        return DB::transaction(function () use ($product): Product {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $product->forceFill(['status' => ProductStatus::Active->value])->save();
            app(ProductCommercialEligibility::class)->refresh($product);
            $this->invalidateCatalog($product);

            return $product->refresh();
        });
    }

    public function archiveVariant(User $actor, ProductVariant $variant): ProductVariant
    {
        $this->authorizeVariantUpdate($actor, $variant);

        return DB::transaction(function () use ($variant): ProductVariant {
            ModuleRegistryLock::acquire();
            $variant = ProductVariant::whereKey($variant->id)->lockForUpdate()->firstOrFail();
            $this->reject($this->archiveBlockers($variant));
            $variant->forceFill(['is_active' => false])->save();
            $product = $variant->product;
            app(ProductCommercialEligibility::class)->refresh($product);
            $this->invalidateCatalog($product);

            return $variant->refresh();
        });
    }

    public function reactivateVariant(User $actor, ProductVariant $variant): ProductVariant
    {
        $this->authorizeVariantUpdate($actor, $variant);

        return DB::transaction(function () use ($variant): ProductVariant {
            ModuleRegistryLock::acquire();
            $variant = ProductVariant::whereKey($variant->id)->lockForUpdate()->firstOrFail();
            if ($variant->isUnallocated()) {
                $this->reject([__('product_lifecycle.blockers.structural_variant')]);
            }
            $variant->forceFill(['is_active' => true])->save();
            $product = $variant->product;
            app(ProductCommercialEligibility::class)->refresh($product);
            $this->invalidateCatalog($product);

            return $variant->refresh();
        });
    }

    public function canDeleteProduct(Product $product): bool
    {
        return $this->productDeletionBlockers($product) === [];
    }

    public function canDeleteVariant(ProductVariant $variant): bool
    {
        return $this->variantDeletionBlockers($variant) === [];
    }

    /** @return list<string> */
    public function productDeletionBlockers(Product $product): array
    {
        $product = Product::query()->findOrFail($product->id);
        $blockers = $this->statusDeletionBlockers($product->status);
        $references = app(ProductReferenceChecker::class)->productReferences($product);

        if ($references !== []) {
            $blockers[] = $this->referenceDeletionReason($references, $product->status === ProductStatus::Archived);
        }
        if ($product->variants()->whereNotNull('unallocated_product_id')->exists()) {
            $blockers[] = __('product_lifecycle.blockers.structural_product_variant', [
                'alternative' => $product->status === ProductStatus::Archived
                    ? ''
                    : ' '.__('product_lifecycle.archive_alternative'),
            ]);
        }

        return $blockers;
    }

    /** @return list<string> */
    public function variantDeletionBlockers(ProductVariant $variant): array
    {
        $variant = ProductVariant::query()->with('product')->findOrFail($variant->id);
        $blockers = $variant->isUnallocated()
            ? [__('product_lifecycle.blockers.structural_variant')]
            : [];
        $blockers = [...$blockers, ...$this->statusDeletionBlockers($variant->product->status)];
        $references = app(ProductReferenceChecker::class)->variantReferences($variant);

        if ($references !== []) {
            $blockers[] = $this->referenceDeletionReason(
                $references,
                $variant->product->status === ProductStatus::Archived || ! $variant->is_active,
                ! $variant->is_active,
            );
        }

        return $blockers;
    }

    public function deleteProduct(User $actor, Product $product): bool
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.delete');

        try {
            return DB::transaction(function () use ($product): bool {
                ModuleRegistryLock::acquire();
                $product = Product::whereKey($product->id)->lockForUpdate()->with('variants')->firstOrFail();
                $this->rejectDeletion($this->productDeletionBlockers($product));
                foreach ($product->variants as $variant) {
                    foreach ($variant->images()->get() as $image) {
                        app(ProductImageManager::class)->removeRecord($image);
                    }
                    $variant->delete();
                }
                foreach ($product->images()->get() as $image) {
                    app(ProductImageManager::class)->removeRecord($image);
                }
                $this->invalidateCatalog($product);

                return (bool) $product->delete();
            });
        } catch (QueryException $exception) {
            $this->rejectConstraintViolation($exception, 'product_lifecycle.blockers.deletion_constraint');
        }
    }

    public function deleteVariant(User $actor, ProductVariant $variant): bool
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.variants.delete');

        try {
            return DB::transaction(function () use ($variant): bool {
                ModuleRegistryLock::acquire();
                $variant = ProductVariant::whereKey($variant->id)->lockForUpdate()->with('product')->firstOrFail();
                $this->rejectDeletion($this->variantDeletionBlockers($variant));
                foreach ($variant->images()->get() as $image) {
                    app(ProductImageManager::class)->removeRecord($image);
                }
                $deleted = (bool) $variant->delete();
                app(ProductCommercialEligibility::class)->refresh($variant->product);
                $this->invalidateCatalog($variant->product);

                return $deleted;
            });
        } catch (QueryException $exception) {
            $this->rejectConstraintViolation($exception, 'product_lifecycle.blockers.deletion_constraint');
        }
    }

    private function authorizeProductUpdate(User $actor, Product $product): void
    {
        abort_unless($actor->can('update', $product), 403);
    }

    private function authorizeVariantUpdate(User $actor, ProductVariant $variant): void
    {
        abort_unless($actor->can('update', $variant), 403);
    }

    private function invalidateCatalog(Product $product): void
    {
        app(ReadModelCache::class)->invalidateAfterCommit('catalog', $product->getConnection());
    }

    /** @return list<string> */
    private function statusDeletionBlockers(ProductStatus $status): array
    {
        return match ($status) {
            ProductStatus::Draft => [],
            ProductStatus::Active => [__('product_lifecycle.blockers.active_product')],
            ProductStatus::Archived => [__('product_lifecycle.blockers.archived_product')],
        };
    }

    /** @param list<string> $references */
    private function referenceDeletionReason(array $references, bool $isArchived, bool $isVariantArchived = false): string
    {
        $labels = array_map(fn (string $table): string => __('product_lifecycle.references.'.$table), $references);

        return __('product_lifecycle.blockers.references', [
            'references' => implode(', ', $labels),
            'archived' => $isVariantArchived ? ' '.__('product_lifecycle.blockers.archived_variant') : '',
            'alternative' => $isArchived ? '' : ' '.__('product_lifecycle.archive_alternative'),
        ]);
    }

    /** @param list<string> $blockers */
    private function rejectDeletion(array $blockers): void
    {
        if ($blockers !== []) {
            throw ValidationException::withMessages(['record' => $blockers]);
        }
    }

    private function rejectConstraintViolation(QueryException $exception, string $message): never
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        if (! in_array($sqlState, ['23000', '23503'], true)) {
            throw $exception;
        }

        throw ValidationException::withMessages(['record' => [__($message)]]);
    }

    /** @param list<string> $blockers */
    private function reject(array $blockers): void
    {
        if ($blockers !== []) {
            throw ValidationException::withMessages(['record' => implode(' ', $blockers).' '.__('product_lifecycle.archive_guidance')]);
        }
    }
}
