<?php

namespace App\Modules\BackupRestore\Services;

use Closure;
use Throwable;

final class RecoveryPackageVerifier
{
    private const MEMBERS = ['backup.fhbk', 'descriptor.json', 'release.json', 'RECOVERY.txt', 'manifest.json', 'manifest.sig'];

    /** @return array{descriptor: array<string, mixed>, release: array<string, mixed>, package_manifest_sha256: string} */
    public function preflight(string $packagePath): array
    {
        $workspace = $this->createWorkspace();
        $failure = null;
        $package = [];
        try {
            $this->verifyAndExtract($packagePath, $workspace, $package);
        } catch (Throwable $preflightFailure) {
            $failure = $preflightFailure;
        }
        try {
            $this->cleanupWorkspace($workspace);
        } catch (Throwable $cleanupFailure) {
            throw new RecoveryPackageCleanupFailure(
                $failure === null ? 'package_verified' : $this->safeFailureCode($failure, 'restore_failed'),
                $this->safeFailureCode($cleanupFailure, 'restore_cleanup_unverified'),
            );
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $package;
    }

    /**
     * @param  array<string, mixed>  $kit
     * @param  Closure(array<string, mixed>, array<string, mixed>): array<string, string>|null  $afterRecovery
     * @return array<string, mixed>
     */
    public function recover(string $packagePath, #[\SensitiveParameter] array $kit, ?Closure $afterRecovery = null): array
    {
        $workspace = $this->createWorkspace();
        $failure = null;
        $result = null;
        try {
            $package = [];
            $descriptor = $this->verifyAndExtract($packagePath, $workspace, $package);
            $result = app(StandaloneRecovery::class)->run($kit, $descriptor, $workspace.DIRECTORY_SEPARATOR.'backup.fhbk');
            if ($afterRecovery !== null) {
                $result = array_merge($result, $afterRecovery($package, $result));
            }
        } catch (Throwable $recoveryFailure) {
            $failure = $recoveryFailure;
        }

        try {
            $this->cleanupWorkspace($workspace);
        } catch (Throwable $cleanupFailure) {
            $cleanupCode = $this->safeFailureCode($cleanupFailure, 'restore_cleanup_unverified');
            throw new RecoveryPackageCleanupFailure(
                $failure === null ? 'recovery_succeeded' : $this->safeFailureCode($failure, 'restore_failed'),
                $cleanupCode,
            );
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $result ?? throw new BackupFailure('restore_failed');
    }

    /** @return array<string, mixed> */
    private function verifyAndExtract(string $packagePath, string $workspace, array &$verifiedPackage): array
    {
        $pathStat = $this->assertPackageFile($packagePath);
        $input = @fopen($packagePath, 'rb');
        if ($input === false) {
            throw new BackupFailure('archive_invalid');
        }

        try {
            $openedStat = fstat($input);
            if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
                || ($openedStat['size'] ?? null) !== ($pathStat['size'] ?? null)
                || $this->fileIdentityChanged($pathStat, $openedStat)) {
                throw new BackupFailure('archive_invalid');
            }

            $packageSize = (int) $openedStat['size'];
            $offset = 0;
            $pendingPaxSize = null;
            $actualMembers = [];
            $contents = [];
            $seen = [];

            while (true) {
                $header = $this->readExact($input, 512, $offset, $packageSize);
                if ($header === str_repeat("\0", 512)) {
                    if ($pendingPaxSize !== null
                        || $this->readExact($input, 512, $offset, $packageSize) !== str_repeat("\0", 512)
                        || $offset !== $packageSize) {
                        throw new BackupFailure('archive_invalid');
                    }
                    $extra = fread($input, 1);
                    if ($extra === false || $extra !== '' || ! feof($input)) {
                        throw new BackupFailure('archive_invalid');
                    }
                    break;
                }

                $metadata = $this->parseHeader($header);
                if ($metadata['type'] === 'x') {
                    if ($pendingPaxSize !== null || $seen !== []
                        || $metadata['name'] !== 'PaxHeaders.0/backup.fhbk'
                        || $metadata['size'] < 1 || $metadata['size'] > 256) {
                        throw new BackupFailure('archive_invalid');
                    }
                    $pax = $this->readExact($input, $metadata['size'], $offset, $packageSize);
                    $this->assertZeroPadding($input, $metadata['size'], $offset, $packageSize);
                    $pendingPaxSize = $this->parsePaxSize($pax);

                    continue;
                }
                if (! in_array($metadata['type'], ['0', "\0"], true)) {
                    throw new BackupFailure('archive_invalid');
                }

                $name = $metadata['name'];
                if (! in_array($name, self::MEMBERS, true) || isset($seen[$name])) {
                    throw new BackupFailure('archive_invalid');
                }
                if ($pendingPaxSize !== null) {
                    if ($name !== 'backup.fhbk' || $metadata['size'] !== 0 || $pendingPaxSize <= 8589934591) {
                        throw new BackupFailure('archive_invalid');
                    }
                    $size = $pendingPaxSize;
                    $pendingPaxSize = null;
                } else {
                    $size = $metadata['size'];
                }

                $this->assertMemberSize($name, $size);
                $destination = in_array($name, ['backup.fhbk', 'descriptor.json'], true)
                    ? $workspace.DIRECTORY_SEPARATOR.$name
                    : null;
                $capture = in_array($name, ['release.json', 'manifest.json', 'manifest.sig'], true);
                [$member, $memberContents] = $this->readMember($input, $size, $destination, $capture, $offset, $packageSize);
                $this->assertZeroPadding($input, $size, $offset, $packageSize);
                $actualMembers[$name] = $member;
                if ($memberContents !== null) {
                    $contents[$name] = $memberContents;
                }
                $seen[$name] = true;
            }
        } finally {
            fclose($input);
        }

        if (array_diff(self::MEMBERS, array_keys($seen)) !== [] || count($seen) !== count(self::MEMBERS)) {
            throw new BackupFailure('archive_invalid');
        }

        $manifestBytes = $contents['manifest.json'] ?? null;
        $signature = $contents['manifest.sig'] ?? null;
        if (! is_string($manifestBytes) || ! is_string($signature)) {
            throw new BackupFailure('archive_invalid');
        }
        $manifest = $this->verifyManifestSignature($manifestBytes, $signature);
        $this->verifyManifestMembers($manifest, $actualMembers);

        $descriptorPath = $workspace.DIRECTORY_SEPARATOR.'descriptor.json';
        app(PrivateFiles::class)->assertPrivate($descriptorPath);
        $descriptorBytes = @file_get_contents($descriptorPath);
        if (! is_string($descriptorBytes)) {
            throw new BackupFailure('archive_invalid');
        }
        $descriptor = $this->decodeJson($descriptorBytes);
        $release = $this->decodeJson($contents['release.json'] ?? '');
        $identity = $descriptor['identity'] ?? null;
        $backupMember = $manifest['members']['backup.fhbk'] ?? null;
        if (! is_array($identity) || ! is_array($backupMember)
            || ($manifest['backup_run_uuid'] ?? null) !== ($identity['run_uuid'] ?? null)
            || ($identity['size_bytes'] ?? null) !== ($backupMember['size'] ?? null)
            || ($identity['ciphertext_checksum'] ?? null) !== ($backupMember['sha256'] ?? null)
            || ($release['backup_run_uuid'] ?? null) !== ($identity['run_uuid'] ?? null)
            || ($release['release_id'] ?? null) !== ($identity['release_id'] ?? null)
            || ($release['archive_format'] ?? null) !== 'fhbk-v1/fhar-v1') {
            throw new BackupFailure('restore_identity_mismatch');
        }

        $verifiedPackage = [
            'descriptor' => $descriptor,
            'release' => $release,
            'package_manifest_sha256' => hash('sha256', $manifestBytes),
        ];

        return $descriptor;
    }

    private function safeFailureCode(Throwable $failure, string $fallback): string
    {
        return $failure instanceof BackupFailure ? $failure->getMessage() : $fallback;
    }

    /** @return array<string, mixed> */
    private function assertPackageFile(string $path): array
    {
        if (is_link($path)) {
            throw new BackupFailure('archive_invalid');
        }
        $stat = @lstat($path);
        $maximum = (int) config('backup-restore.max_archive_bytes')
            + (int) config('backup-restore.max_manifest_bytes') + 2 * 1024 * 1024 + 65536;
        if (! is_array($stat) || (($stat['mode'] & 0170000) !== 0100000)
            || ($stat['size'] ?? 0) < 1024 || $stat['size'] > $maximum) {
            throw new BackupFailure('restore_limit_exceeded');
        }
        app(PrivateFiles::class)->assertPrivate($path);

        return $stat;
    }

    /** @param array<string, mixed> $pathStat
     * @param  array<string, mixed>  $openedStat
     */
    private function fileIdentityChanged(array $pathStat, array $openedStat): bool
    {
        foreach (['dev', 'ino'] as $field) {
            if (isset($pathStat[$field], $openedStat[$field]) && $pathStat[$field] !== $openedStat[$field]) {
                return true;
            }
        }

        return false;
    }

    /** @param resource $input
     * @return array{array{size: int, sha256: string}, ?string}
     */
    private function readMember(mixed $input, int $size, ?string $destination, bool $capture, int &$offset, int $packageSize): array
    {
        $output = $destination === null ? null : app(PrivateFiles::class)->create($destination);
        $contents = '';
        $copied = 0;
        $hash = hash_init('sha256');

        try {
            while ($copied < $size) {
                $chunk = $this->readExact($input, min(1024 * 1024, $size - $copied), $offset, $packageSize);
                $copied += strlen($chunk);
                hash_update($hash, $chunk);
                if (is_resource($output)) {
                    PrivateFiles::write($output, $chunk);
                }
                if ($capture) {
                    $contents .= $chunk;
                }
            }
            if (is_resource($output)) {
                if (! fflush($output)) {
                    throw new BackupFailure('private_storage_unavailable');
                }
                fclose($output);
                $output = null;
                app(PrivateFiles::class)->assertPrivate($destination);
            }
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
        }

        return [['size' => $copied, 'sha256' => hash_final($hash)], $capture ? $contents : null];
    }

    /** @param resource $input */
    private function readExact(mixed $input, int $length, int &$offset, int $packageSize): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $remaining = $packageSize - $offset;
            if ($remaining <= 0) {
                throw new BackupFailure('archive_invalid');
            }
            $chunk = fread($input, min($length - strlen($bytes), 1024 * 1024, $remaining));
            if ($chunk === false || $chunk === '') {
                throw new BackupFailure('archive_invalid');
            }
            $offset += strlen($chunk);
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /** @param resource $input */
    private function assertZeroPadding(mixed $input, int $size, int &$offset, int $packageSize): void
    {
        $padding = (512 - ($size % 512)) % 512;
        if ($padding > 0 && $this->readExact($input, $padding, $offset, $packageSize) !== str_repeat("\0", $padding)) {
            throw new BackupFailure('archive_invalid');
        }
    }

    /** @return array{name: string, type: string, size: int} */
    private function parseHeader(string $header): array
    {
        if (substr($header, 257, 6) !== "ustar\0" || substr($header, 263, 2) !== '00'
            || substr($header, 157, 100) !== str_repeat("\0", 100)
            || substr($header, 265, 64) !== str_repeat("\0", 64)
            || substr($header, 345, 155) !== str_repeat("\0", 155)
            || substr($header, 500, 12) !== str_repeat("\0", 12)) {
            throw new BackupFailure('archive_invalid');
        }
        $checksum = $this->parseOctal(substr($header, 148, 8));
        $expectedChecksum = array_sum(unpack('C*', substr_replace($header, str_repeat(' ', 8), 148, 8)));
        if ($checksum !== $expectedChecksum) {
            throw new BackupFailure('archive_invalid');
        }
        $name = $this->headerText(substr($header, 0, 100));
        $type = substr($header, 156, 1);
        $mode = $this->parseOctal(substr($header, 100, 8));
        $uid = $this->parseOctal(substr($header, 108, 8));
        $gid = $this->parseOctal(substr($header, 116, 8));
        $size = $this->parseOctal(substr($header, 124, 12));
        $this->parseOctal(substr($header, 136, 12));
        if ($mode !== 0600 || $uid !== 0 || $gid !== 0
            || $this->parseOctal(substr($header, 329, 8)) !== 0
            || $this->parseOctal(substr($header, 337, 8)) !== 0) {
            throw new BackupFailure('archive_invalid');
        }

        return ['name' => $name, 'type' => $type, 'size' => $size];
    }

    private function headerText(string $field): string
    {
        $terminator = strpos($field, "\0");
        if ($terminator === false) {
            return $field;
        }
        if (substr($field, $terminator) !== str_repeat("\0", strlen($field) - $terminator)) {
            throw new BackupFailure('archive_invalid');
        }

        return substr($field, 0, $terminator);
    }

    private function parseOctal(string $field): int
    {
        $digits = trim($field, " \0");
        if ($digits === '') {
            return 0;
        }
        if (! preg_match('/\A[0-7]+\z/D', $digits)) {
            throw new BackupFailure('archive_invalid');
        }

        $value = 0;
        foreach (str_split($digits) as $digit) {
            $number = ord($digit) - 48;
            if ($value > intdiv(PHP_INT_MAX - $number, 8)) {
                throw new BackupFailure('restore_limit_exceeded');
            }
            $value = ($value * 8) + $number;
        }

        return $value;
    }

    private function parsePaxSize(string $pax): int
    {
        $space = strpos($pax, ' ');
        if ($space === false || ! preg_match('/\A[1-9][0-9]*\z/D', substr($pax, 0, $space))) {
            throw new BackupFailure('archive_invalid');
        }
        $recordLength = (int) substr($pax, 0, $space);
        $record = substr($pax, $space + 1);
        if ($recordLength !== strlen($pax) || ! preg_match('/\Asize=(0|[1-9][0-9]*)\n\z/D', $record)) {
            throw new BackupFailure('archive_invalid');
        }
        $sizeText = substr($record, 5, -1);
        $maximum = min(
            (int) config('backup-restore.restore.max_bytes'),
            (int) config('backup-restore.max_archive_bytes') + (int) config('backup-restore.max_manifest_bytes') + 1048576,
        );
        $maximumText = (string) $maximum;
        if (strlen($sizeText) > strlen($maximumText)
            || (strlen($sizeText) === strlen($maximumText) && strcmp($sizeText, $maximumText) > 0)) {
            throw new BackupFailure('restore_limit_exceeded');
        }

        return (int) $sizeText;
    }

    private function assertMemberSize(string $name, int $size): void
    {
        $maximum = match ($name) {
            'backup.fhbk' => min(
                (int) config('backup-restore.restore.max_bytes'),
                (int) config('backup-restore.max_archive_bytes') + (int) config('backup-restore.max_manifest_bytes') + 1048576,
            ),
            'manifest.json' => (int) config('backup-restore.max_manifest_bytes'),
            'descriptor.json', 'release.json', 'RECOVERY.txt' => 65536,
            'manifest.sig' => SODIUM_CRYPTO_SIGN_BYTES,
            default => 0,
        };
        if ($size < 1 || $size > $maximum || ($name === 'manifest.sig' && $size !== SODIUM_CRYPTO_SIGN_BYTES)) {
            throw new BackupFailure('restore_limit_exceeded');
        }
    }

    /** @return array<string, mixed> */
    private function verifyManifestSignature(string $manifestBytes, string $signature): array
    {
        $keyId = config('backup-restore.package_signing.key_id');
        $encodedPublicKey = config('backup-restore.package_signing.public_key');
        if (! function_exists('sodium_crypto_sign_verify_detached')
            || ! is_string($keyId) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $keyId)
            || ! is_string($encodedPublicKey)) {
            throw new BackupFailure('authentication_failed');
        }
        $publicKey = base64_decode($encodedPublicKey, true);
        if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $manifestBytes, $publicKey)) {
            throw new BackupFailure('authentication_failed');
        }

