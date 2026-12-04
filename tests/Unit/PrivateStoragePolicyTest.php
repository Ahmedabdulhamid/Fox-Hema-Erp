<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Services\BackupLease;
use App\Modules\BackupRestore\Services\BackupLeaseManager;
use App\Modules\BackupRestore\Services\BackupWorkspace;
use App\Modules\BackupRestore\Services\CaptureProtection;
use App\Modules\BackupRestore\Services\FileSnapshot;
use App\Modules\BackupRestore\Services\PrivateStoragePolicy;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrivateStoragePolicyTest extends TestCase
{
    #[DataProvider('classifiedFiles')]
    public function test_reviewed_private_files_have_an_explicit_classification(string $path, string $classification): void
    {
        $this->assertSame($classification, app(PrivateStoragePolicy::class)->classifyFile($path));
    }

    /** @return iterable<string, array{string, string}> */
    public static function classifiedFiles(): iterable
    {
        $uuid = '123e4567-e89b-42d3-a456-426614174000';
        $asset = '223e4567-e89b-42d3-a456-426614174000';

        yield 'master import' => ['master-data/imports/'.$uuid.'.xlsx', 'include'];
        yield 'master export' => ['master-data/exports/'.$uuid.'.xlsx', 'include'];
        yield 'master error report' => ['master-data/reports/'.$uuid.'-errors.xlsx', 'include'];
        yield 'product source' => ['product-imports/'.$uuid.'/source.xlsx', 'include'];
        yield 'product asset' => ['product-imports/'.$uuid.'/'.$asset.'.asset', 'include'];
        yield 'product allocation' => ['product-imports/'.$uuid.'/'.$asset.'.allocation', 'include'];
        yield 'product intent' => ['product-imports/'.$uuid.'/'.$asset.'.intent', 'include'];
        yield 'product staged workbook' => ['product-imports/'.$uuid.'/'.$asset.'.xlsx', 'include'];
        yield 'product export' => ['product-exports/'.$uuid.'.zip', 'include'];
        yield 'purchase import' => ['purchase-order-excel/imports/'.$uuid.'.xlsx', 'include'];
        yield 'purchase export' => ['purchase-order-excel/exports/'.$uuid.'.xlsx', 'include'];
        yield 'product export authorization sidecar' => ['product-exports/'.$uuid.'.zip.ids', 'include'];
        yield 'unknown private file' => ['documents/'.$uuid.'.pdf', 'unknown'];
        yield 'lookalike suffix' => ['product-exports/'.$uuid.'.zip.php', 'unknown'];
        yield 'invalid UUID' => ['master-data/imports/not-a-uuid.xlsx', 'unknown'];
    }

    #[DataProvider('excludedDirectories')]
    public function test_only_reviewed_generated_directories_are_excluded(string $path): void
    {
        $this->assertTrue(app(PrivateStoragePolicy::class)->excludesDirectory($path));
    }

    public function test_private_directory_rules_do_not_exclude_matching_public_files(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'private-storage-policy-'.bin2hex(random_bytes(8));
        $publicRoot = $root.DIRECTORY_SEPARATOR.'public';
        $privateRoot = $root.DIRECTORY_SEPARATOR.'private';
        $workspaceRoot = $root.DIRECTORY_SEPARATOR.'workspaces';
        mkdir($publicRoot, 0700, true);
        mkdir($privateRoot, 0700, true);

        $uuid = '123e4567-e89b-42d3-a456-426614174000';
        $parserRelative = 'product-imports/'.$uuid.'/parser';
        $publicParser = $publicRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $parserRelative);
        $privateParser = $privateRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $parserRelative);
        mkdir($publicParser, 0700, true);
        mkdir($privateParser, 0700, true);
        file_put_contents($publicParser.DIRECTORY_SEPARATOR.'required-public-file.txt', 'public');
        file_put_contents($privateParser.DIRECTORY_SEPARATOR.'parser-cache.xml', 'cache');

        $publicTemporary = $publicRoot.DIRECTORY_SEPARATOR.'tmp';
        mkdir($publicTemporary, 0700);
        file_put_contents($publicTemporary.DIRECTORY_SEPARATOR.'existing-public-exclusion.txt', 'temporary');

        $export = $privateRoot.DIRECTORY_SEPARATOR.'product-exports'.DIRECTORY_SEPARATOR.$uuid.'.zip';
        mkdir(dirname($export), 0700, true);
        file_put_contents($export, 'archive');
        file_put_contents($export.'.ids', "1\n");

        $lease = new BackupLease((string) Str::uuid(), str_repeat('a', 64), 1);
        $workspace = null;
        try {
            config([
                'filesystems.disks.public.root' => $publicRoot,
                'filesystems.disks.local.root' => $privateRoot,
                'backup-restore.workspace_root' => $workspaceRoot,
            ]);
            $captureProtection = \Mockery::mock(CaptureProtection::class);
            $captureProtection->shouldReceive('assertHeld')->with($lease)->zeroOrMoreTimes();
            app()->instance(CaptureProtection::class, $captureProtection);
            $leaseManager = \Mockery::mock(BackupLeaseManager::class);
            $leaseManager->shouldReceive('heartbeat')->with($lease)->zeroOrMoreTimes();
            app()->instance(BackupLeaseManager::class, $leaseManager);

            $workspace = BackupWorkspace::forLease($lease);
            $files = app(FileSnapshot::class)->capture($workspace, $lease, []);
            $paths = array_column($files, 'path');

            $this->assertContains('files/public/'.$parserRelative.'/required-public-file.txt', $paths);
            $this->assertNotContains('files/public/tmp/existing-public-exclusion.txt', $paths);
            $this->assertNotContains('files/private/'.$parserRelative.'/parser-cache.xml', $paths);
            $this->assertContains('files/private/product-exports/'.$uuid.'.zip', $paths);
            $this->assertContains('files/private/product-exports/'.$uuid.'.zip.ids', $paths);
        } finally {
            try {
                $workspace?->cleanup();
            } finally {
                File::deleteDirectory($root);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function excludedDirectories(): iterable
    {
        $uuid = '123e4567-e89b-42d3-a456-426614174000';

        yield 'master templates' => ['master-data/templates'];
        yield 'product parser cache' => ['product-imports/'.$uuid.'/parser'];
        yield 'purchase templates' => ['purchase-order-excel/templates'];
        yield 'existing Livewire temporary directory' => ['livewire-tmp'];
        yield 'existing PDF cache directory' => ['mpdf'];
    }
}
