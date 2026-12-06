<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Services\ModuleRegistry;
use App\Modules\BackupRestore\Models\BackupDestination;
use App\Modules\BackupRestore\Models\BackupOperationLease;
use App\Modules\BackupRestore\Models\BackupRun;
use App\Modules\BackupRestore\Services\BackupArchive;
use App\Modules\BackupRestore\Services\BackupEncryption;
use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\BackupLease;
use App\Modules\BackupRestore\Services\BackupLeaseManager;
use App\Modules\BackupRestore\Services\BackupTransport;
use App\Modules\BackupRestore\Services\BackupWorkspace;
use App\Modules\BackupRestore\Services\PrivateFiles;
use App\Modules\BackupRestore\Services\R2Storage;
use App\Modules\BackupRestore\Services\RecoveryArtifact;
use App\Modules\BackupRestore\Services\RecoveryDatabase;
use App\Modules\BackupRestore\Services\RecoveryEngine;
use App\Modules\BackupRestore\Services\RecoveryPackageDownload;
use App\Modules\BackupRestore\Services\RecoveryPackageVerifier;
use App\Modules\BackupRestore\Services\RecoveryResultAuthenticator;
use App\Modules\BackupRestore\Services\RecoverySql;
use App\Modules\BackupRestore\Services\RecoveryWorkspace;
use App\Modules\BackupRestore\Services\RestoreVerifier;
use App\Modules\BackupRestore\Services\StandardZipBackupArchive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\BackupFileEnvironment;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\Concerns\UsesNativeRecoveryClient;
use Tests\Support\BackupS3Fake;
use Tests\Support\FakeBackupR2Storage;
use Tests\TestCase;

class DisposableRecoveryPipelineTest extends TestCase
{
    use BackupFileEnvironment;
    use UsesIsolatedDatabase;
    use UsesNativeRecoveryClient;

    private PDO $sourceConnection;

    private string $source;

    private array $settings;

    private ?RecoveryWorkspace $recoveryWorkspace = null;

    private ?string $recoveryOwner = null;