        $manifest = $this->decodeJson($manifestBytes);
        if (($manifest['format'] ?? null) !== 'fox-hema-recovery-package-v1'
            || ($manifest['signature_algorithm'] ?? null) !== 'Ed25519'
            || ($manifest['signing_key_id'] ?? null) !== $keyId
            || ! is_string($manifest['backup_run_uuid'] ?? null)) {
            throw new BackupFailure('authentication_failed');
        }

        return $manifest;
    }

    /** @param array<string, mixed> $manifest
     * @param  array<string, array{size: int, sha256: string}>  $actualMembers
     */
    private function verifyManifestMembers(array $manifest, array $actualMembers): void
    {
        $expectedNames = ['backup.fhbk', 'descriptor.json', 'release.json', 'RECOVERY.txt'];
        $members = $manifest['members'] ?? null;
        if (! is_array($members) || count($members) !== count($expectedNames)
            || array_diff(array_keys($members), $expectedNames) !== []
            || array_diff($expectedNames, array_keys($members)) !== []) {
            throw new BackupFailure('archive_invalid');
        }

        foreach ($expectedNames as $name) {
            $expected = $members[$name] ?? null;
            $actual = $actualMembers[$name] ?? null;
            if (! is_array($expected) || ! is_array($actual)
                || count($expected) !== 2
                || ! is_int($expected['size'] ?? null)
                || ! is_string($expected['sha256'] ?? null)
                || ! preg_match('/\A[a-f0-9]{64}\z/D', $expected['sha256'])
                || $expected['size'] !== $actual['size']
                || ! hash_equals($expected['sha256'], $actual['sha256'])) {
                throw new BackupFailure('checksum_mismatch');
            }
        }
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $contents): array
    {
        try {
            $decoded = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BackupFailure('archive_invalid');
        }
        if (! is_array($decoded)) {
            throw new BackupFailure('archive_invalid');
        }

        return $decoded;
    }

    private function createWorkspace(): string
    {
        $directory = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'fh-recovery-package-'.bin2hex(random_bytes(16));
        if (file_exists($directory) || is_link($directory)) {
            throw new BackupFailure('private_storage_unavailable');
        }
        try {
            app(PrivateFiles::class)->directory($directory);
            app(PrivateFiles::class)->assertPrivate($directory);
        } catch (\Throwable $failure) {
            if (is_dir($directory) && ! is_link($directory)) {
                @rmdir($directory);
            }

            throw $failure;
        }

        return $directory;
    }

    private function cleanupWorkspace(string $directory): void
    {
        if (is_link($directory) || ! is_dir($directory)) {
            throw new BackupFailure('private_storage_unavailable');
        }
        app(PrivateFiles::class)->assertPrivate($directory);
        foreach (['backup.fhbk', 'descriptor.json'] as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;
            if (! file_exists($path) && ! is_link($path)) {
                continue;
            }
            if (is_link($path) || ! is_file($path)) {
                throw new BackupFailure('private_storage_unavailable');
            }
            app(PrivateFiles::class)->assertPrivate($path);
            if (! @unlink($path)) {
                throw new BackupFailure('private_storage_unavailable');
            }
        }
        if (! @rmdir($directory)) {
            throw new BackupFailure('private_storage_unavailable');
        }
    }
}
