<?php

namespace App\Modules\MasterData\Jobs;

use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Services\MasterDataManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunMasterDataImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 840;

    public function __construct(public int $operationId)
    {
        $this->onConnection('master_data_imports_database');
        $this->onQueue(match (MasterDataOperation::findOrFail($operationId)->resource) {
            'brands' => 'brands',
            'categories' => 'categories',
            'sizes' => 'sizes',
            'colors' => 'colors',
            'suppliers' => 'suppliers',
            'taxes' => 'taxes',
            'discounts' => 'discounts',
        });
    }

    public function backoff(): array
    {
        return config('master-data.backoff');
    }

    public function handle(MasterDataManager $manager): void
    {
        $manager->runImport($this->operationId);
    }

    public function failed(?Throwable $exception): void
    {
        app(MasterDataManager::class)->markQueueFailure($this->operationId);
    }
}
