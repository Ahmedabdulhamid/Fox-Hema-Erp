<?php

namespace App\Modules\BackupRestore\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\BackupRestore\Models\BackupRun;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class RecoveryPackageDownload
{
    public function response(User $actor, string $uuid): StreamedResponse
    {
        app(BackupAccess::class)->authorize($actor, BackupPermissions::DOWNLOAD);
        if (! app(RecoveryPackageSigning::class)->isConfigured()) {
            abort(503, __('backup_restore.recovery_package_disabled'));
        }

        $artifactStream = null;
        $packageStream = null;
        try {
            [$run, $artifactStream] = app(BackupDownload::class)->verifiedArtifact($actor, $uuid);
            $packageStream = app(PrivateFiles::class)->temporaryStream();
            $this->writePackage($run, $artifactStream, $packageStream);
            $size = fstat($packageStream)['size'];
            rewind($packageStream);

            return response()->streamDownload(static function () use ($artifactStream, $packageStream): void {
                $previous = ignore_user_abort(true);
                try {
                    while (! feof($packageStream) && ! connection_aborted()) {
                        $bytes = fread($packageStream, 1024 * 1024);
                        if ($bytes === false) {
                            throw new BackupFailure('readback_failed');
                        }
                        echo $bytes;
                    }
                } finally {
                    fclose($packageStream);
                    fclose($artifactStream);
                    ignore_user_abort((bool) $previous);
                }
            }, 'fox-hema-recovery-'.$uuid.'.tar', [
                'Content-Type' => 'application/x-tar',
                'Content-Length' => (string) $size,
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable $failure) {
            if (is_resource($packageStream)) {
                fclose($packageStream);
            }
            if (is_resource($artifactStream)) {
                fclose($artifactStream);
            }
            if ($failure instanceof BackupFailure && $failure->getMessage() === 'package_signing_unavailable') {
                abort(503, __('backup_restore.recovery_package_disabled'));
            }
            if ($failure instanceof BackupFailure) {
                abort(409, __('backup_restore.recovery_package_failed'));
            }

            throw $failure;
        }
    }

    /** @param resource $artifactStream
     * @param  resource  $packageStream
     */
    private function writePackage(BackupRun $run, mixed $artifactStream, mixed $packageStream): void
    {
        if ($run->archive_format !== 'fhbk-v1/fhar-v1') {
            throw new BackupFailure('archive_invalid');
        }
        $destination = $run->destination()->firstOrFail();
        $identity = RecoveryArtifact::fromRun($run)->identity;
        $descriptor = [
            'endpoint' => $destination->endpoint,
            'bucket' => $destination->bucket,
            'prefix' => $destination->prefix,
            'object_key' => $run->object_key,
            'identity' => $identity,
        ];
        $release = [
            'application' => 'Fox Hema ERP',
            'release_id' => $run->application_version,
            'backup_run_uuid' => $run->uuid,
            'archive_format' => $run->archive_format,
        ];
        $members = [
            'backup.fhbk' => ['size' => (int) $run->size_bytes, 'sha256' => $run->ciphertext_checksum],
            'descriptor.json' => $this->memberMetadata($this->json($descriptor)),
            'release.json' => $this->memberMetadata($this->json($release)),
            'RECOVERY.txt' => $this->memberMetadata($this->recoveryInstructions()),
        ];
        $manifest = $this->json([
            'format' => 'fox-hema-recovery-package-v1',
            'backup_run_uuid' => $run->uuid,
            'signature_algorithm' => 'Ed25519',
            'signing_key_id' => config('backup-restore.package_signing.key_id'),
            'members' => $members,
        ]);
        $signature = app(RecoveryPackageSigning::class)->signAndVerify($manifest);

        $written = 0;
        $maximum = (int) config('backup-restore.max_archive_bytes')
            + (int) config('backup-restore.max_manifest_bytes') + 2 * 1024 * 1024 + 65536;
        $this->writeStreamMember($packageStream, 'backup.fhbk', $artifactStream, (int) $run->size_bytes, $run->ciphertext_checksum, $written, $maximum);
        $this->writeStringMember($packageStream, 'descriptor.json', $this->json($descriptor), $written, $maximum);
        $this->writeStringMember($packageStream, 'release.json', $this->json($release), $written, $maximum);
        $this->writeStringMember($packageStream, 'RECOVERY.txt', $this->recoveryInstructions(), $written, $maximum);
        $this->writeStringMember($packageStream, 'manifest.json', $manifest, $written, $maximum);
        $this->writeStringMember($packageStream, 'manifest.sig', $signature, $written, $maximum);
        $this->append($packageStream, str_repeat("\0", 1024), $written, $maximum);
    }

    /** @param array<string, mixed> $value */
    private function json(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** @return array{size: int, sha256: string} */
    private function memberMetadata(string $contents): array
    {
        return ['size' => strlen($contents), 'sha256' => hash('sha256', $contents)];
    }

    private function recoveryInstructions(): string
    {
        return "Fox Hema ERP isolated recovery package\n\n"
            ."This package is not evidence of production disaster-recovery readiness.\n"
            ."It contains an encrypted backup and trusted artifact metadata; it does not contain\n"
            ."the encryption key, application secrets, recovery credentials, or a recovery kit.\n\n"
            ."Before recovery, obtain the independently preserved public signing key for the\n"
            ."signing_key_id in manifest.json. Verify the detached Ed25519 signature in\n"
            ."manifest.sig over the exact manifest.json bytes, then verify every listed member\n"
            ."size and SHA-256 hash. Do not trust a public key supplied by this package.\n"
            ."Obtain the separate private recovery kit, encryption key, and matching application\n"
            ."release through their approved secure channels. Follow the isolated recovery\n"
            ."procedure; production restoration is not authorized by this package.\n";
    }

    /** @param resource $output
     * @param  resource  $input
     */
    private function writeStreamMember(mixed $output, string $name, mixed $input, int $size, string $checksum, int &$written, int $maximum): void
    {
        $this->writeMemberHeader($output, $name, $size, $written, $maximum);
        $hash = hash_init('sha256');
        $copied = 0;
        while (! feof($input)) {
            $bytes = fread($input, 1024 * 1024);
            if ($bytes === false || ($bytes === '' && ! feof($input))) {
                throw new BackupFailure('readback_failed');
            }
            if ($bytes === '') {
                break;
            }
            $copied += strlen($bytes);
            if ($copied > $size) {
                throw new BackupFailure('checksum_mismatch');
            }
            hash_update($hash, $bytes);
            $this->append($output, $bytes, $written, $maximum);
        }
        if ($copied !== $size || ! hash_equals($checksum, hash_final($hash))) {
            throw new BackupFailure('checksum_mismatch');
        }
        $padding = (512 - ($size % 512)) % 512;
        if ($padding > 0) {
            $this->append($output, str_repeat("\0", $padding), $written, $maximum);
        }
    }

    /** @param resource $output */
    private function writeStringMember(mixed $output, string $name, string $contents, int &$written, int $maximum): void
    {
        $size = strlen($contents);
        $this->writeMemberHeader($output, $name, $size, $written, $maximum);
        $this->append($output, $contents, $written, $maximum);
        $padding = (512 - ($size % 512)) % 512;
        if ($padding > 0) {
            $this->append($output, str_repeat("\0", $padding), $written, $maximum);
        }
    }

    /** @param resource $output */
    private function writeMemberHeader(mixed $output, string $name, int $size, int &$written, int $maximum): void
    {
        if ($size > 8589934591) {
            $recordValue = 'size='.$size."\n";
            $record = (string) strlen($recordValue).' '.$recordValue;
            while (strlen($record) !== (int) substr($record, 0, strpos($record, ' '))) {
                $record = (string) strlen($record).' '.$recordValue;
            }
            $paxName = 'PaxHeaders.0/'.$name;
            $this->append($output, $this->tarHeader($paxName, strlen($record), 'x'), $written, $maximum);
            $this->append($output, $record, $written, $maximum);
            $paxPadding = (512 - (strlen($record) % 512)) % 512;
            if ($paxPadding > 0) {
                $this->append($output, str_repeat("\0", $paxPadding), $written, $maximum);
            }
        }
        $this->append($output, $this->tarHeader($name, $size > 8589934591 ? 0 : $size), $written, $maximum);
    }

    private function tarHeader(string $name, int $size, string $type = '0'): string
    {
        $header = str_pad($name, 100, "\0")
            .sprintf("%07o\0", 0600)
            .sprintf("%07o\0", 0)
            .sprintf("%07o\0", 0)
            .sprintf("%011o\0", $size)
            .sprintf("%011o\0", time())
            .str_repeat(' ', 8)
            .$type.str_repeat("\0", 100)
            ."ustar\0".'00'
            .str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);

        if (strlen($header) !== 512) {
            throw new BackupFailure('backup_failed');
        }
        $checksum = array_sum(unpack('C*', $header));

        return substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8);
    }

    /** @param resource $output */
    private function append(mixed $output, string $bytes, int &$written, int $maximum): void
    {
        if (strlen($bytes) > $maximum - $written) {
            throw new BackupFailure('restore_limit_exceeded');
        }
        PrivateFiles::write($output, $bytes);
        $written += strlen($bytes);
    }
}
