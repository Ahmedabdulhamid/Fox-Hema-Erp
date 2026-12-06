<?php

namespace App\Modules\BackupRestore\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\BackupRestore\Models\BackupRun;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BackupDownload
{
    public function response(User $actor, string $uuid): StreamedResponse
    {
        [$run, $stream] = $this->verifiedArtifact($actor, $uuid);
        $zip = $run->archive_format === 'zip-v1';
        $filename = $zip
            ? 'fox-hema-backup-'.($run->captured_at?->utc()->format('Ymd-His') ?? $run->uuid).'.zip'
            : 'fox-hema-backup-'.$run->uuid.'.fhbk';

        return response()->streamDownload(static function () use ($stream): void {
            $previous = ignore_user_abort(true);
            try {
                while (! feof($stream) && ! connection_aborted()) {
                    $bytes = fread($stream, 1024 * 1024);
                    if ($bytes === false) {
                        throw new BackupFailure('readback_failed');
                    }
                    echo $bytes;
                }
            } finally {
                fclose($stream);
                ignore_user_abort((bool) $previous);
            }
        }, $filename, [
            'Content-Type' => $zip ? 'application/zip' : 'application/octet-stream',
            'Content-Length' => (string) $run->size_bytes,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{BackupRun, resource} */
    public function verifiedArtifact(User $actor, string $uuid): array
    {
        app(BackupAccess::class)->authorize($actor, BackupPermissions::DOWNLOAD);
        $run = BackupRun::query()->where('uuid', $uuid)->firstOrFail();
        $this->assertAvailable($run);
        $identity = $run->getRawOriginal();
        $stream = null;
        try {
            $stream = app(PrivateFiles::class)->temporaryStream();
            app(BackupTransport::class)->downloadToStream($run, $stream, static function (): void {});
            fflush($stream);
            if ($run->archive_format === 'zip-v1') {
                $path = stream_get_meta_data($stream)['uri'];
                $verified = app(StandardZipBackupArchive::class)->verify($path, static function (): void {});
                $manifest = $verified['manifest'];
                abort_unless($verified['manifest_checksum'] === $run->manifest_checksum
                    && $verified['file_count'] === (int) $run->file_count
                    && ($manifest['run_uuid'] ?? null) === $run->uuid
                    && ($manifest['attempt_uuid'] ?? null) === ($run->destination_snapshot['attempt_uuid'] ?? null)
                    && ($manifest['fence'] ?? null) === ($run->destination_snapshot['fence'] ?? null)
                    && ($manifest['release_id'] ?? null) === $run->application_version
                    && ($manifest['application_release'] ?? null) === $run->application_version
                    && ($manifest['schema_checksum'] ?? null) === $run->schema_checksum
                    && ($manifest['database']['schema_checksum'] ?? null) === $run->schema_checksum
                    && ($manifest['database']['database'] ?? null) === ($run->destination_snapshot['database_name'] ?? null)
                    && ($manifest['composer_lock_checksum'] ?? null) === hash_file('sha256', base_path('composer.lock')), 409, __('backup_restore.download_failed'));
            } else {
                rewind($stream);
                abort_unless(BackupArchive::readExact($stream, 6) === "FHBK1\n", 409, __('backup_restore.download_failed'));
                $length = unpack('Nsize', BackupArchive::readExact($stream, 4))['size'];
                abort_unless($length >= 2 && $length <= 4096, 409, __('backup_restore.download_failed'));
                $header = json_decode(BackupArchive::readExact($stream, $length), true, 16, JSON_THROW_ON_ERROR);
                abort_unless(is_array($header) && ($header['run_uuid'] ?? null) === $run->uuid
                    && ($header['attempt_uuid'] ?? null) === $run->destination_snapshot['attempt_uuid']
                    && ($header['fence'] ?? null) === ($run->destination_snapshot['fence'] ?? null)
                    && ($header['key_id'] ?? null) === $run->encryption_key_id, 409, __('backup_restore.download_failed'));
            }
            rewind($stream);
            $current = $run->fresh();
            abort_unless($current !== null, 409, __('backup_restore.download_unavailable'));
            $this->assertAvailable($current);
            abort_unless($current->getRawOriginal() === $identity, 409, __('backup_restore.download_unavailable'));
            app(BackupAccess::class)->authorize($actor, BackupPermissions::DOWNLOAD);

            return [$run, $stream];
        } catch (Throwable $failure) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($failure instanceof BackupFailure || $failure instanceof \JsonException) {
                abort(409, __('backup_restore.download_failed'));
            }
            throw $failure;
        }
    }

    private function assertAvailable(BackupRun $run): void
    {
        $zip = $run->archive_format === 'zip-v1';
        abort_unless($run->status === 'available'
            && in_array($run->verification_status, ['checksum_verified', 'restore_verified'], true)
            && $run->verified_at !== null && $run->completed_at !== null
            && in_array($run->archive_format, ['fhbk-v1/fhar-v1', 'zip-v1'], true)
            && ($zip
                ? $run->encryption_key_id === null
                : is_string($run->encryption_key_id) && $run->encryption_key_id !== '')
            && preg_match('/\A[a-f0-9]{64}\z/D', $run->manifest_checksum ?? '')
            && preg_match('/\A[a-f0-9]{64}\z/D', $run->ciphertext_checksum ?? '')
            && $run->size_bytes > 0, 409, __('backup_restore.download_unavailable'));
        $snapshot = $run->destination_snapshot;
        $attempt = $snapshot['attempt_uuid'] ?? null;
        $destination = $run->destination()->firstOrFail();
        $extension = $zip ? 'zip' : 'fhbk';
        abort_unless(is_string($attempt) && Str::isUuid($attempt)
            && $run->object_key === 'runs/'.$run->uuid.'/attempt-'.$attempt.'.'.$extension
            && $destination->status === 'active'
            && ($snapshot['configuration_version'] ?? null) === $destination->configuration_version,
            409, __('backup_restore.download_unavailable'));
        foreach (['endpoint', 'bucket', 'prefix'] as $field) {
            abort_unless(($snapshot[$field] ?? null) === $destination->{$field}, 409, __('backup_restore.download_unavailable'));
        }
    }
}
