<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\MySqlInstanceBackupLock;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class MySqlInstanceBackupLockTest extends TestCase
{
    private PDO $administrator;

    private string $database;

    private string $guardUser;

    private string $host;

    private int $port;

    private string $guardPassword;

    private string $guardHost;

    protected function setUp(): void
    {
        parent::setUp();
        $this->host = getenv('BACKUP_MYSQL8_TEST_HOST') ?: '127.0.0.1';
        $this->port = (int) (getenv('BACKUP_MYSQL8_TEST_PORT') ?: 0);
        $adminUser = getenv('BACKUP_MYSQL8_TEST_USER') ?: '';
        $adminPassword = getenv('BACKUP_MYSQL8_TEST_PASSWORD') ?: '';
        if ($this->host !== '127.0.0.1' || $this->port < 1 || $adminUser === '') {
            $this->markTestSkipped('Requires an explicitly configured disposable MySQL 8.0.46 instance.');
        }
        $this->administrator = $this->connect($adminUser, $adminPassword);
        $this->guardHost = (string) $this->administrator->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
        $this->assertMatchesRegularExpression('/\A(?:127\.0\.0\.1|172\.(?:1[6-9]|2[0-9]|3[01])(?:\.\d{1,3}){2})\z/D', $this->guardHost);
        $version = (string) $this->administrator->query('SELECT VERSION()')->fetchColumn();
        if (preg_match('/\A8\.0\.46(?:\D|\z)/D', $version) !== 1 || str_contains($version, 'MariaDB')) {
            $this->markTestSkipped('The isolated server is not MySQL 8.0.46.');
        }
        $suffix = bin2hex(random_bytes(8));
        $this->database = 'codex_backup_mysql8_'.$suffix;
        $this->guardUser = 'fh_bak_guard_'.$suffix;
        $this->guardPassword = bin2hex(random_bytes(24));
        $this->administrator->exec('CREATE DATABASE `'.$this->database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->administrator->exec('CREATE TABLE `'.$this->database.'`.probe (id INT PRIMARY KEY, amount INT NOT NULL) ENGINE=InnoDB');
        $this->administrator->exec('INSERT INTO `'.$this->database.'`.probe VALUES (1,10)');
        $this->administrator->exec("CREATE USER '".$this->guardUser."'@'".$this->guardHost."' IDENTIFIED BY ".$this->administrator->quote($this->guardPassword));
        $this->administrator->exec("GRANT BACKUP_ADMIN ON *.* TO '".$this->guardUser."'@'".$this->guardHost."'");
    }

    protected function tearDown(): void
    {
        if (isset($this->administrator)) {
            if (isset($this->database) && str_starts_with($this->database, 'codex_backup_mysql8_')) {
                $this->administrator->exec('DROP DATABASE IF EXISTS `'.$this->database.'`');
            }
            if (isset($this->guardUser) && str_starts_with($this->guardUser, 'fh_bak_guard_')) {
                $this->administrator->exec("DROP USER IF EXISTS '".$this->guardUser."'@'".$this->guardHost."'");
            }
        }
        parent::tearDown();
    }

    public function test_native_lock_allows_concurrent_dml_and_blocks_conflicting_ddl(): void
    {
        $writer = $this->connect(getenv('BACKUP_MYSQL8_TEST_USER') ?: '', getenv('BACKUP_MYSQL8_TEST_PASSWORD') ?: '');
        $writer->exec('USE `'.$this->database.'`');
        $writer->exec('SET SESSION lock_wait_timeout=1');

        $this->lock()->during(function () use ($writer): void {
            $writer->exec('UPDATE probe SET amount=amount+5 WHERE id=1');
            $this->assertSame(15, (int) $writer->query('SELECT amount FROM probe WHERE id=1')->fetchColumn());
            try {
                $writer->exec('ALTER TABLE probe ADD COLUMN blocked INT');
                $this->fail('Conflicting DDL was not blocked by the MySQL backup lock.');
            } catch (PDOException $failure) {
                $this->assertSame(1205, $failure->errorInfo[1]);
            }
        });

        $writer->exec('ALTER TABLE probe ADD COLUMN after_unlock INT');
    }

    public function test_acquisition_failure_is_bounded_and_never_enters_capture(): void
    {
        $entered = false;
        $this->administrator->exec("REVOKE BACKUP_ADMIN ON *.* FROM '".$this->guardUser."'@'".$this->guardHost."'");
        $lock = $this->lock();
        try {
            $lock->during(function () use (&$entered): void {
                $entered = true;
            });
            $this->fail('An account without BACKUP_ADMIN acquired the native lock.');
        } catch (BackupFailure $failure) {
            $this->assertSame('capture_protection_unavailable', $failure->getMessage());
        }
        $this->assertFalse($entered);
    }

    public function test_owner_connection_loss_fails_closed_and_server_releases_the_lock(): void
    {
        $lock = $this->lock();
        try {
            $lock->during(function (): string {
                $statement = $this->administrator->prepare('SELECT ID FROM information_schema.PROCESSLIST WHERE USER=?');
                $statement->execute([$this->guardUser]);
                $owner = (int) $statement->fetchColumn();
                $this->assertGreaterThan(0, $owner);
                $this->administrator->exec('KILL CONNECTION '.$owner);

                return 'must-not-escape';
            });
            $this->fail('Capture returned after losing the native lock connection.');
        } catch (BackupFailure $failure) {
            $this->assertSame('capture_protection_unavailable', $failure->getMessage());
        }

        $this->administrator->exec('ALTER TABLE `'.$this->database.'`.probe ADD COLUMN after_owner_loss INT');
    }

    public function test_callback_failure_still_unlocks_and_a_fresh_session_can_retry(): void
    {
        try {
            $this->lock()->during(static function (): never {
                throw new BackupFailure('files_changed');
            });
        } catch (BackupFailure $failure) {
            $this->assertSame('files_changed', $failure->getMessage());
        }

        $this->administrator->exec('ALTER TABLE `'.$this->database.'`.probe ADD COLUMN after_failure INT');
        $this->assertSame(42, $this->lock()->during(static fn (): int => 42));
    }

    public function test_unexpected_callback_failure_is_sanitized_without_being_misreported_as_a_lock_failure(): void
    {
        try {
            $this->lock()->during(static function (): never {
                throw new \RuntimeException('sensitive SQL and credential detail');
            });
            $this->fail('An unexpected callback failure escaped the native lock boundary.');
        } catch (BackupFailure $failure) {
            $this->assertSame('backup_failed', $failure->getMessage());
            $this->assertStringNotContainsString('sensitive', (string) $failure);
        }

        $this->administrator->exec('ALTER TABLE `'.$this->database.'`.probe ADD COLUMN after_sanitized_failure INT');
    }

    private function lock(): MySqlInstanceBackupLock
    {
        return new MySqlInstanceBackupLock($this->host, $this->port, $this->guardUser, $this->guardPassword);
    }

    private function connect(string $username, #[\SensitiveParameter] string $password): PDO
    {
        return new PDO('mysql:host='.$this->host.';port='.$this->port.';charset=utf8mb4', $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 3,
        ]);
    }
}
