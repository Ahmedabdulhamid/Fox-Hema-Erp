<?php

namespace App\Modules\BackupRestore\Services;

final class RecoveryResultAuthenticator
{
    public function assertCanSign(string $privateKeyPath, string $keyId): void
    {
        $signature = $this->sign('fox-hema-recovery-result-preflight-v1', $privateKeyPath, $keyId);
        sodium_memzero($signature);
    }

    public function assertKeyPairMatches(string $privateKeyPath, string $publicKeyPath): void
    {
        $secretKey = $this->readPrivateKey($privateKeyPath);
        try {
            $publicKey = $this->readPublicKey($publicKeyPath);
            if (! hash_equals($publicKey, sodium_crypto_sign_publickey_from_secretkey($secretKey))) {
                throw new BackupFailure('authentication_failed');
            }
        } finally {
            sodium_memzero($secretKey);
        }
    }

    public function assertPublicKey(string $path): void
    {
        $this->readPublicKey($path);
    }

    public function sign(string $bytes, string $privateKeyPath, string $keyId): string
    {
        $secretKey = $this->readPrivateKey($privateKeyPath);
        try {
            $publicKey = sodium_crypto_sign_publickey_from_secretkey($secretKey);
            $packageKeyId = config('backup-restore.package_signing.key_id');
            $encodedPackagePublicKey = config('backup-restore.package_signing.public_key');
            $packagePublicKey = is_string($encodedPackagePublicKey) ? base64_decode($encodedPackagePublicKey, true) : false;
            if ((is_string($packageKeyId) && $packageKeyId !== '' && hash_equals($packageKeyId, $keyId))
                || (is_string($packagePublicKey) && strlen($packagePublicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                    && hash_equals($packagePublicKey, $publicKey))) {
                throw new BackupFailure('authentication_failed');
            }
            $signature = sodium_crypto_sign_detached($bytes, $secretKey);
            if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || ! sodium_crypto_sign_verify_detached($signature, $bytes, $publicKey)) {
                throw new BackupFailure('authentication_failed');
            }

            return $signature;
        } finally {
            sodium_memzero($secretKey);
        }
    }

    public function verify(string $bytes, string $signature, string $publicKeyPath): void
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new BackupFailure('authentication_failed');
        }
        $publicKey = $this->readPublicKey($publicKeyPath);
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $bytes, $publicKey)) {
            throw new BackupFailure('authentication_failed');
        }
    }

    public function assertKeyId(string $keyId): void
    {
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $keyId)) {
            throw new BackupFailure('authentication_failed');
        }
    }

    private function readPrivateKey(string $path): string
    {
        if (! function_exists('sodium_crypto_sign_detached') || ! $this->isAbsolutePath($path) || is_link($path)) {
            throw new BackupFailure('private_storage_unavailable');
        }
        $pathStat = @lstat($path);
        if (! is_array($pathStat) || (($pathStat['mode'] & 0170000) !== 0100000)
            || ($pathStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new BackupFailure('private_storage_unavailable');
        }
        $resolvedPath = realpath($path);
        $repository = realpath(base_path());
        $packagePrivatePath = config('backup-restore.package_signing.private_key_file');
        $resolvedPackagePrivatePath = is_string($packagePrivatePath) ? realpath($packagePrivatePath) : false;
        if ($resolvedPath === false || $repository === false || $this->overlaps($resolvedPath, $repository)
            || is_link($path) || ($resolvedPackagePrivatePath !== false
                && $this->overlaps($resolvedPath, $resolvedPackagePrivatePath))) {
            throw new BackupFailure('private_storage_unavailable');
        }
        app(PrivateFiles::class)->assertPrivate($path);
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new BackupFailure('private_storage_unavailable');
        }

        $secretKey = null;
        try {
            $openedStat = fstat($stream);
            if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
                || ($openedStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
                || (($openedStat['mode'] & 07777) !== ($pathStat['mode'] & 07777))
                || is_link($path) || $this->identityChanged($pathStat, $openedStat)) {
                throw new BackupFailure('private_storage_unavailable');
            }
            $secretKey = stream_get_contents($stream, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
            if (! is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new BackupFailure('private_storage_unavailable');
            }

            return $secretKey;
        } catch (\Throwable $failure) {
            if (is_string($secretKey)) {
                sodium_memzero($secretKey);
            }
            throw $failure;
        } finally {
            fclose($stream);
        }
    }

    private function readPublicKey(string $path): string
    {
        if (! $this->isAbsolutePath($path) || is_link($path)) {
            throw new BackupFailure('authentication_failed');
        }
        $pathStat = @lstat($path);
        if (! is_array($pathStat) || (($pathStat['mode'] & 0170000) !== 0100000)
            || ($pathStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new BackupFailure('authentication_failed');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new BackupFailure('authentication_failed');
        }
        try {
            $openedStat = fstat($stream);
            if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
                || ($openedStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || is_link($path) || $this->identityChanged($pathStat, $openedStat)) {
                throw new BackupFailure('authentication_failed');
            }
            $publicKey = stream_get_contents($stream, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
            if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new BackupFailure('authentication_failed');
            }

            return $publicKey;
        } finally {
            fclose($stream);
        }
    }

    /** @param array<string, mixed> $pathStat
     * @param  array<string, mixed>  $openedStat
     */
    private function identityChanged(array $pathStat, array $openedStat): bool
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

    private function overlaps(string $left, string $right): bool
    {
        $left = rtrim(str_replace('\\', '/', $left), '/');
        $right = rtrim(str_replace('\\', '/', $right), '/');
        if (PHP_OS_FAMILY === 'Windows') {
            $left = strtolower($left);
            $right = strtolower($right);
        }

        return $left === $right || str_starts_with($left.'/', $right.'/');
    }
}