    private ?string $fakeDiskRoot = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->recoveryDatabaseSettings();
        $this->assertSame($this->recoveryPort(), (int) DB::connection()->getConfig('port'));
        $this->setUpBackupFiles();
        Http::preventStrayRequests();
        config(['backup-restore.restore.root' => $this->backupTestRoot.'/recovery']);
        $this->sourceConnection = app(RecoveryDatabase::class)->administrator($this->settings);
        $this->source = 'codex_public_ids_test_pipeline_'.bin2hex(random_bytes(8));
        $this->sourceConnection->exec('CREATE DATABASE '.$this->source.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->sourceConnection->exec('USE '.$this->source);
        foreach ([
            "CREATE TABLE branches (id bigint unsigned PRIMARY KEY, name varchar(80) NOT NULL) ENGINE=InnoDB COMMENT='Synthetic branch ledger'",
            'CREATE TABLE brands (id bigint unsigned PRIMARY KEY, icon varchar(100) DEFAULT NULL) ENGINE=InnoDB',
            'CREATE TABLE product_images (id bigint unsigned PRIMARY KEY, disk varchar(20) NOT NULL, path varchar(100) NOT NULL) ENGINE=InnoDB',
            'CREATE TABLE sales_invoices (id bigint unsigned PRIMARY KEY, branch_id bigint unsigned NOT NULL, amount decimal(18,4) NOT NULL, status varchar(20) NOT NULL, CONSTRAINT invoice_branch FOREIGN KEY (branch_id) REFERENCES branches(id), CONSTRAINT invoice_amount CHECK (amount >= 0)) ENGINE=InnoDB',
            'CREATE TABLE synthetic_ledger_entries (id bigint unsigned PRIMARY KEY, branch_id bigint unsigned NOT NULL, amount decimal(18,4) NOT NULL, CONSTRAINT treasury_branch FOREIGN KEY (branch_id) REFERENCES branches(id)) ENGINE=InnoDB',
            'CREATE TABLE stock_movements (id bigint unsigned PRIMARY KEY, branch_id bigint unsigned NOT NULL, quantity decimal(18,4) NOT NULL, CONSTRAINT stock_branch FOREIGN KEY (branch_id) REFERENCES branches(id)) ENGINE=InnoDB',
            "INSERT INTO branches VALUES (1,'Synthetic branch'),(2,'Synthetic warehouse')",
            "INSERT INTO brands VALUES (1,'brand.png')",
            "INSERT INTO product_images VALUES (1,'public','products/shirt.png')",
            "INSERT INTO sales_invoices VALUES (1,1,123.4567,'posted')",
            'INSERT INTO synthetic_ledger_entries VALUES (1,1,123.4567)',
            'INSERT INTO stock_movements VALUES (1,1,-1.0000)',
        ] as $sql) {
            $this->sourceConnection->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->recoveryWorkspace !== null) {
                $target = 'fh_recovery_'.$this->recoveryWorkspace->operation;
                $exists = $this->sourceConnection->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');
                $exists->execute([$target]);
                if ((int) $exists->fetchColumn() > 0) {
                    app(RecoveryDatabase::class)->cleanup($this->settings, $target, $this->recoveryWorkspace, $this->recoveryOwner);
                }
            }
            if (isset($this->source)) {
                $this->assertStringStartsWith('codex_public_ids_test_pipeline_', $this->source);
                $this->sourceConnection->exec('DROP DATABASE '.$this->source);
            }
            if ($this->fakeDiskRoot !== null) {
                $this->removeBackupTestDirectory($this->fakeDiskRoot);
            }
            if (isset($this->backupTestRoot)) {
                $this->removeBackupTestDirectory($this->backupTestRoot);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_signed_recovery_package_runs_the_replacement_wizard_end_to_end(): void
    {
        $this->assertSame(33317, (int) DB::connection()->getConfig('port'));
        $serverVersion = (string) $this->sourceConnection->query('SELECT VERSION()')->fetchColumn();
        $this->assertStringStartsWith('8.0.46', $serverVersion);
        $nativeClient = getenv('RECOVERY_TEST_MYSQL_CLIENT');
        $nativeDump = getenv('RECOVERY_TEST_MYSQLDUMP');
        $this->assertIsString($nativeClient);
        $this->assertNotSame('', $nativeClient);
        $this->assertIsString($nativeDump);
        $this->assertNotSame('', $nativeDump);
        $this->assertFileExists($nativeClient);
        $this->assertFileExists($nativeDump);

        $container = getenv('RECOVERY_TEST_MYSQL_CONTAINER');
        putenv('RECOVERY_TEST_MYSQL_CONTAINER=');
        try {
            app(ModuleRegistry::class)->register();
            Module::query()->where('code', 'backup_restore')->update(['is_active' => true]);
            setPermissionsTeamId(null);
            $actor = $this->provisionTestSuperAdmin();
            $actor->forceFill(['must_change_password' => false])->save();

            $objectDisk = Storage::fake('backup-engine-r2-'.bin2hex(random_bytes(8)));
            $this->fakeDiskRoot = $objectDisk->path('');
            $objectStore = new BackupS3Fake($objectDisk);
            app()->instance(R2Storage::class, new FakeBackupR2Storage($objectStore));

            $runUuid = (string) Str::uuid();
            $attemptUuid = (string) Str::uuid();
            $workspace = BackupWorkspace::forLease(new BackupLease($runUuid, bin2hex(random_bytes(32)), 1));
            $dumpPath = $workspace->file('synthetic.sql');
            file_put_contents($dumpPath, $this->recoveryDump($this->backupTestRoot, $this->source, [
                '--single-transaction',
                '--skip-lock-tables',
                '--hex-blob',
                '--skip-triggers',
                '--routines=false',
                '--events=false',
            ]));

            $tables = ['branches', 'brands', 'product_images', 'sales_invoices', 'stock_movements', 'synthetic_ledger_entries'];
            $before = $this->rows($this->sourceConnection, $tables);
            $mediaContents = [
                'files/public/brand.png' => 'e2e-synthetic-brand',
                'files/public/products/shirt.png' => 'e2e-synthetic-shirt',
                'files/private/master-data/exports/12345678-1234-4234-8234-123456789abc.xlsx' => "id,value\n1,synthetic\n",
            ];
            $files = [[
                'path' => 'database/database.sql',
                'source' => $dumpPath,
                'size' => filesize($dumpPath),
                'sha256' => hash_file('sha256', $dumpPath),
                'mtime' => 1,
                'mode' => 0600,
            ]];
            foreach ($mediaContents as $path => $contents) {
                $sourcePath = $workspace->file(str_replace('/', '-', $path));
                file_put_contents($sourcePath, $contents);
                $files[] = [
                    'path' => $path,
                    'source' => $sourcePath,
                    'size' => filesize($sourcePath),
                    'sha256' => hash_file('sha256', $sourcePath),
                    'mtime' => 1,
                    'mode' => 0600,
                ];
            }

            $schemaChecksum = app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection);
            $archive = app(BackupArchive::class)->build($workspace, $files, [
                'run_uuid' => $runUuid,
                'attempt_uuid' => $attemptUuid,
                'fence' => 1,
                'release_id' => config('backup-restore.release_id'),
                'composer_lock_checksum' => hash_file('sha256', base_path('composer.lock')),
                'consistency_mode' => 'online_transactional',
                'database' => ['database' => $this->source, 'schema_checksum' => $schemaChecksum, 'migrations' => []],
            ], static fn () => null);
            $encryptedPath = $workspace->file('synthetic.fhbk');
            app(BackupEncryption::class)->encrypt($archive['path'], $encryptedPath, 'v1', [
                'run_uuid' => $runUuid,
                'attempt_uuid' => $attemptUuid,
                'fence' => 1,
                'manifest_checksum' => $archive['manifest_checksum'],
            ], static fn () => null);
            $encryptedChecksum = hash_file('sha256', $encryptedPath);

            $destination = BackupDestination::factory()->create([
                'name' => 'Synthetic recovery package destination',
                'endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com',
                'bucket' => 'synthetic-only',
                'prefix' => 'synthetic-namespace',
                'status' => 'active',
            ])->fresh();
            $objectKey = 'runs/'.$runUuid.'/attempt-'.$attemptUuid.'.fhbk';
            $run = BackupRun::factory()->create([
                'uuid' => $runUuid,
                'destination_id' => $destination->id,
                'status' => 'available',
                'verification_status' => 'checksum_verified',
                'verified_at' => now(),
                'completed_at' => now(),
                'archive_format' => 'fhbk-v1/fhar-v1',
                'encryption_key_id' => 'v1',
                'application_version' => config('backup-restore.release_id'),
                'schema_checksum' => $schemaChecksum,
                'manifest_checksum' => $archive['manifest_checksum'],
                'ciphertext_checksum' => $encryptedChecksum,
                'size_bytes' => filesize($encryptedPath),
                'file_count' => count($files),
                'object_key' => $objectKey,
                'destination_snapshot' => [
                    'endpoint' => $destination->endpoint,
                    'bucket' => $destination->bucket,
                    'prefix' => $destination->prefix,
                    'configuration_version' => $destination->configuration_version,
                    'attempt_uuid' => $attemptUuid,
                    'fence' => 1,
                    'database_name' => $this->source,
                ],
            ]);
            $objectDisk->put($destination->prefix.'/'.$objectKey, file_get_contents($encryptedPath));

            $packageKeyPair = sodium_crypto_sign_keypair();
            $packagePrivateKey = sodium_crypto_sign_secretkey($packageKeyPair);
            $packagePublicKey = sodium_crypto_sign_publickey($packageKeyPair);
            sodium_memzero($packageKeyPair);
            $packagePrivatePath = $this->backupTestRoot.'/keys/package-signing.key';
            $packagePublicPath = $this->backupTestRoot.'/keys/package-signing.pub';
            $this->writeFixtureFile($packagePrivatePath, $packagePrivateKey);
            sodium_memzero($packagePrivateKey);
            $this->writeFixtureFile($packagePublicPath, $packagePublicKey);
            config([
                'backup-restore.package_signing.key_id' => 'e2e-package-key',
                'backup-restore.package_signing.private_key_file' => $packagePrivatePath,
                'backup-restore.package_signing.public_key' => base64_encode($packagePublicKey),
            ]);

            $resultKeyPair = sodium_crypto_sign_keypair();
            $resultPrivateKey = sodium_crypto_sign_secretkey($resultKeyPair);
            $resultPublicKey = sodium_crypto_sign_publickey($resultKeyPair);
            sodium_memzero($resultKeyPair);
            $resultKeyRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fh-result-test-'.bin2hex(random_bytes(16));
            app(PrivateFiles::class)->directory($resultKeyRoot);
            $resultPrivatePath = $resultKeyRoot.'/recovery-result.key';
            $resultPublicPath = $resultKeyRoot.'/recovery-result.pub';
            $this->writeFixtureFile($resultPrivatePath, $resultPrivateKey);
            sodium_memzero($resultPrivateKey);
            $this->writeFixtureFile($resultPublicPath, $resultPublicKey);

            ob_start();
            app(RecoveryPackageDownload::class)->response($actor, $run->uuid)->sendContent();
            $packageBytes = ob_get_clean();
            $this->assertIsString($packageBytes);
            $packagePath = $this->backupTestRoot.'/recovery-package.tar';
            $this->writeFixtureFile($packagePath, $packageBytes);
            $this->assertSame(['HeadObject', 'GetObject'], $objectStore->commands);
            $this->assertSame($encryptedChecksum, hash_file('sha256', $encryptedPath));

            $verifiedPackage = app(RecoveryPackageVerifier::class)->preflight($packagePath);
            $this->assertSame($runUuid, $verifiedPackage['descriptor']['identity']['run_uuid']);
            $this->assertSame($encryptedChecksum, $verifiedPackage['descriptor']['identity']['ciphertext_checksum']);
            $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $verifiedPackage['package_manifest_sha256']);

            $operation = bin2hex(random_bytes(16));
            $target = 'fh_recovery_'.$operation;
            $exists = $this->sourceConnection->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $exists->execute([$target]);
            $this->assertSame(0, (int) $exists->fetchColumn(), 'The unique recovery database must not already exist.');

            $kit = [
                'endpoint' => $destination->endpoint,
                'bucket' => $destination->bucket,
                'prefix' => $destination->prefix,
                'operation' => $operation,
                'target' => $target,
                'root' => config('backup-restore.restore.root'),
                'key_id' => 'v1',
                'key_file' => $this->backupKeyPath,
                'release_id' => config('backup-restore.release_id'),
                'client_binary' => $nativeClient,
                'database' => $this->settings,
            ];
            $kitPath = $this->backupTestRoot.'/recovery-kit.json';
            $this->writeFixtureFile($kitPath, json_encode($kit, JSON_THROW_ON_ERROR));

            $publicParent = $this->backupTestRoot.'/replacement-public-parent';
            $publicDestination = $publicParent.'/public-media';
            $privateParent = $this->backupTestRoot.'/replacement-private-parent';
            $privateDestination = $privateParent.'/private-media';
            foreach ([$publicParent, $publicDestination, $privateParent, $privateDestination] as $directory) {
                mkdir($directory, 0700);
                app(PrivateFiles::class)->directory($directory);
            }

            $input = implode(PHP_EOL, [
                $packagePath,
                $kitPath,
                $packagePublicPath,
                'e2e-package-key',
                $resultPrivatePath,
                $resultPublicPath,
                'e2e-result-key',
                $publicParent,
                $publicDestination,
                $privateParent,
                $privateDestination,
                'REPLACE',
                'FINALIZE',
                '',
            ]);
            $process = new Process(
                [PHP_BINARY, base_path('app/Modules/BackupRestore/Console/recovery-wizard.php')],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'unavailable_original_database',
                    'DB_HOST' => '127.0.0.1',
                    'DB_PORT' => '1',
                    'DB_DATABASE' => 'unavailable_original_database',
                ],
            );
            $process->setInput($input);
            $process->setTimeout(300)->run();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().PHP_EOL.$process->getOutput());
            $this->assertStringContainsString('Package authentication passed.', $process->getOutput());
            $this->assertStringContainsString('Isolated recovery verified', $process->getOutput());
            $this->assertStringContainsString('Media finalization completed', $process->getOutput());

