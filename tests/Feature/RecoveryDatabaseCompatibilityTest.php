<?php

namespace Tests\Feature;

use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\RecoveryDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecoveryDatabaseCompatibilityTest extends TestCase
{
    public function test_matching_mysql_8046_native_client_is_accepted(): void
    {
        $result = app(RecoveryDatabase::class)->validateClientOutput(
            '8.0.46',
            'mysql  Ver 8.0.46 for Linux on x86_64 (MySQL Community Server - GPL)',
            $this->mysqlHelp(),
        );

        $this->assertSame(['engine' => 'mysql', 'version' => '8.0.46'], $result);
    }

    public function test_matching_mariadb_10432_native_client_is_accepted(): void
    {
        $result = app(RecoveryDatabase::class)->validateClientOutput(
            '10.4.32-MariaDB-1:10.4.32+maria~focal',
            'mysql  Ver 15.1 Distrib 10.4.32-MariaDB, for Linux (x86_64)',
            $this->mariaDbHelp(),
        );

        $this->assertSame(['engine' => 'mariadb', 'version' => '10.4.32'], $result);
    }

    public function test_production_hosted_identity_accepts_distinct_loopback_instances_and_credentials(): void
    {
        $result = app(RecoveryDatabase::class)->assertProductionHostedIdentity(
            $this->recoverySettings(),
            $this->productionSettings(),
            'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'fh_recovery_'.str_repeat('c', 32),
        );

        $this->assertNull($result);
    }

    #[DataProvider('unsafeProductionConfigurations')]
    public function test_production_hosted_identity_rejects_unsafe_credentials_targets_and_instances(string $change): void
    {
        $recovery = $this->recoverySettings();
        $production = $this->productionSettings();
        $sourceUuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $recoveryUuid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $target = 'fh_recovery_'.str_repeat('c', 32);

        if ($change === 'same_server_uuid') {
            $recoveryUuid = $sourceUuid;
        } elseif ($change === 'same_username') {
            $recovery['username'] = $production['username'];
        } elseif ($change === 'same_password') {
            $recovery['password'] = $production['password'];
        } elseif ($change === 'non_loopback_target') {
            $recovery['host'] = 'localhost';
        } elseif ($change === 'same_port') {
            $recovery['port'] = (int) $production['port'];
        } elseif ($change === 'wrong_source_database') {
            $production['database'] = 'not_the_production_database';
        } elseif ($change === 'unsafe_target_name') {
            $target = 'fox_hema_pos';
        } elseif ($change === 'target_is_production_database') {
            $production['database'] = $target;
            config(['backup-restore.database' => $target]);
        } elseif ($change === 'malformed_server_uuid') {
            $recoveryUuid = 'not-a-server-uuid';
        }

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('restore_target_unsafe');
        app(RecoveryDatabase::class)->assertProductionHostedIdentity($recovery, $production, $sourceUuid, $recoveryUuid, $target);
    }

    /** @return list<array{string}> */
    public static function unsafeProductionConfigurations(): array
    {
        return [
            ['same_server_uuid'],
            ['same_username'],
            ['same_password'],
            ['non_loopback_target'],
            ['same_port'],
            ['wrong_source_database'],
            ['unsafe_target_name'],
            ['target_is_production_database'],
            ['malformed_server_uuid'],
        ];
    }

    #[DataProvider('incompatibleClients')]
    public function test_mismatched_client_or_missing_security_option_is_rejected(string $server, string $client, string $help): void
    {
        try {
            app(RecoveryDatabase::class)->validateClientOutput($server, $client, $help);
            $this->fail('An incompatible client must be refused.');
        } catch (BackupFailure $failure) {
            $this->assertSame('dump_incompatible', $failure->getMessage());
        }
    }

    /** @return list<array{string, string, string}> */
    public static function incompatibleClients(): array
    {
        return [
            ['8.0.46', 'mysql Ver 8.0.45 for Linux', self::mysqlOptions()],
            ['10.4.32-MariaDB', 'mysql Ver 15.1 Distrib 10.4.31-MariaDB', self::mariaDbOptions()],
            ['8.0.46', 'mysql Ver 8.0.46 for Linux', str_replace('--skip-commands', '', self::mysqlOptions())],
        ];
    }

    private function mysqlHelp(): string
    {
        return self::mysqlOptions();
    }

    private function mariaDbHelp(): string
    {
        return self::mariaDbOptions();
    }

    private static function mysqlOptions(): string
    {
        return '--defaults-file --batch --binary-mode --skip-reconnect --local-infile --connect-timeout --database --init-command --skip-commands';
    }

    private static function mariaDbOptions(): string
    {
        return '--defaults-file --batch --binary-mode --skip-reconnect --local-infile --connect-timeout --database --init-command';
    }

    /** @return array<string, mixed> */
    private function recoverySettings(): array
    {
        return ['host' => '127.0.0.1', 'port' => 33317, 'username' => 'fh_recovery_admin', 'password' => 'recovery-only-password'];
    }

    /** @return array<string, mixed> */
    private function productionSettings(): array
    {
        return ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => config('backup-restore.database'),
            'username' => 'production-app', 'password' => 'production-only-password', 'url' => '', 'unix_socket' => '',
            'read' => null, 'write' => null, 'options' => []];
    }
}
