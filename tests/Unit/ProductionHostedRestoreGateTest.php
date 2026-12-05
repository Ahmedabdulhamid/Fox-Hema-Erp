<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\BackupWorkspace;
use App\Modules\BackupRestore\Services\IsolatedRestoreCoordinator;
use App\Modules\BackupRestore\Services\RecoveryArtifact;
use App\Modules\BackupRestore\Services\RecoveryDatabase;
use App\Modules\BackupRestore\Services\RecoveryEngine;
use App\Modules\BackupRestore\Services\RecoveryWorkspace;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class ProductionHostedRestoreGateTest extends TestCase
{
    public function test_restore_center_request_eligibility_does_not_probe_worker_owned_resources(): void
    {
        $settings = ['host' => '127.0.0.1', 'port' => 33317, 'username' => 'fh_recovery_admin', 'password' => 'recovery-only-password'];
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fh-recovery-gate-'.bin2hex(random_bytes(8));
        config(['backup-restore.restore.enabled' => true, 'backup-restore.restore.production_hosted_approved' => false,
            'backup-restore.restore.database' => $settings, 'backup-restore.restore.client_binary' => base_path('artisan'),
            'backup-restore.restore.root' => $root]);
        $this->app->detectEnvironment(static fn (): string => 'production');
        Schema::shouldReceive('hasColumns')->with('backup_restore_runs', ['request_key', 'artifact_identity', 'owner_token', 'attempts', 'heartbeat_at'])->andReturn(true);
        $database = Mockery::mock(RecoveryDatabase::class);
        $database->shouldNotReceive('assertProductionHostedIsolation');
        app()->instance(RecoveryDatabase::class, $database);
        $this->assertFalse(app(IsolatedRestoreCoordinator::class)->requestAvailable());

        config(['backup-restore.restore.production_hosted_approved' => true]);
        config(['backup-restore.restore.root' => public_path()]);
        $this->assertTrue(app(IsolatedRestoreCoordinator::class)->requestAvailable());
        $this->assertFalse(app(IsolatedRestoreCoordinator::class)->workerReady());
        $this->assertContains('private_storage_unavailable', app(IsolatedRestoreCoordinator::class)->workerBlockers());

        config(['backup-restore.restore.root' => $root]);
        $database = Mockery::mock(RecoveryDatabase::class);
        $database->shouldReceive('assertProductionHostedIsolation')->once()->with($settings);
        app()->instance(RecoveryDatabase::class, $database);
        $this->assertTrue(app(IsolatedRestoreCoordinator::class)->workerReady());
    }

    public function test_restore_requests_reject_synchronous_production_queue_connections(): void
    {
        config(['backup-restore.restore.enabled' => true, 'backup-restore.restore.production_hosted_approved' => true,
            'backup-restore.restore.database' => ['host' => '127.0.0.1', 'port' => 33317, 'username' => 'recovery', 'password' => 'recovery-only-password'],
            'backup-restore.restore.client_binary' => base_path('artisan'), 'backup-restore.queue_connection' => 'sync']);
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->assertFalse(app(IsolatedRestoreCoordinator::class)->requestAvailable());
        $this->assertContains('queue_unavailable', app(IsolatedRestoreCoordinator::class)->requestBlockers());
    }

    public function test_production_restore_engine_requires_explicit_restore_center_approval(): void
    {
        config(['backup-restore.restore.enabled' => true, 'backup-restore.restore.production_hosted_approved' => true]);
        $artifact = $this->artifact();
        $workspace = new RecoveryWorkspace(new BackupWorkspace('not-created'), str_repeat('d', 32), str_repeat('e', 64));
        $this->app->detectEnvironment(static fn (): string => 'production');

        try {
            app(RecoveryEngine::class)->restore($artifact, $workspace, 'fh_recovery_'.str_repeat('d', 32), str_repeat('e', 64),
                ['host' => '127.0.0.1', 'port' => 33317, 'username' => 'recovery', 'password' => 'recovery-only-password'],
                static fn () => null, static fn () => null);
            $this->fail('Direct engine calls must not inherit Restore Center approval.');
        } catch (BackupFailure $failure) {
            $this->assertSame('restore_disabled', $failure->getMessage());
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }

    public function test_testing_engine_path_does_not_require_production_approval(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fh-recovery-offline-'.bin2hex(random_bytes(8));
        $operation = bin2hex(random_bytes(16));
        $owner = bin2hex(random_bytes(32));
        config(['backup-restore.restore.enabled' => true, 'backup-restore.restore.production_hosted_approved' => false,
            'backup-restore.restore.root' => $root]);
        $workspace = RecoveryWorkspace::create($operation, $owner);
        $database = Mockery::mock(RecoveryDatabase::class);
        $database->shouldReceive('assertTarget')->once()->with('fh_recovery_'.$operation, $workspace);
        $database->shouldNotReceive('assertProductionHostedIsolation');
        app()->instance(RecoveryDatabase::class, $database);

        try {
            app(RecoveryEngine::class)->restore($this->artifact(), $workspace, 'fh_recovery_'.$operation, $owner,
                ['host' => '127.0.0.1', 'port' => 33317, 'username' => 'recovery', 'password' => 'recovery-only-password'],
                static function (string $path, \Closure $tick): void {
                    throw new BackupFailure('restore_interrupted');
                }, static fn () => null);
            $this->fail('The local standalone recovery path should proceed without production approval.');
        } catch (BackupFailure $failure) {
            $this->assertSame('restore_interrupted', $failure->getMessage());
        } finally {
            $workspace->cleanup();
            $lock = $root.DIRECTORY_SEPARATOR.'recovery.lock';
            if (is_file($lock)) {
                unlink($lock);
            }
            if (is_dir($root)) {
                rmdir($root);
            }
        }
    }

    private function artifact(): RecoveryArtifact
    {
        return new RecoveryArtifact([
            'run_uuid' => '11111111-1111-4111-8111-111111111111',
            'attempt_uuid' => '22222222-2222-4222-8222-222222222222',
            'fence' => 1,
            'key_id' => 'v1',
            'release_id' => 'test-release',
            'source_database' => 'fox_hema_pos',
            'ciphertext_checksum' => str_repeat('a', 64),
            'manifest_checksum' => str_repeat('b', 64),
            'schema_checksum' => str_repeat('c', 64),
            'size_bytes' => 1,
            'file_count' => 1,
        ]);
    }
}
