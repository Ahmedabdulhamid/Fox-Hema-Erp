<?php

namespace App\Modules\Products\Console\Commands;

use App\Modules\Products\Services\ProductImageDerivatives;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BackfillProductImageDerivatives extends Command
{
    protected $signature = 'products:optimize-images {--dry-run : Report referenced source images without writing derivatives} {--chunk=100 : Number of distinct source paths per chunk}';

    protected $description = 'Generate versioned WebP derivatives for referenced product images';

    public function handle(ProductImageDerivatives $derivatives): int
    {
        $chunkSize = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($chunkSize === false) {
            $this->error('Chunk must be between 1 and 1000.');

            return self::FAILURE;
        }

        $counts = ['processed' => 0, 'skipped' => 0, 'missing' => 0, 'failed' => 0];
        $originalBytes = 0;
        $optimizedBytes = 0;
        $query = DB::table('product_images')->where('disk', 'public')->select(['disk', 'path'])->distinct()->orderBy('path');
        $total = DB::query()->fromSub(clone $query, 'product_image_sources')->count();
        $this->info(($this->option('dry-run') ? 'Dry run: ' : '').$total.' distinct referenced product images.');

        $query->chunk((int) $chunkSize, function ($images) use ($derivatives, &$counts, &$originalBytes, &$optimizedBytes): void {
            foreach ($images as $image) {
                if ($this->option('dry-run')) {
                    $storage = Storage::disk($image->disk);
                    if (! $storage->exists($image->path)) {
                        $counts['missing']++;

                        continue;
                    }
                    $counts['skipped']++;
                    $originalBytes += (int) ($storage->size($image->path) ?: 0);
                    foreach (ProductImageDerivatives::SIZES as $size) {
                        $available = $derivatives->availablePath($image->disk, $image->path, $size);
                        if ($available !== null) {
                            $optimizedBytes += (int) ($storage->size($available) ?: 0);
                        }
                    }

                    continue;
                }
                try {
                    $result = $derivatives->generate($image->disk, $image->path);
                    $status = in_array($result['status'], ['processed', 'skipped', 'missing'], true) ? $result['status'] : 'skipped';
                    $counts[$status]++;
                    $originalBytes += $result['original_bytes'];
                    $optimizedBytes += $result['optimized_bytes'];
                } catch (Throwable $exception) {
                    $counts['failed']++;
                    $this->warn($image->path.': '.$exception->getMessage());
                }
            }
        });

        $reduction = $originalBytes > 0 ? (1 - ($optimizedBytes / $originalBytes)) * 100 : 0;
        $this->table(['Processed', 'Skipped', 'Missing', 'Failed', 'Original bytes', 'Optimized bytes', 'Reduction'], [[
            $counts['processed'], $counts['skipped'], $counts['missing'], $counts['failed'], $originalBytes, $optimizedBytes, number_format($reduction, 2).'%',
        ]]);

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
