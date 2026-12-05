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
}
