<?php

namespace App\Modules\BackupRestore\Services;

use App\Modules\BackupRestore\Models\BackupRun;
use Closure;
use Throwable;

class BackupVerifier
{
    public function verify(BackupRun $run, BackupWorkspace $workspace, Closure $tick): void
    {
        $zip = $run->archive_format === 'zip-v1';
        $artifact = $workspace->file($zip ? 'readback.zip' : 'readback.fhbk');
        $plain = $workspace->file('readback.plain');
        try {
            app(BackupTransport::class)->download($run, $artifact, $tick);
            if ($zip) {
                $verified = app(StandardZipBackupArchive::class)->verify($artifact, $tick);
                $manifest = $verified['manifest'];
                $snapshot = $run->destination_snapshot;
                if ($run->encryption_key_id !== null || $verified['manifest_checksum'] !== $run->manifest_checksum
                    || count($manifest['files']) !== (int) $run->file_count
                    || ($manifest['run_uuid'] ?? null) !== $run->uuid
                    || ($manifest['attempt_uuid'] ?? null) !== ($snapshot['attempt_uuid'] ?? null)
                    || ($manifest['fence'] ?? null) !== ($snapshot['fence'] ?? null)
                    || ($manifest['release_id'] ?? null) !== $run->application_version
                    || ($manifest['application_release'] ?? null) !== $run->application_version
                    || ($manifest['format'] ?? null) !== 'fox-hema-backup'
                    || ($manifest['schema_checksum'] ?? null) !== $run->schema_checksum
                    || ($manifest['database']['schema_checksum'] ?? null) !== $run->schema_checksum
                    || ($manifest['database']['database'] ?? null) !== ($snapshot['database_name'] ?? null)
                    || ($manifest['composer_lock_checksum'] ?? null) !== hash_file('sha256', base_path('composer.lock'))) {
                    throw new BackupFailure('checksum_mismatch');
                }

                return;
            }

            $header = app(BackupEncryption::class)->decrypt($artifact, $plain, $tick);
            $verified = app(BackupArchive::class)->verify($plain, $tick);
            $manifest = $verified['manifest'];
            $snapshot = $run->destination_snapshot;
            if (($header['run_uuid'] ?? null) !== $run->uuid || ($manifest['run_uuid'] ?? null) !== $run->uuid
                || ($header['attempt_uuid'] ?? null) !== ($snapshot['attempt_uuid'] ?? null) || $manifest['attempt_uuid'] !== $header['attempt_uuid']
                || ($header['fence'] ?? null) !== ($snapshot['fence'] ?? null) || $manifest['fence'] !== $header['fence']
                || $header['key_id'] !== $run->encryption_key_id || ($header['manifest_checksum'] ?? null) !== $run->manifest_checksum
                || $verified['manifest_checksum'] !== $run->manifest_checksum || count($manifest['files']) !== (int) $run->file_count
                || $manifest['database']['schema_checksum'] !== $run->schema_checksum
                || ($manifest['database']['database'] ?? null) !== ($snapshot['database_name'] ?? null)) {
                throw new BackupFailure('checksum_mismatch');
            }
        } catch (Throwable $failure) {
            throw BackupFailure::sanitized($failure, 'archive_invalid');
        } finally {
            foreach ([$artifact, $plain] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
