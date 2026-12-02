<?php

namespace App\Modules\BackupRestore\Services;

final class NativeBackupLockFactory
{
    public const MARIADB_VERSION = '10.4.32-MariaDB';

    public const MYSQL_VERSION = '8.0.46';

    public function supports(string $version, bool $wsrepAvailable): bool
    {
        return $this->detect($version, $wsrepAvailable) !== null;
    }

    /** @param array<string, mixed> $account */
    public function make(string $version, bool $wsrepAvailable, #[\SensitiveParameter] array $account): NativeBackupLock
    {
        return match ($this->detect($version, $wsrepAvailable)) {
            'mariadb' => new MariaDbDdlLock($account['host'], (int) $account['port'], $account['username'], $account['password']),
            'mysql' => new MySqlInstanceBackupLock($account['host'], (int) $account['port'], $account['username'], $account['password']),
            default => throw new BackupFailure('capture_protection_unavailable'),
        };
    }

    public function detect(string $version, bool $wsrepAvailable): ?string
    {
        if (str_starts_with($version, self::MARIADB_VERSION) && ! $wsrepAvailable) {
            return 'mariadb';
        }
        if (preg_match('/\A'.preg_quote(self::MYSQL_VERSION, '/').'(?:\D|\z)/D', $version) === 1 && ! str_contains($version, 'MariaDB')) {
            return 'mysql';
        }

        return null;
    }
}
