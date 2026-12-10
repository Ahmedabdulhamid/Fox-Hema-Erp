<?php

namespace App\Modules\Products\Services;

use App\Filament\ReadModelCache;
use App\Modules\Products\Models\ProductImage;
use App\Support\SharedPrivateStorage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ProductImageDerivatives
{
    public const PROCESSING_VERSION = 'v1';

    /** @var list<int> */
    public const SIZES = [128, 480];

    private const MAX_PROCESSING_BYTES = 268435456;

    private const MEMORY_RESERVE_BYTES = 67108864;

    /** @return array{status: string, original_bytes: int, optimized_bytes: int, generated: int} */
    public function generate(string $disk, string $path): array
    {
        $this->assertSourcePath($disk, $path);

        return Cache::lock($this->lockKey($disk, $path), 180)->block(5, function () use ($disk, $path): array {
            if (! $this->isReferenced($disk, $path)) {
                return ['status' => 'unreferenced', 'original_bytes' => 0, 'optimized_bytes' => 0, 'generated' => 0];
            }

            $storage = Storage::disk($disk);
            if (! $storage->exists($path)) {
                return ['status' => 'missing', 'original_bytes' => 0, 'optimized_bytes' => 0, 'generated' => 0];
            }

            $validDerivatives = array_filter(self::SIZES, fn (int $size): bool => $this->validDerivative($storage, $path, $size));
            if (count($validDerivatives) === count(self::SIZES)) {
                return [
                    'status' => 'skipped',
                    'original_bytes' => (int) ($storage->size($path) ?: 0),
                    'optimized_bytes' => array_sum(array_map(
                        fn (int $size): int => (int) ($storage->size($this->optimizedPath($path, $size)) ?: 0),
                        self::SIZES,
                    )),
                    'generated' => 0,
                ];
            }

            $sourcePath = $storage->path($path);
            $metadata = @getimagesize($sourcePath);
            if ($metadata === false || ! in_array($metadata['mime'] ?? null, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new RuntimeException('The product image is corrupted or unsupported.');
            }

            $width = (int) $metadata[0];
            $height = (int) $metadata[1];
            if ($width < 1 || $height < 1 || $width > 65535 || $height > 65535) {
                throw new RuntimeException('The product image dimensions are invalid.');
            }
            $orientation = $this->orientation($sourcePath, (string) $metadata['mime']);
            if ($this->estimatedPeakBytes($width, $height, (int) ($storage->size($path) ?: 0), $orientation) > $this->processingBudget()) {
                throw new RuntimeException('The product image exceeds the safe decoding memory limit.');
            }

            $source = @imagecreatefromstring($storage->get($path));
            if (! $source instanceof \GdImage) {
                throw new RuntimeException('The product image could not be decoded.');
            }

            try {
                $generated = 0;
                foreach (self::SIZES as $size) {
                    if (in_array($size, $validDerivatives, true)) {
                        continue;
                    }
                    $this->writeDerivative($storage, $path, $source, $size, $orientation);
                    $generated++;
                }
            } finally {
                imagedestroy($source);
            }

            if (! $this->isReferenced($disk, $path)) {
                $this->deleteDerivatives($disk, $path);

                return ['status' => 'unreferenced', 'original_bytes' => 0, 'optimized_bytes' => 0, 'generated' => 0];
            }

            $optimizedBytes = array_sum(array_map(
                fn (int $size): int => (int) ($storage->size($this->optimizedPath($path, $size)) ?: 0),
                self::SIZES,
            ));
            if ($generated > 0) {
                app(ReadModelCache::class)->invalidate('catalog');
            }

            return [
                'status' => $generated > 0 ? 'processed' : 'skipped',
                'original_bytes' => (int) ($storage->size($path) ?: 0),
                'optimized_bytes' => $optimizedBytes,
                'generated' => $generated,
            ];
        });
    }

    public function optimizedPath(string $path, int $size): string
    {
        if (! in_array($size, self::SIZES, true)) {
            throw new RuntimeException('Unsupported product image derivative size.');
        }

        $directory = dirname($path);
        $filename = pathinfo($path, PATHINFO_FILENAME);

        return $directory.'/optimized/'.self::PROCESSING_VERSION.'/'.$filename.'-'.$size.'.webp';
    }

    public function availablePath(string $disk, string $path, int $size): ?string
    {
        $storage = Storage::disk($disk);

        return $this->validDerivative($storage, $path, $size) ? $this->optimizedPath($path, $size) : null;
    }

    public function deleteDerivatives(string $disk, string $path): void
    {
        if ($disk !== 'public' || ! $this->isProductSourcePath($path)) {
            return;
        }

        Storage::disk($disk)->delete(array_map(fn (int $size): string => $this->optimizedPath($path, $size), self::SIZES));
    }

    private function writeDerivative(FilesystemAdapter $storage, string $path, \GdImage $source, int $size, int $orientation): void
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, $size / max($sourceWidth, $sourceHeight));
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        imagefilledrectangle($target, 0, 0, $width, $height, $transparent);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
        $target = $this->orient($target, $orientation);
        $width = imagesx($target);
        $height = imagesy($target);

        $absoluteTarget = $storage->path($this->optimizedPath($path, $size));
        app(SharedPrivateStorage::class)->directory($storage->path(''), dirname($this->optimizedPath($path, $size)), 'create');
        $temporary = $absoluteTarget.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (! imagewebp($target, $temporary, 82)) {
                throw new RuntimeException('The product image derivative could not be encoded.');
            }
            $this->verifyGeneratedWebp($temporary, $width, $height);
            $this->makePubliclyReadable($temporary);
            if (! $this->isReferenced('public', $path)) {
                throw new RuntimeException('The product image is no longer referenced.');
            }
            if (is_file($absoluteTarget) && ! @unlink($absoluteTarget)) {
                throw new RuntimeException('The invalid product image derivative could not be replaced.');
            }
            if (! @rename($temporary, $absoluteTarget)) {
                throw new RuntimeException('The product image derivative could not be published atomically.');
            }
            app(SharedPrivateStorage::class)->assertReadableFile($absoluteTarget);
        } finally {
            imagedestroy($target);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function orientation(string $sourcePath, string $mime): int
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return 1;
        }

        return (int) (@exif_read_data($sourcePath, 'IFD0', true)['IFD0']['Orientation'] ?? 1);
    }

    private function orient(\GdImage $source, int $orientation): \GdImage
    {
        $oriented = match ($orientation) {
            2 => imageflip($source, IMG_FLIP_HORIZONTAL) ? $source : $source,
            3 => imagerotate($source, 180, 0),
            4 => imageflip($source, IMG_FLIP_VERTICAL) ? $source : $source,
            5 => $this->flipRotated($source, 270),
            6 => imagerotate($source, 270, 0),
            7 => $this->flipRotated($source, 90),
            8 => imagerotate($source, 90, 0),
            default => $source,
        };
        if ($oriented instanceof \GdImage && $oriented !== $source) {
            imagedestroy($source);

            return $oriented;
        }

        return $source;
    }

    private function estimatedPeakBytes(int $width, int $height, int $sourceBytes, int $orientation): int
    {
        $decodedBytes = $width * $height * 4;
        $largestTargetBytes = 480 * 480 * 4;
        $smallRotationBytes = in_array($orientation, [3, 5, 6, 7, 8], true) ? $largestTargetBytes : 0;

        return (int) ceil(
            $decodedBytes * 1.35
            + $sourceBytes * 2
            + $largestTargetBytes * 3
            + $smallRotationBytes
            + 8388608,
        );
    }

    private function processingBudget(): int
    {
        $limit = ini_get('memory_limit');
        if (! is_string($limit) || $limit === '' || $limit === '-1') {
            return self::MAX_PROCESSING_BYTES;
        }
        $unit = strtolower(substr($limit, -1));
        $value = (int) $limit;
        $bytes = match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };

        return max(0, min(self::MAX_PROCESSING_BYTES, $bytes - memory_get_usage(true) - self::MEMORY_RESERVE_BYTES));
    }

    private function verifyGeneratedWebp(string $path, int $expectedWidth, int $expectedHeight): void
    {
        clearstatcache(true, $path);
        $metadata = @getimagesize($path);
        $decoded = @imagecreatefromwebp($path);
        try {
            if (! is_file($path) || filesize($path) === 0 || $metadata === false
                || ($metadata['mime'] ?? null) !== 'image/webp'
                || (int) $metadata[0] !== $expectedWidth || (int) $metadata[1] !== $expectedHeight
                || ! $decoded instanceof \GdImage) {
                throw new RuntimeException('The generated product image derivative failed verification.');
            }
        } finally {
            if ($decoded instanceof \GdImage) {
                imagedestroy($decoded);
            }
        }
    }

    private function makePubliclyReadable(string $path): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        if (! chmod($path, 0644)) {
            throw new RuntimeException('The product image derivative permissions could not be updated.');
        }
        clearstatcache(true, $path);
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0777) !== 0644 || ! is_readable($path)) {
            throw new RuntimeException('The product image derivative is not publicly readable.');
        }
    }

    private function flipRotated(\GdImage $source, int $angle): \GdImage
    {
        $rotated = imagerotate($source, $angle, 0);
        if ($rotated instanceof \GdImage) {
            imageflip($rotated, IMG_FLIP_HORIZONTAL);

            return $rotated;
        }

        return $source;
    }

    private function validDerivative(FilesystemAdapter $storage, string $path, int $size): bool
    {
        $derivative = $this->optimizedPath($path, $size);
        if (! $storage->exists($derivative)) {
            return false;
        }
        $metadata = @getimagesize($storage->path($derivative));

        return $metadata !== false && ($metadata['mime'] ?? null) === 'image/webp'
            && max((int) $metadata[0], (int) $metadata[1]) <= $size;
    }

    private function isReferenced(string $disk, string $path): bool
    {
        return ProductImage::query()->where('disk', $disk)->where('path', $path)->exists();
    }

    private function assertSourcePath(string $disk, string $path): void
    {
        if ($disk !== 'public' || ! $this->isProductSourcePath($path)) {
            throw new RuntimeException('Unsafe product image source path.');
        }
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagecreatefromwebp') || ! function_exists('imagewebp')) {
            throw new RuntimeException('GD with WebP support is required.');
        }
    }

    private function isProductSourcePath(string $path): bool
    {
        return preg_match('~\Aproducts/[1-9][0-9]*/[a-f0-9-]{36}\.(?:jpg|png|webp)\z~D', $path) === 1;
    }

    private function lockKey(string $disk, string $path): string
    {
        return 'product-image-derivative:'.hash('sha256', $disk.'|'.$path);
    }
}
