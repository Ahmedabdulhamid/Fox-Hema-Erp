<?php

namespace App\Modules\Products\Jobs;

use App\Modules\Products\Services\ProductImageDerivatives;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class GenerateProductImageDerivatives implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    public int $backoff = 30;

    public function __construct(public string $disk, public string $path)
    {
        $this->onConnection('products_database')->onQueue('products');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping(hash('sha256', $this->disk.'|'.$this->path)))
            ->releaseAfter(10)->expireAfter(180)];
    }

    public function handle(ProductImageDerivatives $derivatives): void
    {
        $derivatives->generate($this->disk, $this->path);
    }
}
