<?php

namespace App\Modules\BackupRestore\Services;

final class RecoveryPackageSigning
{
    public function isConfigured(): bool
    {
        $keyMaterial = null;
        try {
            $keyMaterial = $this->keyMaterial();

            return true;
        } catch (BackupFailure) {
            return false;
        } finally {
            if (is_array($keyMaterial) && is_string($keyMaterial[0] ?? null)) {
                sodium_memzero($keyMaterial[0]);
            }
        }
    }

    public function signAndVerify(string $manifest): string
    {
        $keyMaterial = $this->keyMaterial();
        try {
            $signature = sodium_crypto_sign_detached($manifest, $keyMaterial[0]);
            if (! sodium_crypto_sign_verify_detached($signature, $manifest, $keyMaterial[1])) {
                throw new BackupFailure('package_signing_unavailable');
            }

            return $signature;
        } finally {
            sodium_memzero($keyMaterial[0]);
        }
    }

    /** @return array{string, string} */
    private function keyMaterial(): array
    {
        $keyId = config('backup-restore.package_signing.key_id');
        $privateKeyPath = config('backup-restore.package_signing.private_key_file');
        $encodedPublicKey = config('backup-restore.package_signing.public_key');

        if (! function_exists('sodium_crypto_sign_detached')
            || ! is_string($keyId) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $keyId)
            || ! is_string($privateKeyPath) || ! $this->isAbsolutePath($privateKeyPath)
            || ! is_string($encodedPublicKey) || $encodedPublicKey === '') {
            throw new BackupFailure('package_signing_unavailable');
        }

        $secretKey = null;
        $transferred = false;
        try {
            $secretKey = $this->readPrivateKey($privateKeyPath);
            $publicKey = base64_decode($encodedPublicKey, true);
            if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
                || ! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || ! hash_equals($publicKey, sodium_crypto_sign_publickey_from_secretkey($secretKey))) {
                throw new BackupFailure('package_signing_unavailable');
            }

            $transferred = true;

            return [$secretKey, $publicKey];
        } finally {
            if (! $transferred && is_string($secretKey)) {
                sodium_memzero($secretKey);
            }
        }
    }

    private function readPrivateKey(string $path): string
    {
        if (is_link($path)) {
            throw new BackupFailure('package_signing_unavailable');
        }
        $pathStat = @lstat($path);
        if (! is_array($pathStat) || (($pathStat['mode'] & 0170000) !== 0100000)
            || ($pathStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new BackupFailure('package_signing_unavailable');
        }

        try {
            app(PrivateFiles::class)->assertPrivate($path);
        } catch (BackupFailure) {
            throw new BackupFailure('package_signing_unavailable');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new BackupFailure('package_signing_unavailable');
        }
        $secretKey = null;
        $transferred = false;
        try {
            $openedStat = fstat($stream);
            if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
                || ($openedStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
                || (($openedStat['mode'] & 07777) !== ($pathStat['mode'] & 07777))
                || is_link($path) || $this->fileIdentityChanged($pathStat, $openedStat)) {
                throw new BackupFailure('package_signing_unavailable');
            }
            $secretKey = stream_get_contents($stream, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
            if (! is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new BackupFailure('package_signing_unavailable');
            }

            $transferred = true;

            return $secretKey;
        } finally {
            fclose($stream);
            if (! $transferred && is_string($secretKey)) {
                sodium_memzero($secretKey);
            }
        }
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