            $operationPath = $kit['root'].'/'.$operation;
            $ownerPath = $operationPath.'/owner.json';
            $this->assertFileExists($ownerPath);
            $owner = json_decode(file_get_contents($ownerPath), true, flags: JSON_THROW_ON_ERROR)['owner'];
            $this->recoveryOwner = $owner;
            $this->recoveryWorkspace = new RecoveryWorkspace(new BackupWorkspace($operationPath), $operation, $owner);

            $resultPath = $operationPath.'/recovery-result.json';
            $signaturePath = $operationPath.'/recovery-result.sig';
            $readyPath = $operationPath.'/recovery-result.ready';
            $resultBytes = file_get_contents($resultPath);
            $signature = file_get_contents($signaturePath);
            $ready = json_decode(file_get_contents($readyPath), true, flags: JSON_THROW_ON_ERROR);
            app(RecoveryResultAuthenticator::class)->verify($resultBytes, $signature, $resultPublicPath);
            $this->assertSame(hash('sha256', $resultBytes), $ready['result_sha256']);
            $this->assertSame(hash('sha256', $signature), $ready['signature_sha256']);
            $recoveryResult = json_decode($resultBytes, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($operation, $recoveryResult['recovery_operation_id']);
            $this->assertSame($runUuid, $recoveryResult['backup']['identity']['run_uuid']);
            $this->assertSame($verifiedPackage['package_manifest_sha256'], $recoveryResult['backup']['package_manifest_sha256']);
            $this->assertTrue($recoveryResult['database_verification']['verified']);
            $this->assertTrue($recoveryResult['media_verification']['verified']);
            $this->assertFalse($recoveryResult['disaster_recovery_ready']);

            $this->sourceConnection->exec('USE '.$target);
            $this->assertSame($before, $this->rows($this->sourceConnection, $tables));
            $this->assertSame($schemaChecksum, app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection));
            $this->assertSame($files[1]['sha256'], hash_file('sha256', $publicDestination.'/brand.png'));
            $this->assertSame($files[2]['sha256'], hash_file('sha256', $publicDestination.'/products/shirt.png'));
            $this->assertSame($files[3]['sha256'], hash_file('sha256', $privateDestination.'/master-data/exports/12345678-1234-4234-8234-123456789abc.xlsx'));
        } finally {
            if (isset($resultKeyRoot)) {
                foreach (['recovery-result.key', 'recovery-result.pub'] as $keyFile) {
                    if (is_file($resultKeyRoot.'/'.$keyFile)) {
                        unlink($resultKeyRoot.'/'.$keyFile);
                    }
                }
                rmdir($resultKeyRoot);
            }
            $operationPath = isset($kit) ? $kit['root'].'/'.$kit['operation'] : '';
            if ($operationPath !== '' && is_file($operationPath.'/owner.json')) {
                $owner = json_decode(file_get_contents($operationPath.'/owner.json'), true, flags: JSON_THROW_ON_ERROR)['owner'];
                $this->recoveryOwner = $owner;
                $this->recoveryWorkspace = new RecoveryWorkspace(new BackupWorkspace($operationPath), $kit['operation'], $owner);
            }
            if ($container === false) {
                putenv('RECOVERY_TEST_MYSQL_CONTAINER');
            } else {
                putenv('RECOVERY_TEST_MYSQL_CONTAINER='.$container);
            }
        }
    }

    #[DataProvider('pipelineModes')]
    public function test_disposable_dump_archive_encryption_fake_storage_and_independent_cli_restore(string $mode): void
    {
        $run = (string) Str::uuid();
        $attempt = (string) Str::uuid();
        $workspace = BackupWorkspace::forLease(new BackupLease($run, bin2hex(random_bytes(32)), 1));
        $dump = $workspace->file('synthetic.sql');
        $dumpContents = $this->recoveryDump($this->backupTestRoot, $this->source,
            ['--single-transaction', '--skip-lock-tables', '--hex-blob', '--skip-triggers', '--routines=false', '--events=false']);
        file_put_contents($dump, $dumpContents);
        file_put_contents(storage_path('framework/testing/phase6b/synthetic-dump.sql'), file_get_contents($dump));
        $tables = ['branches', 'brands', 'product_images', 'sales_invoices', 'stock_movements', 'synthetic_ledger_entries'];
        $before = $this->rows($this->sourceConnection, $tables);
        $files = [];
        foreach (['database/database.sql' => $dump, 'files/public/brand.png' => 'synthetic-brand', 'files/public/products/shirt.png' => 'synthetic-shirt'] as $path => $contents) {
            $source = $path === 'database/database.sql' ? $dump : $workspace->file(str_replace('/', '-', $path));
            if ($source !== $dump) {
                file_put_contents($source, $contents);
            }
            $files[] = ['path' => $path, 'source' => $source, 'size' => filesize($source), 'sha256' => hash_file('sha256', $source), 'mtime' => 1, 'mode' => 0600];
        }
        $schemaChecksum = app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection);
        $archive = app(BackupArchive::class)->build($workspace, $files, ['run_uuid' => $run, 'attempt_uuid' => $attempt, 'fence' => 1,
            'release_id' => config('backup-restore.release_id'), 'composer_lock_checksum' => hash_file('sha256', base_path('composer.lock')),
            'consistency_mode' => 'online_transactional', 'database' => ['database' => $this->source, 'schema_checksum' => $schemaChecksum, 'migrations' => []]], static fn () => null);
        $encrypted = $workspace->file('synthetic.fhbk');
        app(BackupEncryption::class)->encrypt($archive['path'], $encrypted, 'v1', ['run_uuid' => $run, 'attempt_uuid' => $attempt, 'fence' => 1, 'manifest_checksum' => $archive['manifest_checksum']], static fn () => null);
        $identity = ['run_uuid' => $run, 'attempt_uuid' => $attempt, 'fence' => 1, 'key_id' => 'v1', 'release_id' => config('backup-restore.release_id'),
            'source_database' => $this->source, 'schema_checksum' => $schemaChecksum, 'manifest_checksum' => $archive['manifest_checksum'],
            'ciphertext_checksum' => hash_file('sha256', $encrypted), 'size_bytes' => filesize($encrypted), 'file_count' => count($files)];
        $object = 'runs/'.$run.'/attempt-'.$attempt.'.fhbk';
        $disk = Storage::fake('phase6b-object-store');
        $disk->put('synthetic-namespace/'.$object, file_get_contents($encrypted));
        $downloaded = $workspace->file('offline-artifact.fhbk');
        $stream = app(PrivateFiles::class)->create($downloaded);
        PrivateFiles::write($stream, $disk->get('synthetic-namespace/'.$object));
        fclose($stream);
        $this->assertSame($identity['ciphertext_checksum'], hash_file('sha256', $downloaded));
        $operation = bin2hex(random_bytes(16));
        $kit = ['endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'bucket' => 'synthetic-only', 'prefix' => 'synthetic-namespace',
            'operation' => $operation, 'target' => 'fh_recovery_'.$operation, 'root' => config('backup-restore.restore.root'),
            'key_id' => 'v1', 'key_file' => $this->backupKeyPath, 'release_id' => config('backup-restore.release_id'),
            'client_binary' => $this->recoveryClientBinary($this->backupTestRoot), 'database' => $this->settings];
        $descriptor = ['endpoint' => $kit['endpoint'], 'bucket' => $kit['bucket'], 'prefix' => $kit['prefix'], 'object_key' => $object, 'identity' => $identity];
        if ($mode === 'wrong_key') {
            file_put_contents($this->backupKeyPath, base64_encode(random_bytes(32)));
        } elseif ($mode === 'corrupted_ciphertext') {
            $bytes = file_get_contents($downloaded);
            $bytes = substr_replace($bytes, chr(ord($bytes[500]) ^ 1), 500, 1);
            file_put_contents($downloaded, $bytes);
            $descriptor['identity']['ciphertext_checksum'] = hash('sha256', $bytes);
        } elseif ($mode === 'namespace_mismatch') {
            $descriptor['prefix'] = 'different-synthetic-namespace';
        } elseif ($mode === 'truncated_artifact') {
            file_put_contents($downloaded, substr(file_get_contents($downloaded), 0, -10));
        }
        foreach (['kit' => $kit, 'descriptor' => $descriptor] as $name => $contents) {
            $stream = app(PrivateFiles::class)->create($workspace->file($name.'.json'));
            PrivateFiles::write($stream, json_encode($contents, JSON_THROW_ON_ERROR));
            fclose($stream);
        }
        $cli = new Process([PHP_BINARY, base_path('app/Modules/BackupRestore/Console/recover.php'), '--kit='.$workspace->file('kit.json'),
            '--descriptor='.$workspace->file('descriptor.json'), '--artifact='.$downloaded, '--approve-isolated'], base_path(),
            ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'unavailable_original_database', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_DATABASE' => 'unavailable_original_database']);
        try {
            $cli->setTimeout(90)->run();
            if ($mode !== 'verified') {
                $this->assertSame(1, $cli->getExitCode());
                $this->assertMatchesRegularExpression('/Recovery refused: (authentication_failed|archive_invalid|restore_identity_mismatch)/', $cli->getErrorOutput());
                $exists = $this->sourceConnection->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');
                $exists->execute([$kit['target']]);
                $this->assertSame(0, (int) $exists->fetchColumn());
                $this->assertSame($before, $this->rows($this->sourceConnection, $tables));

                return;
            }
            $this->assertSame(0, $cli->getExitCode(), $cli->getErrorOutput());
            $result = json_decode($cli->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($result['archive_integrity_verified']);
            $this->assertTrue($result['isolated_restoration_verified']);
            $this->assertFalse($result['production_recovery_ready']);
            $this->sourceConnection->exec('USE '.$kit['target']);
            $this->assertSame($before, $this->rows($this->sourceConnection, $tables));
            $this->assertSame($schemaChecksum, app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection));
            $this->assertSame('Synthetic branch ledger', $this->sourceConnection->query("SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='branches'")->fetchColumn());
            foreach (array_slice($files, 1) as $file) {
                $recovered = $kit['root'].'/'.$operation.'/recovered/'.$file['path'];
                $this->assertSame($file['sha256'], hash_file('sha256', $recovered));
            }
            file_put_contents(storage_path('framework/testing/phase6b/disposable-recovery.json'), json_encode(['component_pipeline_verified' => true, 'independent_cli_verified' => true,
                'original_application_database_unavailable' => true, 'tables' => count($tables), 'rows' => 7, 'media_files' => 2,
                'schema_and_record_equality' => true, 'real_capture_engine' => 'blocked_not_bypassed', 'real_r2_operations' => false], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } finally {
            $path = $kit['root'].'/'.$operation;
            if (is_file($path.'/owner.json')) {
                $owner = json_decode(file_get_contents($path.'/owner.json'), true, flags: JSON_THROW_ON_ERROR)['owner'];
                $this->recoveryOwner = $owner;
                $this->recoveryWorkspace = new RecoveryWorkspace(new BackupWorkspace($path), $operation, $owner);
            }
            $disk->deleteDirectory('synthetic-namespace');
        }
    }

    /** @return list<array{string}> */
    public static function pipelineModes(): array
    {
        return [['verified'], ['wrong_key'], ['corrupted_ciphertext'], ['namespace_mismatch'], ['truncated_artifact']];
    }

    public function test_full_disposable_erp_schema_language_probe_reports_unsupported_features_without_importing(): void
    {
        $database = DB::connection()->getDatabaseName();
        $this->assertStringStartsWith('codex_public_ids_test_', $database);
        $source = $this->backupTestRoot.'/full-disposable-schema.sql';
        file_put_contents($source, $this->recoveryDump($this->backupTestRoot, $database,
            ['--no-data', '--skip-triggers', '--routines=false', '--events=false']));
        $expected = DB::connection()->getSchemaBuilder()->getTableListing($database, false);
        try {
            $counts = app(RecoverySql::class)->prepare($source, $this->backupTestRoot.'/validated-schema.sql', static fn () => null);
            $this->assertCount(count($expected), $counts);
            $result = ['classification' => 'verified_in_disposable_mariadb', 'schema_language_compatible' => true, 'tables' => count($counts), 'actual_data_restore' => 'not_tested_by_this_probe'];
        } catch (BackupFailure $failure) {
            $this->assertSame('restore_sql_unsupported', $failure->getMessage());
            $validated = $this->backupTestRoot.'/validated-schema.sql';
            preg_match_all('/CREATE TABLE `([^`]+)`/', (string) file_get_contents($source), $sourceTables);
            preg_match_all('/CREATE TABLE `([^`]+)`/', is_file($validated) ? (string) file_get_contents($validated) : '', $validatedTables);
            $candidates = array_values(array_diff($sourceTables[1], $validatedTables[1]));
            $result = ['classification' => 'blocked_by_unresolved_safety_risk', 'schema_language_compatible' => false,
                'reason' => $failure->getMessage(), 'tables' => count($expected), 'first_uncompiled_table' => $candidates[0] ?? null,
                'actual_data_restore' => 'not_attempted'];
            file_put_contents(storage_path('framework/testing/phase6b/full-disposable-schema.sql'), file_get_contents($source));
        }
        file_put_contents(storage_path('framework/testing/phase6b/full-schema-language-probe.json'), json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->assertNull($this->recoveryWorkspace);
    }

    public function test_standard_zip_backup_and_isolated_restore_end_to_end(): void
    {
        $this->assertSame(33317, (int) DB::connection()->getConfig('port'));
        config([
            'backup-restore.release_id' => 'synthetic-zip-e2e-release',
            'backup-restore.key_id' => null,
            'backup-restore.key_files' => [],
            'backup-restore.package_signing' => [],
            'backup-restore.restore.enabled' => true,
            'backup-restore.restore.client_binary' => $this->recoveryClientBinary($this->backupTestRoot),
        ]);

        $runUuid = (string) Str::uuid();
        $attemptUuid = (string) Str::uuid();
        $backupWorkspace = BackupWorkspace::forLease(new BackupLease($runUuid, bin2hex(random_bytes(32)), 1));
        $dumpPath = $backupWorkspace->file('database.sql');
        file_put_contents($dumpPath, $this->recoveryDump($this->backupTestRoot, $this->source, [
            '--single-transaction',
            '--skip-lock-tables',
            '--hex-blob',
            '--skip-triggers',
            '--routines=false',
            '--events=false',
        ]));

        $tables = ['branches', 'brands', 'product_images', 'sales_invoices', 'stock_movements', 'synthetic_ledger_entries'];
        $before = $this->rows($this->sourceConnection, $tables);
        $schemaChecksum = app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection);
        $files = [[
            'path' => 'database/database.sql',
            'source' => $dumpPath,
            'size' => filesize($dumpPath),
            'sha256' => hash_file('sha256', $dumpPath),
            'mtime' => 1,
            'mode' => 0600,
        ]];
        $mediaContents = [
            'files/public/brand.png' => 'synthetic-zip-brand',
            'files/public/products/shirt.png' => 'synthetic-zip-shirt',
            'files/private/master-data/exports/12345678-1234-4234-8234-123456789abc.xlsx' => "id,value\n1,synthetic\n",
        ];
        $expectedMediaChecksums = [];
        foreach ($mediaContents as $path => $contents) {
            $sourcePath = $backupWorkspace->file(substr(hash('sha256', $path), 0, 16).'.bin');
            file_put_contents($sourcePath, $contents);
            $files[] = [
                'path' => $path,
                'source' => $sourcePath,
                'size' => filesize($sourcePath),
                'sha256' => hash_file('sha256', $sourcePath),
                'mtime' => 1,
                'mode' => 0600,
            ];
            $archivePath = str_starts_with($path, 'files/public/')
                ? 'storage/public/'.substr($path, strlen('files/public/'))
                : 'storage/private/'.substr($path, strlen('files/private/'));
            $expectedMediaChecksums[$archivePath] = hash_file('sha256', $sourcePath);
        }

        $archive = app(StandardZipBackupArchive::class)->build($backupWorkspace, $files, [
            'run_uuid' => $runUuid,
            'attempt_uuid' => $attemptUuid,
            'fence' => 1,
            'release_id' => config('backup-restore.release_id'),
            'composer_lock_checksum' => hash_file('sha256', base_path('composer.lock')),
            'consistency_mode' => 'online_transactional',
            'database' => [
                'database' => $this->source,
                'schema_checksum' => $schemaChecksum,
                'migrations' => [],
                'row_counts' => array_map('count', $before),
            ],
        ], static fn () => null);
        $verifiedArchive = app(StandardZipBackupArchive::class)->verify($archive['path'], static fn () => null);
        $this->assertSame($archive['manifest_checksum'], $verifiedArchive['manifest_checksum']);
        $this->assertSame('fox-hema-backup', $verifiedArchive['manifest']['format']);
        $this->assertSame($schemaChecksum, $verifiedArchive['manifest']['schema_checksum']);
        $this->assertSame('database.sql', $verifiedArchive['manifest']['files'][0]['path']);
        $this->assertSame(hash_file('sha256', $dumpPath), $verifiedArchive['manifest']['files'][0]['sha256']);

        $destination = BackupDestination::factory()->create([
            'name' => 'Synthetic standard ZIP destination',
            'bucket' => 'synthetic-standard-zip',
            'prefix' => 'synthetic-zip-namespace',
            'status' => 'active',
        ])->fresh();
        $objectKey = 'runs/'.$runUuid.'/attempt-'.$attemptUuid.'.zip';
        $archiveChecksum = hash_file('sha256', $archive['path']);
        $run = BackupRun::factory()->create([
            'uuid' => $runUuid,
            'destination_id' => $destination->id,
            'status' => 'available',
            'verification_status' => 'checksum_verified',
            'verified_at' => now(),
            'completed_at' => now(),
            'archive_format' => 'zip-v1',
            'encryption_key_id' => null,
            'application_version' => config('backup-restore.release_id'),
            'schema_checksum' => $schemaChecksum,
            'manifest_checksum' => $archive['manifest_checksum'],
            'ciphertext_checksum' => $archiveChecksum,
            'size_bytes' => filesize($archive['path']),
            'file_count' => $verifiedArchive['file_count'],
            'object_key' => $objectKey,
            'destination_snapshot' => [
                'endpoint' => $destination->endpoint,
                'bucket' => $destination->bucket,
                'prefix' => $destination->prefix,
                'configuration_version' => $destination->configuration_version,
                'attempt_uuid' => $attemptUuid,
                'fence' => 1,
                'database_name' => $this->source,
            ],
        ]);

        $objectDisk = Storage::fake('standard-zip-r2-'.bin2hex(random_bytes(8)));
        $this->fakeDiskRoot = $objectDisk->path('');
        $objectStore = new BackupS3Fake($objectDisk);
        app()->instance(R2Storage::class, new FakeBackupR2Storage($objectStore));
        $backupLease = new BackupLease($runUuid, bin2hex(random_bytes(32)), 1);
        BackupOperationLease::query()->create([
            'scope' => 'global',
            'operation_uuid' => $runUuid,
            'operation_type' => 'backup',
            'owner_token' => $backupLease->owner,
            'fencing_number' => 1,
            'heartbeat_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);
        $transport = app(BackupTransport::class);
        try {
            $transport->upload($run, $archive['path'], $backupLease, static fn () => null);
        } finally {
            app(BackupLeaseManager::class)->release($backupLease);
        }

        $storageKey = $destination->prefix.'/'.$objectKey;
        $this->assertContains('CompleteMultipartUpload', $objectStore->commands);
        $this->assertSame('zip-v1', $objectStore->metadata[$storageKey]['format']);
        $downloadedPath = $backupWorkspace->file('downloaded.zip');
        $transport->download($run, $downloadedPath, static fn () => null);
        $this->assertContains('GetObject', $objectStore->commands);
        $this->assertSame($archiveChecksum, hash_file('sha256', $downloadedPath));
        $downloadedVerification = app(StandardZipBackupArchive::class)->verify($downloadedPath, static fn () => null);
        $this->assertSame($run->manifest_checksum, $downloadedVerification['manifest_checksum']);

        $artifact = new RecoveryArtifact([
            'run_uuid' => $runUuid,
            'attempt_uuid' => $attemptUuid,
            'fence' => 1,
            'archive_format' => 'zip-v1',
            'key_id' => null,
            'release_id' => config('backup-restore.release_id'),
            'source_database' => $this->source,
            'ciphertext_checksum' => $run->ciphertext_checksum,
            'manifest_checksum' => $run->manifest_checksum,
            'schema_checksum' => $run->schema_checksum,
            'size_bytes' => $run->size_bytes,
            'file_count' => $run->file_count,
        ]);
        $this->assertNull($artifact->identity['key_id']);
        $operation = bin2hex(random_bytes(16));
        $owner = bin2hex(random_bytes(32));
        $workspace = RecoveryWorkspace::create($operation, $owner);
        $this->recoveryWorkspace = $workspace;
        $this->recoveryOwner = $owner;
        $restoredMediaChecksums = [];
        $heartbeat = function () use ($workspace, $expectedMediaChecksums, &$restoredMediaChecksums): void {
            foreach ($expectedMediaChecksums as $archivePath => $checksum) {
                $relative = str_starts_with($archivePath, 'storage/public/')
                    ? 'files/public/'.substr($archivePath, strlen('storage/public/'))
                    : 'files/private/'.substr($archivePath, strlen('storage/private/'));
                $recoveredPath = $workspace->files->file('recovered/'.$relative);
                if (is_file($recoveredPath)) {
                    $restoredMediaChecksums[$archivePath] = hash_file('sha256', $recoveredPath);
                }
            }
        };
        $target = 'fh_recovery_'.$operation;
        $result = app(RecoveryEngine::class)->restore(
            $artifact,
            $workspace,
            $target,
            $owner,
            $this->settings,
            static function (string $path, \Closure $tick) use ($transport, $run): void {
                $transport->download($run, $path, $tick);
            },
            $heartbeat,
        );

        $this->assertTrue($result['archive_integrity_verified']);
        $this->assertTrue($result['isolated_restoration_completed']);
        $this->assertTrue($result['isolated_restoration_verified']);
        $this->assertFalse($result['production_recovery_ready']);
        $this->assertSame(3, $result['foreign_keys_verified']);
        $this->assertSame(count($expectedMediaChecksums), $result['files_verified']);
        ksort($expectedMediaChecksums);
        ksort($restoredMediaChecksums);
        $this->assertSame($expectedMediaChecksums, $restoredMediaChecksums);

        $this->sourceConnection->exec('USE '.$target);
        $this->assertSame($before, $this->rows($this->sourceConnection, $tables));
        $this->assertSame($schemaChecksum, app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection));
        $this->sourceConnection->exec('USE '.$this->source);
        $this->assertSame($before, $this->rows($this->sourceConnection, $tables));
        $this->assertSame($schemaChecksum, app(RestoreVerifier::class)->schemaChecksum($this->sourceConnection));
    }

    /** @param list<string> $tables
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function rows(PDO $database, array $tables): array
    {
        $result = [];
        foreach ($tables as $table) {
            $result[$table] = $database->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        }

        return $result;
    }

    private function writeFixtureFile(string $path, string $contents): void
    {
        $stream = app(PrivateFiles::class)->create($path);
        PrivateFiles::write($stream, $contents);
        fclose($stream);
    }
}
