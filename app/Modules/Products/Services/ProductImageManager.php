<?php

namespace App\Modules\Products\Services;

use App\Filament\ReadModelCache;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Products\Jobs\GenerateProductImageDerivatives;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Models\ProductVariant;
use App\Support\SharedPrivateStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductImageManager
{
    private const CLEANUP_DELAY_HOURS = 24;

    public function saveForColor(User $actor, Product $product, array $data): ProductImage
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.create');
        $colorId = $data['color_id'] ?? null;
        unset($data['color_id']);

        if (blank($colorId)) {
            return $this->save($actor, $product, $data);
        }

        $variants = $product->variants()->whereNull('unallocated_product_id')->where('color_id', $colorId)->orderBy('id')->get();
        if ($variants->isEmpty()) {
            throw ValidationException::withMessages(['color_id' => __('The selected color is not available for this product.')]);
        }

        return DB::transaction(function () use ($actor, $product, $data, $variants): ProductImage {
            $image = $this->save($actor, $product, [...$data, 'product_variant_id' => $variants->first()->id]);
            $image->forceFill(['is_color_shared' => true])->save();
            foreach ($variants->skip(1) as $variant) {
                $this->copyImageToVariant($image, $variant->id);
            }

            return $image;
        });
    }

    /** @return Collection<int, ProductImage> */
    public function saveManyForColor(User $actor, Product $product, array $data): Collection
    {
        $uploads = Arr::wrap($data['upload'] ?? []);
        if ($uploads === []) {
            throw ValidationException::withMessages(['upload' => __('Select at least one image.')]);
        }

        return DB::transaction(function () use ($actor, $product, $data, $uploads): Collection {
            return collect($uploads)->values()->map(function (UploadedFile $upload, int $index) use ($actor, $product, $data): ProductImage {
                return $this->saveForColor($actor, $product, [
                    ...$data,
                    'upload' => $upload,
                    'sort_order' => ((int) ($data['sort_order'] ?? 0)) + $index,
                    'is_primary' => $index === 0 && (bool) ($data['is_primary'] ?? false),
                ]);
            });
        });
    }

    /** @return Collection<int, ProductImage> */
    public function replaceColorImages(User $actor, Product $product, array $data): Collection
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.update');
        app(ProductsAccess::class)->authorize($actor, 'products.images.create');
        $colorId = $data['color_id'] ?? null;
        if (blank($colorId)) {
            throw ValidationException::withMessages(['color_id' => __('The selected color is not available for this product.')]);
        }
        Validator::make(['color_id' => $colorId], ['color_id' => ['required', 'integer', Rule::exists('colors', 'id')]])->validate();
        $uploads = Arr::wrap($data['upload'] ?? []);
        if ($uploads === []) {
            throw ValidationException::withMessages(['upload' => __('Select at least one image.')]);
        }
        Validator::make($data, ['replace_variant_images' => ['sometimes', 'boolean']])->validate();
        $replaceVariantImages = (bool) ($data['replace_variant_images'] ?? false);
        unset($data['replace_variant_images']);

        return DB::transaction(function () use ($actor, $product, $data, $colorId, $uploads, $replaceVariantImages): Collection {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $variantIds = $product->variants()->whereNull('unallocated_product_id')->where('color_id', $colorId)->orderBy('id')->lockForUpdate()->pluck('id');
            if ($variantIds->isEmpty()) {
                throw ValidationException::withMessages(['color_id' => __('The selected color is not available for this product.')]);
            }

            $images = $product->images()->whereIn('product_variant_id', $variantIds)->lockForUpdate()->get();
            $sharedKeys = $images->groupBy(fn (ProductImage $image): string => $image->disk.'|'.$image->path)
                ->filter(fn (Collection $assignments): bool => $assignments->contains(fn (ProductImage $image): bool => $image->is_color_shared)
                    || ($variantIds->count() > 1
                        && $assignments->pluck('product_variant_id')->unique()->count() === $variantIds->count()))
                ->keys()->flip();
            foreach ($images as $image) {
                if ($replaceVariantImages || $sharedKeys->has($image->disk.'|'.$image->path)) {
                    $this->removeRecord($image);
                }
            }

            return $this->saveManyForColor($actor, $product, [
                ...$data,
                'color_id' => $colorId,
                'upload' => $uploads,
                'is_primary' => false,
            ]);
        });
    }

    /** @return Collection<int, ProductImage> */
    public function replaceVariantImages(User $actor, Product $product, array $data): Collection
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.update');
        app(ProductsAccess::class)->authorize($actor, 'products.images.create');
        $variantId = $data['product_variant_id'] ?? null;
        Validator::make(['product_variant_id' => $variantId], [
            'product_variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where('product_id', $product->id)],
        ])->validate();
        $uploads = Arr::wrap($data['upload'] ?? []);
        if ($uploads === []) {
            throw ValidationException::withMessages(['upload' => __('Select at least one image.')]);
        }

        return DB::transaction(function () use ($actor, $product, $data, $variantId, $uploads): Collection {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $variant = $product->variants()->whereKey($variantId)->whereNull('unallocated_product_id')->lockForUpdate()->firstOrFail();
            $colorVariantIds = $product->variants()->whereNull('unallocated_product_id')
                ->where('color_id', $variant->color_id)->orderBy('id')->pluck('id');
            $images = $product->images()->whereIn('product_variant_id', $colorVariantIds)->lockForUpdate()->get();
            $sharedKeys = $images->groupBy(fn (ProductImage $image): string => $image->disk.'|'.$image->path)
                ->filter(fn (Collection $assignments): bool => $assignments->contains(fn (ProductImage $image): bool => $image->is_color_shared)
                    || $assignments->pluck('product_variant_id')->unique()->count() > 1)
                ->keys()->flip();

            foreach ($images->where('product_variant_id', $variant->id) as $image) {
                if (! $sharedKeys->has($image->disk.'|'.$image->path)) {
                    $this->removeRecord($image);
                }
            }

            return collect($uploads)->values()->map(function (UploadedFile $upload, int $index) use ($actor, $product, $variant, $data): ProductImage {
                return $this->save($actor, $product, [
                    ...$data,
                    'product_variant_id' => $variant->id,
                    'upload' => $upload,
                    'sort_order' => ((int) ($data['sort_order'] ?? 0)) + $index,
                    'is_primary' => false,
                ]);
            });
        });
    }

    public function setProductCover(User $actor, Product $product, ProductImage $image): ProductImage
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.update');

        return DB::transaction(function () use ($product, $image): ProductImage {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $image = $product->images()->whereKey($image->id)->lockForUpdate()->firstOrFail();
            if ($image->disk !== 'public' || ! str_starts_with($image->path, 'products/') || ! Storage::disk($image->disk)->exists($image->path)) {
                throw ValidationException::withMessages(['record' => __('product_lifecycle.images.choose_available')]);
            }

            $product->images()->whereNull('product_variant_id')->whereKeyNot($image->id)->update(['is_primary' => false]);
            if ($image->product_variant_id !== null) {
                $image = $image->replicate(['uuid']);
                $image->product_variant_id = null;
                $image->is_color_shared = false;
                $image->is_primary = true;
                $image->save();
            } else {
                $image->is_primary = true;
                $image->save();
            }
            app(ReadModelCache::class)->invalidateAfterCommit('catalog', $product->getConnection());

            return $image;
        });
    }

    public function copyColorImagesToVariant(Product $product, ProductVariant $variant): void
    {
        if ($variant->color_id === null) {
            return;
        }

        $sourceVariants = $product->variants()->whereNull('unallocated_product_id')
            ->where('color_id', $variant->color_id)->whereKeyNot($variant->id)->pluck('id');
        $images = $product->images()->whereIn('product_variant_id', $sourceVariants)
            ->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id')->get()
            ->groupBy(fn (ProductImage $image): string => $image->disk.'|'.$image->path)
            ->filter(fn (Collection $assignments): bool => $assignments->contains(fn (ProductImage $image): bool => $image->is_color_shared)
                || ($sourceVariants->count() > 1
                    && $assignments->pluck('product_variant_id')->unique()->count() === $sourceVariants->count()))
            ->map->first();

        $hasPrimary = false;
        foreach ($images as $image) {
            $copy = $image->replicate(['uuid']);
            $copy->product_variant_id = $variant->id;
            $copy->is_color_shared = true;
            $copy->is_primary = $image->is_primary && ! $hasPrimary;
            $copy->save();
            $hasPrimary = $hasPrimary || $copy->is_primary;
        }
    }

    private function copyImageToVariant(ProductImage $image, int $variantId): ProductImage
    {
        if ($image->is_primary) {
            ProductImage::query()->where('product_variant_id', $variantId)->update(['is_primary' => false]);
        }

        $copy = $image->replicate(['uuid']);
        $copy->product_variant_id = $variantId;
        $copy->is_color_shared = true;
        $copy->save();

        return $copy;
    }

    public function save(User $actor, Product $product, array $data, ?ProductImage $image = null): ProductImage
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.'.($image ? 'update' : 'create'));
        abort_if(array_key_exists('path', $data) || array_key_exists('disk', $data) || (isset($data['product_id']) && $data['product_id'] != $product->id), 403);
        $data = $this->validateData($data, $product, $image);
        $upload = $data['upload'];
        $newPath = null;
        try {
            if ($upload instanceof UploadedFile) {
                $newPath = $this->storeImmutableUpload($upload, 'products/'.$product->id);
                if (DB::transactionLevel() > 0) {
                    DB::afterRollBack(fn () => $this->cleanupRolledBackUpload($newPath));
                }
                $this->enqueue('public', $newPath, now()->addHour());
            }

            return DB::transaction(function () use ($product, $data, $image, $newPath): ProductImage {
                ModuleRegistryLock::acquire();
                $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
                $image = $image ? $product->images()->whereKey($image->id)->lockForUpdate()->firstOrFail() : new ProductImage(['product_id' => $product->id]);
                $previousVariantId = $image->product_variant_id;
                $image->fill(Arr::only($data, ['product_variant_id', 'alt_text', 'sort_order', 'is_primary']));
                if ($image->exists && array_key_exists('product_variant_id', $data)
                    && ($previousVariantId === null ? null : (int) $previousVariantId)
                        !== ($image->product_variant_id === null ? null : (int) $image->product_variant_id)) {
                    $image->is_color_shared = false;
                }
                if ($image->product_variant_id !== null && ! $product->variants()->whereKey($image->product_variant_id)->exists()) {
                    throw ValidationException::withMessages(['product_variant_id' => __('The variant must belong to this product.')]);
                }
                if ($newPath !== null) {
                    $image->disk = 'public';
                    $image->path = $newPath;
                }
                if ($image->is_primary) {
                    $product->images()->where('product_variant_id', $image->product_variant_id)->when($image->exists, fn ($query) => $query->whereKeyNot($image->id))->update(['is_primary' => false]);
                }
                $image->save();
                app(ReadModelCache::class)->invalidateAfterCommit('catalog', $product->getConnection());
                if ($newPath !== null) {
                    DB::table('product_image_cleanup_tasks')->where('disk', 'public')->where('path', $newPath)->delete();
                    GenerateProductImageDerivatives::dispatch('public', $newPath)->afterCommit();
                }

                return $image;
            });
        } catch (Throwable $exception) {
            if ($newPath !== null) {
                $this->enqueue('public', $newPath);
            }
            throw $exception;
        }
    }

    /** Publish new local media with exclusive creation; an existing path is never overwritten. */
    public function storeImmutableUpload(UploadedFile $upload, string $directory): string
    {
        if (config('filesystems.disks.public.driver') !== 'local' || ! preg_match('~\A(?:products/[1-9][0-9]*|brands/icons)\z~D', $directory)) {
            throw new \RuntimeException('Immutable media requires the local public disk.');
        }
        $extension = match ($upload->getMimeType()) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => throw new \RuntimeException('Unsupported image content.')
        };
        $disk = Storage::disk('public');
        $this->ensureSharedDirectory($disk->path(''), $directory);
        $path = $directory.'/'.Str::uuid().'.'.$extension;
        app(ProductImportImageAllocation::class)->record($path);
        $output = @fopen($disk->path($path), 'xb');
        if ($output === false) {
            throw new \RuntimeException('The image could not be created without overwriting.');
        }
        try {
            $this->enqueue('public', $path);
            $input = fopen($upload->getRealPath(), 'rb');
            if ($input === false) {
                throw new \RuntimeException('The image could not be read.');
            }
            try {
                if (stream_copy_to_stream($input, $output) !== $upload->getSize() || ! fflush($output)) {
                    throw new \RuntimeException('The image could not be stored.');
                }
            } finally {
                fclose($input);
            }
        } catch (Throwable $failure) {
            fclose($output);
            $disk->delete($path);
            throw $failure;
        }
        fclose($output);

        return $path;
    }

    private function ensureSharedDirectory(string $root, string $directory): string
    {
        return app(SharedPrivateStorage::class)->directory($root, $directory, 'create');
    }

    private function cleanupRolledBackUpload(string $path): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(fn () => $this->cleanupRolledBackUpload($path));
        }
        $this->enqueue('public', $path);
        if (DB::transactionLevel() === 0) {
            $id = DB::table('product_image_cleanup_tasks')->where('disk', 'public')->where('path', $path)->value('id');
            $this->cleanup((int) $id);
        }
    }

    public function validateData(array $data, ?Product $product = null, ?ProductImage $image = null): array
    {
        $upload = $data['upload'] ?? null;
        if (is_array($upload)) {
            $upload = reset($upload) ?: null;
        }
        $data['upload'] = $upload;
        Validator::make($data, ['upload' => [$image ? 'nullable' : 'required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'], 'product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('product_id', $product?->id)], 'alt_text' => ['nullable', 'string', 'max:255'], 'sort_order' => ['sometimes', 'integer', 'min:0', 'max:4294967295'], 'is_primary' => ['sometimes', 'boolean']])->validate();

        return $data;
    }

    public function delete(User $actor, Product $product, ProductImage $image): bool
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.delete');

        return DB::transaction(function () use ($product, $image): bool {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $image = $product->images()->whereKey($image->id)->lockForUpdate()->firstOrFail();

            return $this->removeRecord($image);
        });
    }

    public function deleteShared(User $actor, Product $product, ProductImage $image): bool
    {
        app(ProductsAccess::class)->authorize($actor, 'products.view');
        app(ProductsAccess::class)->authorize($actor, 'products.images.delete');

        return DB::transaction(function () use ($product, $image): bool {
            ModuleRegistryLock::acquire();
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $image = $product->images()->whereKey($image->id)->lockForUpdate()->firstOrFail();
            $assignments = $product->images()->where('disk', $image->disk)->where('path', $image->path)->lockForUpdate()->get();
            foreach ($assignments as $assignment) {
                $this->removeRecord($assignment);
            }

            return $assignments->isNotEmpty();
        });
    }

    /** Internal removal used by authorized catalog/variant deletion transactions. */
    public function removeRecord(ProductImage $image): bool
    {
        $deleted = (bool) $image->delete();
        if ($deleted) {
            app(ReadModelCache::class)->invalidateAfterCommit('catalog', $image->getConnection());
        }

        return $deleted;
    }

    public function enqueue(string $disk, string $path, ?\DateTimeInterface $readyAt = null): void
    {
        $readyAt ??= now()->addHours(self::CLEANUP_DELAY_HOURS);
        DB::table('product_image_cleanup_tasks')->insertOrIgnore(['disk' => $disk, 'path' => $path, 'ready_at' => $readyAt, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_image_cleanup_tasks')->where('disk', $disk)->where('path', $path)->update(['ready_at' => $readyAt]);
    }

    public function cleanup(int $id): bool
    {
        try {
            $pending = DB::table('product_image_cleanup_tasks')->where('id', $id)->first(['disk', 'path']);
            if ($pending === null) {
                return true;
            }

            return Cache::lock('product-image-derivative:'.hash('sha256', $pending->disk.'|'.$pending->path), 180)->block(5, fn (): bool => DB::transaction(function () use ($id): bool {
                ModuleRegistryLock::acquire();
                DB::table('modules')->where('code', 'backup_restore')->lockForUpdate()->first();
                $task = DB::table('product_image_cleanup_tasks')->where('id', $id)->lockForUpdate()->first();
                if ($task === null) {
                    return true;
                }
                if ($task->ready_at !== null && $task->ready_at > now()->toDateTimeString()) {
                    return true;
                }
                if (ProductImage::where('disk', $task->disk)->where('path', $task->path)->exists()) {
                    DB::table('product_image_cleanup_tasks')->where('id', $id)->delete();

                    return true;
                }
                if ($task->disk === 'public' && Brand::where('icon', $task->path)->when(Schema::hasColumn('brands', 'logo'), fn ($query) => $query->orWhere('logo', $task->path))->exists()) {
                    DB::table('product_image_cleanup_tasks')->where('id', $id)->delete();

                    return true;
                }
                if ($task->disk !== 'public' || (! str_starts_with($task->path, 'products/') && ! str_starts_with($task->path, 'brands/icons/')) || str_contains($task->path, '..') || str_contains($task->path, '\\')) {
                    throw new \RuntimeException('Legacy or unsafe path requires manual review.');
                }
                if ($this->protectedByBackup($task->path)) {
                    return true;
                }
                $disk = Storage::disk($task->disk);
                if ($disk->exists($task->path) && ! $disk->delete($task->path)) {
                    throw new \RuntimeException('Storage deletion failed.');
                }
                app(ProductImageDerivatives::class)->deleteDerivatives($task->disk, $task->path);
                DB::table('product_image_cleanup_tasks')->where('id', $id)->delete();

                return true;
            }));
        } catch (Throwable $exception) {
            DB::table('product_image_cleanup_tasks')->where('id', $id)->increment('attempts', 1, ['updated_at' => now()]);
            Log::warning('Product image cleanup pending; review capture state and retained backup media metadata.', [
                'task_id' => $id, 'exception' => $exception::class,
                'reason' => match ($exception->getMessage()) {
                    'Media cleanup requires resolved backup captures.' => 'active_capture',
                    'Retained backup media references require manual verification.' => 'retained_backup_media_unindexed',
                    default => 'cleanup_failed',
                },
            ]);

            return false;
        }
    }

    /** Existing coordinator locking serializes deletion with capture admission, including an absent lease row. */
    private function protectedByBackup(string $path): bool
    {
        if (! Schema::hasTable('backup_runs')) {
            return false;
        }
        $protected = false;
        foreach (DB::table('backup_runs')->where('status', '<>', 'deleted')->lockForUpdate()->get(['status', 'destination_snapshot']) as $run) {
            $snapshot = json_decode($run->destination_snapshot ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            if (in_array($run->status, ['queued', 'capturing', 'encrypting', 'uploading', 'verifying'], true)
                || ($snapshot['cleanup_required'] ?? false)) {
                throw new \RuntimeException('Media cleanup requires resolved backup captures.');
            }
            if ($run->status === 'failed') {
                continue;
            }
            if (! in_array($run->status, ['available', 'deleting', 'deletion_failed'], true)
                || ($snapshot['media_reference_version'] ?? null) !== 1 || ! is_array($snapshot['media_references'] ?? null)
                || ! array_is_list($snapshot['media_references'])
                || count(array_filter($snapshot['media_references'], static fn (mixed $reference): bool => is_string($reference) && str_starts_with($reference, 'files/public/'))) !== count($snapshot['media_references'])) {
                throw new \RuntimeException('Retained backup media references require manual verification.');
            }
            $protected = $protected || in_array(mb_strtolower('files/public/'.$path, 'UTF-8'), array_map(
                static fn (string $reference): string => mb_strtolower($reference, 'UTF-8'), $snapshot['media_references']), true);
        }

        return $protected;
    }
}
