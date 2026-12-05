<?php

namespace App\Modules\BackupRestore\Services;

use PDO;
use Throwable;

final class ReplacementRecoveryInstaller
{
    /**
     * @param  array<string, mixed>  $kit
     * @return array<string, mixed>
     */
    public function finalize(
        #[\SensitiveParameter] array $kit,
        string $trustedPublicKeyPath,
        string $trustedKeyId,
        string $publicDestination,
        string $privateDestination,
    ): array {
        app(RecoveryResultAuthenticator::class)->assertKeyId($trustedKeyId);
        $operation = $kit['operation'] ?? null;
        $target = $kit['target'] ?? null;
        if (! is_string($operation) || ! preg_match('/\A[a-f0-9]{32}\z/D', $operation)
            || $target !== 'fh_recovery_'.$operation || ! is_array($kit['database'] ?? null)) {
            throw new BackupFailure('restore_identity_mismatch');
        }

        RecoveryWorkspace::assertSafeRoot();
        $workspacePath = $this->workspacePath($operation);
        $workspace = $this->verifyAuthenticatedResult($kit, $workspacePath, $trustedPublicKeyPath, $trustedKeyId);
        [$publicDestination, $privateDestination] = $this->assertSafeDestinations(
            $publicDestination,
            $privateDestination,
            $workspacePath,
            $kit,
            $trustedPublicKeyPath,
        );

        $lockPath = $workspacePath.DIRECTORY_SEPARATOR.'replacement-finalization.lock';
        if (! file_exists($lockPath) && ! is_link($lockPath)) {
            fclose(app(PrivateFiles::class)->create($lockPath));
        }
        app(PrivateFiles::class)->assertPrivate($lockPath);
        $lock = @fopen($lockPath, 'r+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new BackupFailure('restore_busy');
        }

        $destinationLocks = [];
        try {
            $destinationLocks = $this->acquireDestinationLocks($publicDestination, $privateDestination);
            $this->assertEmptyDirectory($publicDestination);
            $this->assertEmptyDirectory($privateDestination);
            $this->verifyWorkspaceOwnerAndDatabase($kit, $workspacePath, $workspace);
            $expectedMedia = $workspace['media_verification'];
            $inventory = app(RecoveryMediaInventory::class)->inspect($workspacePath);
            $this->assertInventoryMatches($inventory, $expectedMedia);

            try {
                return $this->installMedia($publicDestination, $privateDestination, $workspacePath, $operation, $expectedMedia);
            } catch (ReplacementFinalizationFailure $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw new ReplacementFinalizationFailure(
                    $failure instanceof BackupFailure ? $failure->getMessage() : 'restore_failed',
                    'finalization_interrupted',
                );
            }
        } finally {
            foreach (array_reverse($destinationLocks) as $destinationLock) {
                flock($destinationLock, LOCK_UN);
                fclose($destinationLock);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param  array<string, mixed>  $kit
     * @return array<string, mixed>
     */
    private function verifyAuthenticatedResult(array $kit, string $workspacePath, string $publicKeyPath, string $keyId): array
    {
        $resultPath = $workspacePath.DIRECTORY_SEPARATOR.'recovery-result.json';
        $signaturePath = $workspacePath.DIRECTORY_SEPARATOR.'recovery-result.sig';
        $readyPath = $workspacePath.DIRECTORY_SEPARATOR.'recovery-result.ready';
        foreach ([$resultPath, $signaturePath, $readyPath] as $path) {
            app(PrivateFiles::class)->assertPrivate($path);
        }
        $readyBytes = @file_get_contents($readyPath);
        if (! is_string($readyBytes)) {
            throw new BackupFailure('authentication_failed');
        }
        $ready = $this->decodeJson($readyBytes);
        $resultSize = @filesize($resultPath);
        $signatureSize = @filesize($signaturePath);
        if (! is_int($resultSize) || ! is_int($signatureSize)
            || $resultSize > (int) config('backup-restore.max_manifest_bytes')
            || $signatureSize !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new BackupFailure('restore_limit_exceeded');
        }
        $resultBytes = @file_get_contents($resultPath);
        $signature = @file_get_contents($signaturePath);
        if (! is_string($resultBytes) || ! is_string($signature)) {
            throw new BackupFailure('authentication_failed');
        }
        if (($ready['format'] ?? null) !== 'fox-hema-recovery-result-ready-v1'
            || ($ready['result_sha256'] ?? null) !== hash('sha256', $resultBytes)
            || ($ready['signature_sha256'] ?? null) !== hash('sha256', $signature)) {
            throw new BackupFailure('authentication_failed');
        }
        app(RecoveryResultAuthenticator::class)->verify($resultBytes, $signature, $publicKeyPath);
        $result = $this->decodeJson($resultBytes);

        $operation = $kit['operation'];
        $target = $kit['target'];
        $backup = $result['backup'] ?? null;
        $identity = is_array($backup) ? ($backup['identity'] ?? null) : null;
        $database = $result['target_database'] ?? null;
        $release = $result['application_release'] ?? null;
        $media = $result['media_verification'] ?? null;
        $databaseFindings = $result['database_verification'] ?? null;
        $identityHashesValid = is_array($identity)
            && is_string($identity['run_uuid'] ?? null)
            && preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D', $identity['run_uuid']) === 1;
        foreach (['ciphertext_checksum', 'manifest_checksum', 'schema_checksum'] as $field) {
            $identityHashesValid = $identityHashesValid
                && is_string($identity[$field] ?? null)
                && preg_match('/\A[a-f0-9]{64}\z/D', $identity[$field]) === 1;
        }
        $identityHashesValid = $identityHashesValid
            && is_int($identity['fence'] ?? null) && $identity['fence'] > 0
            && is_int($identity['size_bytes'] ?? null) && $identity['size_bytes'] > 0
            && is_int($identity['file_count'] ?? null) && $identity['file_count'] > 0
            && is_string($identity['key_id'] ?? null)
            && is_string($identity['release_id'] ?? null)
            && is_string($identity['source_database'] ?? null);
        if (($result['format'] ?? null) !== 'fox-hema-replacement-recovery-result-v1'
            || ($result['recovery_operation_id'] ?? null) !== $operation
            || ($result['signing_key_id'] ?? null) !== $keyId
            || ($result['application_acceptance_required'] ?? null) !== true
            || ($result['disaster_recovery_ready'] ?? null) !== false
            || ! is_array($backup) || ! is_array($identity) || ! is_array($database) || ! is_array($release)
            || ! is_array($media) || ! is_array($databaseFindings)
            || ! $identityHashesValid
            || ($database['name'] ?? null) !== $target
            || ($database['host'] ?? null) !== ($kit['database']['host'] ?? null)
            || ($database['port'] ?? null) !== ($kit['database']['port'] ?? null)
            || ($release['release_id'] ?? null) !== ($kit['release_id'] ?? null)
            || ($identity['release_id'] ?? null) !== ($release['release_id'] ?? null)
            || ($databaseFindings['verified'] ?? null) !== true
            || ($media['verified'] ?? null) !== true
            || ($databaseFindings['schema_checksum'] ?? null) !== ($identity['schema_checksum'] ?? null)
            || ! is_int($databaseFindings['tables_verified'] ?? null) || $databaseFindings['tables_verified'] < 1
            || ! is_int($databaseFindings['rows_verified'] ?? null) || $databaseFindings['rows_verified'] < 0
            || ! is_int($databaseFindings['foreign_keys_verified'] ?? null) || $databaseFindings['foreign_keys_verified'] < 0
            || ! is_int($databaseFindings['generated_rows_verified'] ?? null) || $databaseFindings['generated_rows_verified'] < 0
            || ! is_int($databaseFindings['trusted_triggers_verified'] ?? null) || $databaseFindings['trusted_triggers_verified'] < 0
            || ! is_string($result['checklist_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $result['checklist_sha256'])
            || ! is_string($backup['package_manifest_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $backup['package_manifest_sha256'])
            || ! is_string($database['server_identity_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $database['server_identity_sha256'])
            || ! is_string($media['inventory_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $media['inventory_sha256'])
            || ! is_string($release['composer_lock_sha256'] ?? null)
            || ! hash_equals($release['composer_lock_sha256'], (string) @hash_file('sha256', base_path('composer.lock')))) {
            throw new BackupFailure('authentication_failed');
        }
        $checklistPath = $workspacePath.DIRECTORY_SEPARATOR.'replacement-checklist.txt';
        app(PrivateFiles::class)->assertPrivate($checklistPath);
        $checklistHash = @hash_file('sha256', $checklistPath);
        if (! is_string($checklistHash) || ! hash_equals($result['checklist_sha256'], $checklistHash)) {
            throw new BackupFailure('authentication_failed');
        }

        $workspaceMarker = $result['workspace'] ?? null;
        if (! is_array($workspaceMarker)
            || ($workspaceMarker['operation_id'] ?? null) !== $operation
            || ($workspaceMarker['path_sha256'] ?? null) !== hash('sha256', $this->normalizePath($workspacePath))
            || ! is_string($workspaceMarker['owner_token_sha256'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $workspaceMarker['owner_token_sha256'])
            || ! is_int($media['files_verified'] ?? null) || $media['files_verified'] < 0
            || ! is_int($media['total_bytes'] ?? null) || $media['total_bytes'] < 0) {
            throw new BackupFailure('restore_cleanup_unverified');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $kit
     * @param  array<string, mixed>  $result
     */
    private function verifyWorkspaceOwnerAndDatabase(array $kit, string $workspacePath, array $result): void
    {
        $operation = $kit['operation'];
        $ownerPath = $workspacePath.DIRECTORY_SEPARATOR.'owner.json';
        app(PrivateFiles::class)->assertPrivate($ownerPath);
        $bytes = @file_get_contents($ownerPath);
        if (! is_string($bytes) || strlen($bytes) > 1024) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        $ownerMarker = $this->decodeJson($bytes);
        $owner = $ownerMarker['owner'] ?? null;
        $ownerHash = $result['workspace']['owner_token_sha256'];
        if (($ownerMarker['operation'] ?? null) !== $operation || ! is_string($owner)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $owner)
            || ! hash_equals($ownerHash, hash('sha256', $owner))) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        $workspace = new RecoveryWorkspace(new BackupWorkspace($workspacePath), $operation, $owner);
        $workspace->assertOwned();

        $target = $kit['target'];
        $admin = app(RecoveryDatabase::class)->administrator($kit['database']);
        try {
            app(RecoveryDatabase::class)->assertTarget($target, $workspace);
            $marker = $admin->query('SELECT token_hash FROM `'.$target.'`.`__fh_recovery_owner`')->fetchAll(PDO::FETCH_COLUMN);
            if (count($marker) !== 1 || ! is_string($marker[0]) || ! hash_equals($ownerHash, $marker[0])) {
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
                'owner_token_sha256' => $ownerHash,
            ];
            $expectedDatabase = $result['target_database'];
            if (($expectedDatabase['server_version'] ?? null) !== $server['version']
                || ($expectedDatabase['owner_token_sha256'] ?? null) !== $ownerHash
                || ($expectedDatabase['server_identity_sha256'] ?? null)
                    !== hash('sha256', json_encode($serverIdentity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))) {
                throw new BackupFailure('restore_target_unsafe');
            }
        } finally {
            $admin = null;
        }
    }

    /**
     * @param  array<string, mixed>  $kit
     * @return array{string, string}
     */
    private function assertSafeDestinations(string $publicPath, string $privatePath, string $workspacePath, array $kit, string $publicKeyPath): array
    {
        $public = $this->absoluteDirectory($publicPath);
        $private = $this->absoluteDirectory($privatePath);
        $publicParent = $this->trustedDestinationParent(config('backup-restore.replacement_media.public_parent'));
        $privateParent = $this->trustedDestinationParent(config('backup-restore.replacement_media.private_parent'));
        if (dirname($public) !== $publicParent || dirname($private) !== $privateParent) {
            throw new BackupFailure('unsafe_path');
        }
        if ($this->overlaps($public, $private)) {
            throw new BackupFailure('unsafe_path');
        }
        $protected = [
            $workspacePath,
            (string) config('backup-restore.restore.root'),
            (string) config('backup-restore.workspace_root'),
            dirname($publicKeyPath),
        ];
        foreach (config('backup-restore.key_files', []) as $path) {
            if (is_string($path) && $path !== '') {
                $protected[] = dirname($path);
            }
        }
        $packagePrivateKeyPath = config('backup-restore.package_signing.private_key_file');
        if (is_string($packagePrivateKeyPath) && $packagePrivateKeyPath !== '') {
            $protected[] = dirname($packagePrivateKeyPath);
        }
        foreach ([$kit['key_file'] ?? null] as $path) {
            if (is_string($path) && $path !== '') {
                $protected[] = dirname($path);
            }
        }
        foreach ($protected as $path) {
            if ($path === '') {
                continue;
            }
            $candidate = realpath($path);
            if ($candidate !== false && ($this->overlaps($public, $candidate) || $this->overlaps($private, $candidate))) {
                throw new BackupFailure('unsafe_path');
            }
        }
        $this->assertEmptyDirectory($public);
        $this->assertEmptyDirectory($private);

        return [$public, $private];
    }

    private function absoluteDirectory(string $path): string
    {
        if (! $this->isAbsolutePath($path)) {
            throw new BackupFailure('unsafe_path');
        }
        for ($probe = $path; dirname($probe) !== $probe; $probe = dirname($probe)) {
            if (is_link($probe)) {
                throw new BackupFailure('unsafe_path');
            }
        }
        $real = realpath($path);
        if ($real === false || ! is_dir($real) || is_link($path)) {
            throw new BackupFailure('unsafe_path');
        }

        return $real;
    }

    private function trustedDestinationParent(mixed $path): string
    {
        if (! is_string($path) || $path === '' || ! $this->isAbsolutePath($path)) {
            throw new BackupFailure('unsafe_path');
        }
        for ($probe = $path; dirname($probe) !== $probe; $probe = dirname($probe)) {
            if (is_link($probe)) {
                throw new BackupFailure('unsafe_path');
            }
        }
        $real = realpath($path);
        if ($real === false || ! is_dir($real) || is_link($path)) {
            throw new BackupFailure('unsafe_path');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $metadata = @lstat($real);
            if (! is_array($metadata) || (($metadata['mode'] & 0170000) !== 0040000)
                || (($metadata['mode'] & 0022) !== 0) || ! is_writable($real)) {
                throw new BackupFailure('unsafe_path');
            }
        }

        return $real;
    }

    private function assertEmptyDirectory(string $path): void
    {
        if (is_link($path) || ! is_dir($path)) {
            throw new BackupFailure('unsafe_path');
        }
        foreach (new \DirectoryIterator($path) as $entry) {
            if (! $entry->isDot()) {
                throw new BackupFailure('restore_target_unsafe');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $expectedMedia
     * @return array<string, mixed>
     */
    private function installMedia(string $publicDestination, string $privateDestination, string $workspacePath, string $operation, array $expectedMedia): array
    {
        $sourceRoots = [
            'public' => $workspacePath.DIRECTORY_SEPARATOR.'recovered'.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR.'public',
            'private' => $workspacePath.DIRECTORY_SEPARATOR.'recovered'.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR.'private',
        ];
        $destinations = ['public' => $publicDestination, 'private' => $privateDestination];
        $stages = [];
        $rollbacks = [];
        foreach (['public', 'private'] as $disk) {
            $parent = dirname($destinations[$disk]);
            $stages[$disk] = $parent.DIRECTORY_SEPARATOR.'.'.basename($destinations[$disk]).'.fh-recovery-stage-'.$operation.'-'.bin2hex(random_bytes(6));
            $rollbacks[$disk] = $parent.DIRECTORY_SEPARATOR.'.'.basename($destinations[$disk]).'.fh-empty-rollback-'.$operation.'-'.bin2hex(random_bytes(6));
            if (file_exists($stages[$disk]) || is_link($stages[$disk]) || file_exists($rollbacks[$disk]) || is_link($rollbacks[$disk])) {
                throw new BackupFailure('restore_busy');
            }
        }
        $this->recordFinalizationState($workspacePath, 'staging_started', [
            'operation' => $operation,
            'public_destination' => $publicDestination,
            'private_destination' => $privateDestination,
            'public_stage' => $stages['public'],
            'private_stage' => $stages['private'],
            'public_rollback' => $rollbacks['public'],
            'private_rollback' => $rollbacks['private'],
        ]);
        foreach (['public', 'private'] as $disk) {
            app(PrivateFiles::class)->directory($stages[$disk]);
        }
        $inventory = app(RecoveryMediaInventory::class)->inspect($workspacePath);
        $this->assertInventoryMatches($inventory, $expectedMedia);
        $entries = $inventory['files'];
        foreach ($entries as $entry) {
            [$disk, $relative] = explode('/', $entry['path'], 2);
            $this->copyVerifiedFile($sourceRoots[$disk].DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative),
                $stages[$disk], $relative, $entry);
        }
        $staged = app(RecoveryMediaInventory::class)->inspectDirectories($stages);
        $this->assertInventoryMatches($staged, $expectedMedia);
        $this->assertMediaAccessible($stages);
        $this->recordFinalizationState($workspacePath, 'staging_verified', ['inventory_sha256' => $staged['sha256']]);

        $moved = [];
        try {
            foreach (['public', 'private'] as $disk) {
                $this->assertEmptyDirectory($destinations[$disk]);
                if (! @rename($destinations[$disk], $rollbacks[$disk])) {
                    throw new BackupFailure('private_storage_unavailable');
                }
                $moved[$disk] = true;
                $this->recordFinalizationState($workspacePath, $disk.'_destination_moved_aside');
                if (! @rename($stages[$disk], $destinations[$disk])) {
                    throw new BackupFailure('private_storage_unavailable');
                }
                $moved[$disk] = 'installed';
                $this->recordFinalizationState($workspacePath, $disk.'_media_installed');
            }
            $installed = app(RecoveryMediaInventory::class)->inspectDirectories($destinations);
            $this->assertInventoryMatches($installed, $expectedMedia);
            $this->assertMediaAccessible($destinations);
            $this->recordFinalizationState($workspacePath, 'installed_and_verified', ['inventory_sha256' => $installed['sha256']]);
        } catch (Throwable $failure) {
            $journalFailed = false;
            try {
                $this->recordFinalizationState($workspacePath, 'rollback_started');
            } catch (Throwable) {
                $journalFailed = true;
            }
            $rollbackFailed = false;
            foreach (array_reverse(['public', 'private']) as $disk) {
                if (($moved[$disk] ?? false) === 'installed' && is_dir($destinations[$disk]) && ! is_link($destinations[$disk])) {
                    if (! @rename($destinations[$disk], $stages[$disk])) {
                        $rollbackFailed = true;
                    }
                }
                if (($moved[$disk] ?? false) !== false && file_exists($rollbacks[$disk]) && ! file_exists($destinations[$disk])) {
                    if (! @rename($rollbacks[$disk], $destinations[$disk])) {
                        $rollbackFailed = true;
                    }
                }
            }
            try {
                $this->recordFinalizationState($workspacePath, $rollbackFailed ? 'rollback_incomplete' : 'rollback_completed');
            } catch (Throwable) {
                $journalFailed = true;
            }
            if ($rollbackFailed) {
                throw new ReplacementFinalizationFailure(
                    $failure instanceof BackupFailure ? $failure->getMessage() : 'restore_failed',
                    'rollback_incomplete',
                );
            }
            if ($journalFailed) {
                throw new ReplacementFinalizationFailure(
                    $failure instanceof BackupFailure ? $failure->getMessage() : 'restore_failed',
                    'state_journal_unavailable',
                );
            }
            throw $failure;
        }

        $emptyRollbackDirectories = [];
        foreach ($rollbacks as $path) {
            if (is_dir($path) && ! is_link($path) && ! @rmdir($path)) {
                $emptyRollbackDirectories[] = $path;
            }
        }
        try {
            $this->recordFinalizationState($workspacePath, 'complete', [
                'inventory_sha256' => $expectedMedia['inventory_sha256'],
                'rollback_directories_retained' => count($emptyRollbackDirectories),
            ]);
        } catch (Throwable) {
            throw new ReplacementFinalizationFailure('media_installed_and_verified', 'state_journal_unavailable');
        }

        return [
            'recovery_operation_id' => $operation,
            'public_media_destination' => $publicDestination,
            'private_media_destination' => $privateDestination,
            'installed_files' => $expectedMedia['files_verified'],
            'installed_bytes' => $expectedMedia['total_bytes'],
            'media_accessible_for_recovery_identity' => true,
            'recovery_checklist' => $workspacePath.DIRECTORY_SEPARATOR.'replacement-checklist.txt',
            'empty_rollback_directories' => $emptyRollbackDirectories,
            'application_acceptance_required' => true,
            'disaster_recovery_ready' => false,
        ];
    }

    /**
     * @param  array{path: string, size: int, sha256: string}  $expected
     */
    private function copyVerifiedFile(string $source, string $stageRoot, string $relative, array $expected): void
    {
        $sourceStat = @lstat($source);
        if (! is_array($sourceStat) || (($sourceStat['mode'] & 0170000) !== 0100000) || is_link($source)) {
            throw new BackupFailure('unsafe_path');
        }
        $input = @fopen($source, 'rb');
        if ($input === false) {
            throw new BackupFailure('private_storage_unavailable');
        }
        $output = null;
        try {
            $openedStat = fstat($input);
            if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
                || ($openedStat['size'] ?? null) !== $expected['size']
                || (($sourceStat['dev'] ?? null) !== null && ($openedStat['dev'] ?? null) !== $sourceStat['dev'])
                || (($sourceStat['ino'] ?? null) !== null && ($openedStat['ino'] ?? null) !== $sourceStat['ino'])) {
                throw new BackupFailure('checksum_mismatch');
            }
            $target = $stageRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $this->makeStageParent($stageRoot, dirname($target));
            $output = app(PrivateFiles::class)->create($target);
            $hash = hash_init('sha256');
            $copied = 0;
            while (! feof($input)) {
                $chunk = fread($input, 1024 * 1024);
                if ($chunk === false || ($chunk === '' && ! feof($input))) {
                    throw new BackupFailure('private_storage_unavailable');
                }
                if ($chunk === '') {
                    break;
                }
                $copied += strlen($chunk);
                if ($copied > $expected['size']) {
                    throw new BackupFailure('checksum_mismatch');
                }
                hash_update($hash, $chunk);
                PrivateFiles::write($output, $chunk);
            }
            if ($copied !== $expected['size'] || ! hash_equals($expected['sha256'], hash_final($hash))
                || ! fflush($output) || ! fsync($output)) {
                throw new BackupFailure('checksum_mismatch');
            }
            fclose($output);
            $output = null;
            app(PrivateFiles::class)->assertPrivate($target);
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    private function makeStageParent(string $stageRoot, string $parent): void
    {
        $root = realpath($stageRoot);
        if ($root === false) {
            throw new BackupFailure('unsafe_path');
        }
        $missing = [];
        for ($probe = $parent; ! file_exists($probe); $probe = dirname($probe)) {
            $missing[] = $probe;
            if (dirname($probe) === $probe) {
                throw new BackupFailure('unsafe_path');
            }
        }
        $resolved = realpath($parent);
        if ($resolved !== false && $resolved !== $root && ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)) {
            throw new BackupFailure('unsafe_path');
        }
        foreach (array_reverse($missing) as $directory) {
            if (! @mkdir($directory, 0700) || is_link($directory)) {
                throw new BackupFailure('private_storage_unavailable');
            }
            app(PrivateFiles::class)->directory($directory);
        }
        for ($probe = $parent; $probe !== $root; $probe = dirname($probe)) {
            if (is_link($probe) || dirname($probe) === $probe) {
                throw new BackupFailure('unsafe_path');
            }
        }
        $resolvedParent = realpath($parent);
        if ($resolvedParent !== $root && ($resolvedParent === false || ! str_starts_with($resolvedParent, $root.DIRECTORY_SEPARATOR))) {
            throw new BackupFailure('unsafe_path');
        }
    }

    /** @param array{public: string, private: string} $roots */
    private function assertMediaAccessible(array $roots): void
    {
        foreach (['public', 'private'] as $disk) {
            $root = $roots[$disk];
            if (! is_dir($root) || ! is_readable($root) || (PHP_OS_FAMILY !== 'Windows' && ! is_executable($root))) {
                throw new BackupFailure('private_storage_unavailable');
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
                if ($entry->isLink() || ($entry->isFile() && ! $entry->isReadable())
                    || ($entry->isDir() && (! $entry->isReadable() || (PHP_OS_FAMILY !== 'Windows' && ! $entry->isExecutable())))) {
                    throw new BackupFailure('private_storage_unavailable');
                }
            }
        }
    }

    /** @param array<string, bool|int|string> $facts */
    private function recordFinalizationState(string $workspacePath, string $stage, array $facts = []): void
    {
        $path = $workspacePath.DIRECTORY_SEPARATOR.'replacement-finalization.jsonl';
        if (! file_exists($path) && ! is_link($path)) {
            fclose(app(PrivateFiles::class)->create($path));
        }
        app(PrivateFiles::class)->assertPrivate($path);
        $stream = @fopen($path, 'ab');
        if ($stream === false) {
            throw new BackupFailure('private_storage_unavailable');
        }
        try {
            PrivateFiles::write($stream, json_encode([
                'stage' => $stage,
                'time' => gmdate(DATE_ATOM),
                'facts' => $facts,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
            if (! fflush($stream) || ! fsync($stream)) {
                throw new BackupFailure('private_storage_unavailable');
            }
        } finally {
            fclose($stream);
        }
    }

    /** @return list<resource> */
    private function acquireDestinationLocks(string $publicDestination, string $privateDestination): array
    {
        $locks = [];
        $destinations = [$publicDestination, $privateDestination];
        sort($destinations, SORT_STRING);
        try {
            foreach ($destinations as $destination) {
                $lockPath = dirname($destination).DIRECTORY_SEPARATOR.'.fh-recovery-finalize-'.hash('sha256', $this->normalizePath($destination)).'.lock';
                if (! file_exists($lockPath) && ! is_link($lockPath)) {
                    fclose(app(PrivateFiles::class)->create($lockPath));
                }
                app(PrivateFiles::class)->assertPrivate($lockPath);
                $lock = @fopen($lockPath, 'r+b');
                if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
                    if (is_resource($lock)) {
                        fclose($lock);
                    }
                    throw new BackupFailure('restore_busy');
                }
                $locks[] = $lock;
            }

            return $locks;
        } catch (Throwable $failure) {
            foreach (array_reverse($locks) as $lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            throw $failure;
        }
    }

    /** @param array<string, mixed> $actual
     * @param  array<string, mixed>  $expected
     */
    private function assertInventoryMatches(array $actual, array $expected): void
    {
        if (($actual['count'] ?? null) !== ($expected['files_verified'] ?? null)
            || ($actual['total_bytes'] ?? null) !== ($expected['total_bytes'] ?? null)
            || ! is_string($expected['inventory_sha256'] ?? null)
            || ! hash_equals($expected['inventory_sha256'], $actual['sha256'] ?? '')) {
            throw new BackupFailure('checksum_mismatch');
        }
    }

    private function workspacePath(string $operation): string
    {
        $root = realpath((string) config('backup-restore.restore.root'));
        if ($root === false || is_link($root)) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        $workspace = realpath($root.DIRECTORY_SEPARATOR.$operation);
        if ($workspace !== $root.DIRECTORY_SEPARATOR.$operation || is_link($workspace)) {
            throw new BackupFailure('restore_cleanup_unverified');
        }
        app(PrivateFiles::class)->assertPrivate($workspace);

        return $workspace;
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $bytes): array
    {
        try {
            $result = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BackupFailure('authentication_failed');
        }
        if (! is_array($result)) {
            throw new BackupFailure('authentication_failed');
        }

        return $result;
    }

    private function overlaps(string $left, string $right): bool
    {
        $left = $this->normalizePath($left);
        $right = $this->normalizePath($right);

        return $left === $right || str_starts_with($left.'/', $right.'/') || str_starts_with($right.'/', $left.'/');
    }

    private function normalizePath(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
    }

    private function isAbsolutePath(string $path): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return str_starts_with($path, '/');
        }

        return preg_match('/\A[A-Za-z]:[\\\\\/]/D', $path) === 1
            || str_starts_with($path, '\\\\')
            || str_starts_with($path, '//');
    }
}
