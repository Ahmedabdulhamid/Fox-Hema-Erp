<?php

namespace App\Modules\BackupRestore\Services;

use Closure;
use PDO;
use Throwable;

/** MySQL instance backup lock owned by one nonpersistent, non-reconnecting session. */
final class MySqlInstanceBackupLock implements NativeBackupLock
{
    private ?PDO $connection = null;

    private ?int $owner = null;

    private bool $held = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
    ) {}

    public function during(Closure $capture): mixed
    {
        if ($this->connection !== null || $this->host !== '127.0.0.1' || $this->port < 1 || $this->port > 65535) {
            throw new BackupFailure('capture_protection_unavailable');
        }
        $locked = false;
        $failure = null;
        $result = null;
        try {
            $this->connection = new PDO('mysql:host='.$this->host.';port='.$this->port.';charset=utf8mb4', $this->username, $this->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            $identity = $this->connection->query('SELECT VERSION() AS version, @@port AS port, CONNECTION_ID() AS owner')->fetch(PDO::FETCH_ASSOC);
            if (! is_array($identity) || preg_match('/\A'.preg_quote(NativeBackupLockFactory::MYSQL_VERSION, '/').'(?:\D|\z)/D', (string) ($identity['version'] ?? '')) !== 1
                || str_contains((string) $identity['version'], 'MariaDB') || (int) ($identity['port'] ?? 0) !== $this->port) {
                throw new BackupFailure('capture_protection_unavailable');
            }
            $this->owner = (int) $identity['owner'];
            $this->connection->exec('SET SESSION lock_wait_timeout=3');
            $this->connection->exec('SET SESSION wait_timeout=15');
            $this->connection->exec('LOCK INSTANCE FOR BACKUP');
            $locked = true;
            $this->held = true;
            $this->assertHeld();
            try {
                $result = $capture();
            } catch (Throwable $error) {
                $failure = BackupFailure::sanitized($error, 'backup_failed');
            }
            $this->assertHeld();
            if ($failure !== null) {
                throw $failure;
            }
        } catch (Throwable $error) {
            $failure = BackupFailure::sanitized($error, 'capture_protection_unavailable');
        } finally {
            if ($locked) {
                try {
                    $this->connection?->exec('UNLOCK INSTANCE');
                } catch (Throwable) {
                    $failure ??= new BackupFailure('capture_protection_unavailable');
                }
            }
            $this->held = false;
            $this->owner = null;
            $this->connection = null;
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $result;
    }

    public function assertHeld(): void
    {
        try {
            if (! $this->held || $this->connection === null || $this->owner !== (int) $this->connection->query('SELECT CONNECTION_ID()')->fetchColumn()) {
                throw new BackupFailure('capture_protection_unavailable');
            }
        } catch (Throwable) {
            throw new BackupFailure('capture_protection_unavailable');
        }
    }
}
