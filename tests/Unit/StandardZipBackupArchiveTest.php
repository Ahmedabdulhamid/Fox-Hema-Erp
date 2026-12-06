<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Models\BackupRun;
use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\BackupTransport;
use App\Modules\BackupRestore\Services\BackupVerifier;
use App\Modules\BackupRestore\Services\BackupWorkspace;
use App\Modules\BackupRestore\Services\PrivateFiles;
use App\Modules\BackupRestore\Services\RecoveryArtifact;
use App\Modules\BackupRestore\Services\StandardZipBackupArchive;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class StandardZipBackupArchiveTest extends TestCase
{
    private string $testRoot;

    private BackupWorkspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testRoot = storage_path('framework/testing/standard-zip-backup-'.bin2hex(random_bytes(8)));
        app(PrivateFiles::class)->directory($this->testRoot);
        $workspacePath = $this->testRoot.'/workspace';
        app(PrivateFiles::class)->directory($workspacePath);
        $this->workspace = new BackupWorkspace($workspacePath);
        config([
            'backup-restore.workspace_root' => $this->testRoot,
            'backup-restore.release_id' => 'test-release',
            'backup-restore.max_files' => 20,
            'backup-restore.max_manifest_bytes' => 1048576,
            'backup-restore.max_archive_bytes' => 1048576,
            'backup-restore.private_paths' => ['sample-private.txt'],
            'backup-restore.key_files' => [],
            'backup-restore.package_signing' => [],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $actual = realpath($this->testRoot);
            $root = realpath(storage_path('framework/testing'));
            if ($actual !== false && $root !== false && str_starts_with($actual, $root.DIRECTORY_SEPARATOR)
                && str_starts_with(basename($actual), 'standard-zip-backup-')) {
                File::deleteDirectory($actual);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_creates_a_standard_zip_with_required_layout_and_verified_checksums_without_keys(): void
    {
        config(['backup-restore.key_id' => null, 'backup-restore.key_files' => [], 'backup-restore.package_signing' => []]);
        $files = $this->sources();

        $result = app(StandardZipBackupArchive::class)->build($this->workspace, $files, $this->metadata(), static fn () => null);

        $this->assertSame('PK', file_get_contents($result['path'], false, null, 0, 2));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['path'], ZipArchive::RDONLY));
        $this->assertNotFalse($zip->locateName('database.sql'));
        $this->assertNotFalse($zip->locateName('storage/public/brand.png'));
        $this->assertNotFalse($zip->locateName('storage/private/sample-private.txt'));
        $this->assertNotFalse($zip->locateName('storage/public/'));
        $this->assertNotFalse($zip->locateName('storage/private/'));
        $this->assertNotFalse($zip->locateName('manifest.json'));
        $this->assertNotFalse($zip->locateName('README.txt'));
        $this->assertSame('database sql', $zip->getFromName('database.sql'));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('fox-hema-backup', $manifest['format']);
        $this->assertSame(1, $manifest['version']);
        $this->assertSame('test-release', $manifest['application_release']);
        $this->assertSame('test-release', $manifest['release_id']);
        $this->assertSame(str_repeat('a', 64), $manifest['schema_checksum']);
        $this->assertSame(hash('sha256', 'database sql'), $manifest['files'][0]['sha256']);
        $zip->close();

        $verified = app(StandardZipBackupArchive::class)->verify($result['path'], static fn () => null);
        $this->assertSame($result['manifest_checksum'], $verified['manifest_checksum']);
        $this->assertCount(3, $verified['manifest']['files']);

        $extractPath = $this->workspace->file('standard-extract');
        mkdir($extractPath, 0700);
        $extractor = new ZipArchive;
        $this->assertTrue($extractor->open($result['path'], ZipArchive::RDONLY));
        $this->assertTrue($extractor->extractTo($extractPath));
        $extractor->close();
        $this->assertSame('database sql', file_get_contents($extractPath.'/database.sql'));
    }

    public function test_rejects_checksum_mismatch_and_archive_size_over_limit(): void
    {
        $result = $this->buildArchive();
        $replacement = $this->source('replacement.sql', 'another sql!');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['path']));
        $this->assertTrue($zip->replaceFile($replacement, $zip->locateName('database.sql')));
        $this->assertTrue($zip->close());

        try {
            app(StandardZipBackupArchive::class)->verify($result['path'], static fn () => null);
            $this->fail('A file with a mismatched manifest checksum was accepted.');
        } catch (BackupFailure $failure) {
            $this->assertSame('checksum_mismatch', $failure->getMessage());
        }

        config(['backup-restore.max_archive_bytes' => 10]);
        $this->expectException(BackupFailure::class);
        app(StandardZipBackupArchive::class)->verify($result['path'], static fn () => null);
    }

    public function test_extracts_only_after_trusted_manifest_checksum_matches_and_authenticates_without_a_key(): void
    {
        $metadata = $this->metadata();
        $metadata['database']['database'] = 'fox_hema_pos';
        $metadata['composer_lock_checksum'] = hash_file('sha256', base_path('composer.lock'));
        $result = app(StandardZipBackupArchive::class)->build(
            $this->workspace,
            $this->sources(),
            $metadata,
            static fn () => null,
        );
        $restorePath = $this->workspace->file('restore');
        mkdir($restorePath, 0700);
        $restoreWorkspace = new BackupWorkspace($restorePath);
        $archive = app(StandardZipBackupArchive::class);
        $verified = $archive->verify($result['path'], static fn () => null);
        $artifact = new RecoveryArtifact([
            'run_uuid' => $metadata['run_uuid'],
            'attempt_uuid' => $metadata['attempt_uuid'],
            'fence' => $metadata['fence'],
            'archive_format' => 'zip-v1',
            'key_id' => null,
            'release_id' => $metadata['release_id'],
            'source_database' => $metadata['database']['database'],
            'schema_checksum' => $metadata['database']['schema_checksum'],
            'manifest_checksum' => $verified['manifest_checksum'],
            'ciphertext_checksum' => hash_file('sha256', $result['path']),
            'size_bytes' => filesize($result['path']),
            'file_count' => $verified['file_count'],
        ]);
        $artifact->authenticate([], $verified);

        try {
            $archive->extractVerified($result['path'], $restoreWorkspace, str_repeat('b', 64), static fn () => null);
            $this->fail('A ZIP with an untrusted manifest checksum was extracted.');
        } catch (BackupFailure $failure) {
            $this->assertSame('checksum_mismatch', $failure->getMessage());
        }
        $this->assertFileDoesNotExist($restoreWorkspace->file('database/database.sql'));

        $extracted = $archive->extractVerified($result['path'], $restoreWorkspace, $verified['manifest_checksum'], static fn () => null);
        $this->assertSame($verified['manifest_checksum'], $extracted['manifest_checksum']);
        $this->assertSame('database sql', file_get_contents($restoreWorkspace->file('database/database.sql')));
        $this->assertSame('brand image', file_get_contents($restoreWorkspace->file('recovered/files/public/brand.png')));
        $this->assertSame('private file', file_get_contents($restoreWorkspace->file('recovered/files/private/sample-private.txt')));
    }

    public function test_backup_readback_verifier_accepts_zip_metadata_without_legacy_encryption(): void
    {
        $metadata = $this->metadata();
        $metadata['composer_lock_checksum'] = hash_file('sha256', base_path('composer.lock'));
        $archive = $this->buildArchiveWithMetadata($metadata);
        $verified = app(StandardZipBackupArchive::class)->verify($archive['path'], static fn () => null);
        $temporaryStream = app(PrivateFiles::class)->temporaryStream();
        PrivateFiles::write($temporaryStream, file_get_contents($archive['path']));
        fflush($temporaryStream);
        $temporaryPath = stream_get_meta_data($temporaryStream)['uri'];
        $this->assertSame($verified['manifest_checksum'], app(StandardZipBackupArchive::class)->verify($temporaryPath, static fn () => null)['manifest_checksum']);
        fclose($temporaryStream);
        $attempt = $metadata['attempt_uuid'];
        $run = new BackupRun;
        $run->forceFill([
            'uuid' => $metadata['run_uuid'],
            'archive_format' => 'zip-v1',
            'encryption_key_id' => null,
            'application_version' => 'test-release',
            'schema_checksum' => str_repeat('a', 64),
            'manifest_checksum' => $verified['manifest_checksum'],
            'file_count' => $verified['file_count'],
            'destination_snapshot' => ['attempt_uuid' => $attempt, 'fence' => 1, 'database_name' => 'synthetic'],
        ]);
        app()->instance(BackupTransport::class, new class($archive['path']) extends BackupTransport
        {
            public function __construct(private readonly string $archivePath) {}

            public function download(BackupRun $run, string $path, \Closure $tick): void
            {
                $stream = app(PrivateFiles::class)->create($path);
                PrivateFiles::write($stream, file_get_contents($this->archivePath));
                fclose($stream);
            }
        });

        app(BackupVerifier::class)->verify($run, $this->workspace, static fn () => null);
        $this->assertFileDoesNotExist($this->workspace->file('readback.zip'));
    }

    public function test_restore_expansion_limit_is_checked_before_any_entry_is_written(): void
    {
        $result = $this->buildArchive();
        $restorePath = $this->workspace->file('limited-restore');
        mkdir($restorePath, 0700);
        $restoreWorkspace = new BackupWorkspace($restorePath);
        config(['backup-restore.restore.max_bytes' => 10]);

        try {
            app(StandardZipBackupArchive::class)->extractVerified(
                $result['path'],
                $restoreWorkspace,
                $result['manifest_checksum'],
                static fn () => null,
            );
            $this->fail('An archive over the restore expansion limit was extracted.');
        } catch (BackupFailure $failure) {
            $this->assertSame('restore_limit_exceeded', $failure->getMessage());
        }

        $this->assertFileDoesNotExist($restoreWorkspace->file('database/database.sql'));
    }

    #[DataProvider('maliciousEntryNames')]
    public function test_rejects_unsafe_or_unsupported_zip_entries(string $name): void
    {
        $result = $this->buildArchive();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['path']));
        $this->assertTrue($zip->addFromString($name, 'unexpected'));
        $this->assertTrue($zip->close());

        $this->expectException(BackupFailure::class);
        app(StandardZipBackupArchive::class)->verify($result['path'], static fn () => null);
    }

    public static function maliciousEntryNames(): array
    {
        return [
            ['../outside.sql'],
            ['/absolute.sql'],
            ['C:/outside.sql'],
            ['unknown/entry.txt'],
            ['storage/public/Brand.png'],
        ];
    }

    public function test_rejects_symbolic_link_entries(): void
    {
        $result = $this->buildArchive();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['path']));
        $this->assertTrue($zip->addFromString('storage/public/link', 'target'));
        $index = $zip->locateName('storage/public/link');
        $this->assertNotFalse($index);
        $this->assertTrue($zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, 0120777 << 16));
        $this->assertTrue($zip->close());

        $this->expectException(BackupFailure::class);
        app(StandardZipBackupArchive::class)->verify($result['path'], static fn () => null);
    }

    private function buildArchive(): array
    {
        return $this->buildArchiveWithMetadata($this->metadata());
    }

    /** @param array<string, mixed> $metadata
     * @return array{path: string, manifest_checksum: string, file_count: int}
     */
    private function buildArchiveWithMetadata(array $metadata): array
    {
        return app(StandardZipBackupArchive::class)->build(
            $this->workspace,
            $this->sources(),
            $metadata,
            static fn () => null,
        );
    }

    /** @return list<array{path: string, source: string, size: int, sha256: string}> */
    private function sources(): array
    {
        return [
            $this->sourceEntry('database/database.sql', 'database.sql', 'database sql'),
            $this->sourceEntry('files/public/brand.png', 'brand.png', 'brand image'),
            $this->sourceEntry('files/private/sample-private.txt', 'private.txt', 'private file'),
        ];
    }

    /** @return array{path: string, source: string, size: int, sha256: string} */
    private function sourceEntry(string $archiveSourcePath, string $filename, string $contents): array
    {
        $path = $this->source($filename, $contents);

        return [
            'path' => $archiveSourcePath,
            'source' => $path,
            'size' => strlen($contents),
            'sha256' => hash('sha256', $contents),
        ];
    }

    private function source(string $filename, string $contents): string
    {
        $path = $this->workspace->file('sources/'.$filename);
        $stream = app(PrivateFiles::class)->create($path);
        PrivateFiles::write($stream, $contents);
        fclose($stream);

        return $path;
    }

    /** @return array<string, mixed> */
    private function metadata(): array
    {
        return [
            'run_uuid' => (string) Str::uuid(),
            'attempt_uuid' => (string) Str::uuid(),
            'fence' => 1,
            'release_id' => 'test-release',
            'consistency_mode' => 'online_transactional',
            'database' => ['database' => 'synthetic', 'schema_checksum' => str_repeat('a', 64), 'migrations' => []],
        ];
    }
}
