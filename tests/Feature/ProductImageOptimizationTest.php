<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Products\Services\ProductImageDerivatives;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class ProductImageOptimizationTest extends TestCase
{
    use UsesIsolatedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config()->set('cache.default', 'array');
        config()->set('read_cache.enabled', false);
    }

    public function test_it_generates_bounded_webp_derivatives_for_supported_sources(): void
    {
        foreach (['jpeg', 'png', 'webp'] as $format) {
            $product = Product::factory()->create();
            $extension = $format === 'jpeg' ? 'jpg' : $format;
            $path = 'products/'.$product->id.'/'.Str::uuid().'.'.$extension;
            Storage::disk('public')->put($path, $this->imageBytes($format, 1200, 800));
            ProductImage::factory()->create(['product_id' => $product->id, 'path' => $path]);

            $result = app(ProductImageDerivatives::class)->generate('public', $path);

            $this->assertSame('processed', $result['status']);
            $this->assertGreaterThan(0, $result['original_bytes']);
            foreach ([128, 480] as $size) {
                $derivative = app(ProductImageDerivatives::class)->optimizedPath($path, $size);
                Storage::disk('public')->assertExists($derivative);
                $metadata = getimagesize(Storage::disk('public')->path($derivative));
                $this->assertSame('image/webp', $metadata['mime']);
                $this->assertSame($size, max($metadata[0], $metadata[1]));
            }
        }
    }

    public function test_large_orientation_six_jpeg_is_resized_before_rotation(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('The EXIF extension is required for orientation coverage.');
        }
        $product = Product::factory()->create();
        $path = 'products/'.$product->id.'/'.Str::uuid().'.jpg';
        $jpeg = $this->withExifOrientation($this->imageBytes('jpeg', 5712, 4284), 6);
        Storage::disk('public')->put($path, $jpeg);
        ProductImage::factory()->create(['product_id' => $product->id, 'path' => $path]);

        $result = app(ProductImageDerivatives::class)->generate('public', $path);

        $this->assertSame('processed', $result['status']);
        foreach ([128 => [96, 128], 480 => [360, 480]] as $size => [$width, $height]) {
            $derivative = app(ProductImageDerivatives::class)->optimizedPath($path, $size);
            $metadata = getimagesize(Storage::disk('public')->path($derivative));
            $this->assertSame([$width, $height], [$metadata[0], $metadata[1]]);
        }
    }

    public function test_shared_assignments_generate_one_derivative_set_and_cleanup_after_last_reference(): void
    {
        $product = Product::factory()->create();
        $path = 'products/'.$product->id.'/'.Str::uuid().'.jpg';
        Storage::disk('public')->put($path, $this->imageBytes('jpeg', 900, 600));
        $first = ProductImage::factory()->create(['product_id' => $product->id, 'path' => $path]);
        $second = ProductImage::factory()->create(['product_id' => $product->id, 'path' => $path]);
        $derivatives = app(ProductImageDerivatives::class);

        $this->assertSame('processed', $derivatives->generate('public', $path)['status']);
        $this->assertSame('skipped', $derivatives->generate('public', $path)['status']);
        $first->delete();
        Storage::disk('public')->assertExists($derivatives->optimizedPath($path, 480));

        $second->delete();
        Storage::disk('public')->assertMissing([
            $path,
            $derivatives->optimizedPath($path, 128),
            $derivatives->optimizedPath($path, 480),
        ]);
    }

    public function test_commercial_media_uses_derivative_and_falls_back_to_original(): void
    {
        $product = Product::factory()->create();
        $path = 'products/'.$product->id.'/'.Str::uuid().'.jpg';
        Storage::disk('public')->put($path, $this->imageBytes('jpeg', 700, 500));
        ProductImage::factory()->create(['product_id' => $product->id, 'path' => $path, 'is_primary' => true]);
        $media = app(CommercialMedia::class);

        $this->assertSame($path, $media->productImagePath($path, 480));
        app(ProductImageDerivatives::class)->generate('public', $path);

        $this->assertSame(app(ProductImageDerivatives::class)->optimizedPath($path, 480), (new CommercialMedia)->productImagePath($path, 480));
    }

    public function test_missing_and_corrupt_sources_are_safe(): void
    {
        $product = Product::factory()->create();
        $missing = 'products/'.$product->id.'/'.Str::uuid().'.jpg';
        ProductImage::factory()->create(['product_id' => $product->id, 'path' => $missing]);

        $this->assertSame('missing', app(ProductImageDerivatives::class)->generate('public', $missing)['status']);

        $corrupt = 'products/'.$product->id.'/'.Str::uuid().'.jpg';
        Storage::disk('public')->put($corrupt, 'not-an-image');
        ProductImage::factory()->create(['product_id' => $product->id, 'path' => $corrupt]);
        $this->expectExceptionMessage('corrupted or unsupported');
        app(ProductImageDerivatives::class)->generate('public', $corrupt);
    }

    private function imageBytes(string $format, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 220, 30, 90);
        imagefill($image, 0, 0, $background);
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 92),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 92),
        };
        $bytes = ob_get_clean();
        imagedestroy($image);

        return is_string($bytes) ? $bytes : '';
    }

    private function withExifOrientation(string $jpeg, int $orientation): string
    {
        $exif = hex2bin('FFE1002245786966000049492A000800000001001201030001000000'
            .str_pad(dechex($orientation), 2, '0', STR_PAD_LEFT).'00000000000000');

        return substr($jpeg, 0, 2).$exif.substr($jpeg, 2);
    }
}
