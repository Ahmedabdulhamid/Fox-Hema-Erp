<?php

namespace App\Modules\MasterData\Jobs;

use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Services\MasterDataManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunMasterDataExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 840;

    public function __construct(public int $operationId)
    {
        $this->onConnection('master_data_exports_database');
        $this->onQueue(match (MasterDataOperation::findOrFail($operationId)->resource) {
            'brands' => 'brand-exports',
            'categories' => 'category-exports',
            'sizes' => 'size-exports',
            'colors' => 'color-exports',
            'suppliers' => 'supplier-exports',
            'taxes' => 'tax-exports',
            'discounts' => 'discount-exports',
        });
    }

    public function backoff(): array
    {
        return config('master-data.backoff');
    }

    public function handle(MasterDataManager $manager): void
    {
        $manager->runExport($this->operationId);
    }

    public function failed(?Throwable $exception): void
    {
        app(MasterDataManager::class)->markQueueFailure($this->operationId);
    }
}
