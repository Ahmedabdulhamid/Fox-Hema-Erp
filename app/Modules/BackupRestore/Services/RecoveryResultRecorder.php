<?php

namespace App\Modules\BackupRestore\Services;

use PDO;

final class RecoveryResultRecorder
{
    /**
     * @param  array<string, mixed>  $kit
     * @param  array<string, mixed>  $package
     * @param  array<string, mixed>  $verification
     * @return array<string, string>
     */
    public function record(#[\SensitiveParameter] array $kit, array $package, array $verification, string $privateKeyPath, string $keyId): array
    {
        app(RecoveryResultAuthenticator::class)->assertKeyId($keyId);
        $operation = $kit['operation'] ?? null;
        $target = $kit['target'] ?? null;
        if (! is_string($operation) || ! preg_match('/\A[a-f0-9]{32}\z/D', $operation)
            || ! is_string($target) || $target !== 'fh_recovery_'.$operation
            || ($verification['archive_integrity_verified'] ?? null) !== true
            || ($verification['isolated_restoration_completed'] ?? null) !== true
            || ($verification['isolated_restoration_verified'] ?? null) !== true
            || ($verification['production_recovery_ready'] ?? null) !== false) {
            throw new BackupFailure('restore_verification_failed');
        }

        $descriptor = $package['descriptor'] ?? null;
        $release = $package['release'] ?? null;
        $identity = is_array($descriptor) ? ($descriptor['identity'] ?? null) : null;
        if (! is_array($identity) || ! is_array($release)
            || ($release['release_id'] ?? null) !== ($identity['release_id'] ?? null)
            || ($release['backup_run_uuid'] ?? null) !== ($identity['run_uuid'] ?? null)
            || ($verification['source_release'] ?? null) !== ($identity['release_id'] ?? null)
            || ! is_string($package['package_manifest_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $package['package_manifest_sha256'])) {
            throw new BackupFailure('restore_identity_mismatch');
        }
        $identity = array_intersect_key($identity, array_flip([
            'run_uuid', 'attempt_uuid', 'fence', 'key_id', 'release_id', 'source_database',
            'ciphertext_checksum', 'manifest_checksum', 'schema_checksum', 'size_bytes', 'file_count',
        ]));

        $root = realpath((string) config('backup-restore.restore.root'));
        $workspacePath = $root === false ? false : realpath($root.DIRECTORY_SEPARATOR.$operation);
        if ($root === false || $workspacePath !== $root.DIRECTORY_SEPARATOR.$operation || is_link($workspacePath)) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        app(PrivateFiles::class)->assertPrivate($workspacePath);
        $ownerMarkerPath = $workspacePath.DIRECTORY_SEPARATOR.'owner.json';
        app(PrivateFiles::class)->assertPrivate($ownerMarkerPath);
        $ownerBytes = @file_get_contents($ownerMarkerPath);
        if (! is_string($ownerBytes) || strlen($ownerBytes) > 1024) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        $ownerMarker = $this->decodeJson($ownerBytes);
        $owner = $ownerMarker['owner'] ?? null;
        if (($ownerMarker['operation'] ?? null) !== $operation || ! is_string($owner)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $owner)) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        $workspace = new RecoveryWorkspace(new BackupWorkspace($workspacePath), $operation, $owner);
        $workspace->assertOwned();

        $database = $this->targetDatabaseIdentity($kit, $target, $owner);
        $media = app(RecoveryMediaInventory::class)->inspect($workspacePath);
        if ($media['count'] !== ($verification['files_verified'] ?? null)
            || $media['count'] > (int) config('backup-restore.max_files')
            || $media['total_bytes'] > (int) config('backup-restore.restore.max_bytes')) {
            throw new BackupFailure('restore_verification_failed');
        }
        $composerLock = @hash_file('sha256', base_path('composer.lock'));
        if (! is_string($composerLock)) {
            throw new BackupFailure('restore_identity_mismatch');
        }
        $checklist = $this->checklist($operation, $target);
        $result = [
            'format' => 'fox-hema-replacement-recovery-result-v1',
            'recovery_operation_id' => $operation,
            'signing_key_id' => $keyId,
            'workspace' => [
                'operation_id' => $operation,
                'path_sha256' => hash('sha256', $this->normalizePath($workspacePath)),
                'owner_token_sha256' => hash('sha256', $owner),
            ],
            'backup' => [
                'identity' => $identity,
                'package_manifest_sha256' => $package['package_manifest_sha256'],
            ],
            'target_database' => $database,
            'application_release' => [
                'release_id' => $identity['release_id'],
                'composer_lock_sha256' => $composerLock,
            ],
            'database_verification' => [
                'verified' => true,
                'tables_verified' => $verification['tables_verified'] ?? null,
                'rows_verified' => $verification['rows_verified'] ?? null,
                'row_count_source' => $verification['row_count_source'] ?? null,
                'foreign_keys_verified' => $verification['foreign_keys_verified'] ?? null,
                'generated_rows_verified' => $verification['generated_rows_verified'] ?? null,
                'trusted_triggers_verified' => $verification['trusted_triggers_verified'] ?? null,
                'schema_checksum' => $identity['schema_checksum'] ?? null,
            ],
            'media_verification' => [
                'verified' => true,
                'files_verified' => $media['count'],
                'total_bytes' => $media['total_bytes'],
                'inventory_sha256' => $media['sha256'],
            ],
            'application_acceptance_required' => true,
            'disaster_recovery_ready' => false,
            'checklist_sha256' => hash('sha256', $checklist),
        ];
        $resultBytes = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($resultBytes) > (int) config('backup-restore.max_manifest_bytes')) {
            throw new BackupFailure('restore_limit_exceeded');
        }
        $signature = app(RecoveryResultAuthenticator::class)->sign($resultBytes, $privateKeyPath, $keyId);

        $this->writeAtomically($workspacePath, 'replacement-checklist.txt', $checklist);
        $this->publishAuthenticatedResult($workspacePath, $resultBytes, $signature);

        return [
            'recovery_result' => $workspacePath.DIRECTORY_SEPARATOR.'recovery-result.json',
            'recovery_checklist' => $workspacePath.DIRECTORY_SEPARATOR.'replacement-checklist.txt',
            'recovery_operation_id' => $operation,
            'recovery_result_signing_key_id' => $keyId,
        ];
    }

    /**
     * @param  array<string, mixed>  $kit
     * @return array<string, mixed>
     */
    private function targetDatabaseIdentity(array $kit, string $target, string $owner): array
    {
        $workspacePath = realpath((string) config('backup-restore.restore.root').DIRECTORY_SEPARATOR.$kit['operation']);
        if ($workspacePath === false) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        $workspace = new RecoveryWorkspace(new BackupWorkspace($workspacePath), $kit['operation'], $owner);
        $admin = app(RecoveryDatabase::class)->administrator($kit['database']);
        try {
            app(RecoveryDatabase::class)->assertTarget($target, $workspace);
            $quotedTarget = '`'.$target.'`';
            $marker = $admin->query('SELECT token_hash FROM '.$quotedTarget.'.`__fh_recovery_owner`')->fetchAll(PDO::FETCH_COLUMN);
            if (count($marker) !== 1 || ! is_string($marker[0]) || ! hash_equals(hash('sha256', $owner), $marker[0])) {
                throw new BackupFailure('restore_target_unsafe');
            }
            $server = $admin->query('SELECT @@hostname AS hostname, @@port AS port, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
            if (! is_array($server) || ! is_string($server['hostname'] ?? null)
                || (int) ($server['port'] ?? 0) !== $kit['database']['port'] || ! is_string($server['version'] ?? null)) {
                throw new BackupFailure('restore_target_unsafe');
            }
            $serverIdentity = [
                'host' => $kit['database']['host'],
                'port' => $kit['database']['port'],
                'hostname' => $server['hostname'],
                'version' => $server['version'],
                'database' => $target,
                'owner_token_sha256' => hash('sha256', $owner),
            ];

            return [
                'name' => $target,
                'host' => $kit['database']['host'],
                'port' => $kit['database']['port'],
                'server_version' => $server['version'],
                'server_identity_sha256' => hash('sha256', json_encode($serverIdentity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                'owner_token_sha256' => hash('sha256', $owner),
            ];
        } finally {
            $admin = null;
        }
    }

    private function writeAtomically(string $directory, string $name, string $bytes): void
    {
        $destination = $directory.DIRECTORY_SEPARATOR.$name;
        if (file_exists($destination) || is_link($destination)) {
            throw new BackupFailure('restore_busy');
        }
        $temporary = $directory.DIRECTORY_SEPARATOR.'.'.$name.'.'.bin2hex(random_bytes(12)).'.tmp';
        $stream = null;
        try {
            $stream = app(PrivateFiles::class)->create($temporary);
            PrivateFiles::write($stream, $bytes);
            if (! fflush($stream) || ! fsync($stream)) {
                throw new BackupFailure('private_storage_unavailable');
            }
            fclose($stream);
            $stream = null;
            app(PrivateFiles::class)->assertPrivate($temporary);
            if (file_exists($destination) || is_link($destination) || ! @rename($temporary, $destination)) {
                throw new BackupFailure('private_storage_unavailable');
            }
            app(PrivateFiles::class)->assertPrivate($destination);
            $this->syncDirectory($directory);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (file_exists($temporary) && ! is_link($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function publishAuthenticatedResult(string $directory, string $resultBytes, string $signature): void
    {
        $names = ['recovery-result.json', 'recovery-result.sig', 'recovery-result.ready'];
        foreach ($names as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;
            if (file_exists($path) || is_link($path)) {
                throw new BackupFailure('restore_busy');
            }
        }

        $resultTemporary = $this->writeTemporary($directory, 'recovery-result.json', $resultBytes);
        $signatureTemporary = $this->writeTemporary($directory, 'recovery-result.sig', $signature);
        $readyBytes = json_encode([
            'format' => 'fox-hema-recovery-result-ready-v1',
            'result_sha256' => hash('sha256', $resultBytes),
            'signature_sha256' => hash('sha256', $signature),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $readyTemporary = $this->writeTemporary($directory, 'recovery-result.ready', $readyBytes);
        $published = [];
        try {
            if (! @rename($resultTemporary, $directory.DIRECTORY_SEPARATOR.'recovery-result.json')) {
                throw new BackupFailure('private_storage_unavailable');
            }
            $published[] = $directory.DIRECTORY_SEPARATOR.'recovery-result.json';
            if (! @rename($signatureTemporary, $directory.DIRECTORY_SEPARATOR.'recovery-result.sig')) {
                throw new BackupFailure('private_storage_unavailable');
            }
            $published[] = $directory.DIRECTORY_SEPARATOR.'recovery-result.sig';
            if (! @rename($readyTemporary, $directory.DIRECTORY_SEPARATOR.'recovery-result.ready')) {
                throw new BackupFailure('private_storage_unavailable');
            }
            $published[] = $directory.DIRECTORY_SEPARATOR.'recovery-result.ready';
            foreach ($published as $path) {
                app(PrivateFiles::class)->assertPrivate($path);
            }
            $this->syncDirectory($directory);
        } catch (\Throwable $failure) {
            foreach ($published as $path) {
                if (is_file($path) && ! is_link($path)) {
                    @unlink($path);
                }
            }
            throw $failure;
        } finally {
            foreach ([$resultTemporary, $signatureTemporary, $readyTemporary] as $path) {
                if (is_file($path) && ! is_link($path)) {
                    @unlink($path);
                }
            }
        }
    }

    private function writeTemporary(string $directory, string $name, string $bytes): string
    {
        $path = $directory.DIRECTORY_SEPARATOR.'.'.$name.'.'.bin2hex(random_bytes(12)).'.tmp';
        $stream = null;
        try {
            $stream = app(PrivateFiles::class)->create($path);
            PrivateFiles::write($stream, $bytes);
            if (! fflush($stream) || ! fsync($stream)) {
                throw new BackupFailure('private_storage_unavailable');
            }
            fclose($stream);
            $stream = null;
            app(PrivateFiles::class)->assertPrivate($path);

            return $path;
        } catch (\Throwable $failure) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($path) && ! is_link($path)) {
                @unlink($path);
            }
            throw $failure;
        }
    }

    private function checklist(string $operation, string $target): string
    {
        return implode("\n", [
            'Fox Hema ERP replacement-server recovery checklist',
            'Recovery operation: '.$operation,
            'Verified database: '.$target,
            '',
            'Before enabling application traffic, use the matching release and composer.lock recorded in the authenticated result.',
            '- Configure the exact matching application release and composer.lock.',
            '- Configure application database connection to the verified replacement database.',
            '- Provision application secrets separately; never copy secrets from this checklist.',
            '- Run finalize-replacement.php with separately approved, empty media destinations.',
            '- Review media ownership and permissions for the application service identity.',
            '- Keep the recovered database quarantined until deliberate application configuration.',
            '- Run application acceptance checks for authentication, critical workflows, uploads, and reads.',
            '- Confirm background workers, scheduler, and web traffic remain stopped until approved.',
            '- Declare disaster-recovery readiness only after documented acceptance checks pass.',
            '',
        ]);
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $bytes): array
    {
        try {
            $decoded = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        if (! is_array($decoded)) {
            throw new BackupFailure('restore_cleanup_unverified');
        }

        return $decoded;
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
    }

    private function syncDirectory(string $directory): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        $stream = @fopen($directory, 'r');
        if ($stream === false) {
            throw new BackupFailure('private_storage_unavailable');
        }
        try {
            if (! @fsync($stream)) {
                throw new BackupFailure('private_storage_unavailable');
            }
        } finally {
            fclose($stream);
        }
    }
}
