<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\StandaloneRecovery;
use App\Modules\BackupRestore\Services\TrustedTreasuryTriggers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BackupFileEnvironment;
use Tests\TestCase;

class TrustedTreasuryTriggersTest extends TestCase
{
    use BackupFileEnvironment;

    public function test_release_migration_checksums_are_stable_across_platform_line_endings(): void
    {
        $directory = sys_get_temp_dir().'/trusted-trigger-release-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $lf = $directory.'/lf.php';
        $crlf = $directory.'/crlf.php';
        file_put_contents($lf, "<?php\nreturn true;\n");
        file_put_contents($crlf, "<?php\r\nreturn true;\r\n");

        try {
            $checksum = new \ReflectionMethod(TrustedTreasuryTriggers::class, 'migrationChecksum');
            $catalog = app(TrustedTreasuryTriggers::class);

            $this->assertSame($checksum->invoke($catalog, $lf), $checksum->invoke($catalog, $crlf));
        } finally {
            @unlink($lf);
            @unlink($crlf);
            @rmdir($directory);
        }
    }

    public function test_standalone_recovery_accepts_only_exact_explicit_trigger_definers(): void
    {
        $method = new \ReflectionMethod(StandaloneRecovery::class, 'trustedTriggerDefiners');
        $recovery = app(StandaloneRecovery::class);

        $this->assertSame(['fox_hema_app@localhost'], $method->invoke($recovery, [
            'trusted_trigger_definers' => ['fox_hema_app@localhost', 'fox_hema_app@localhost'],
        ]));

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('restore_identity_mismatch');
        $method->invoke($recovery, ['trusted_trigger_definers' => ['fox_hema_app@%']]);
    }

    #[DataProvider('mutations')]
    public function test_exact_native_inventory_and_release_are_required(string $mutation): void
    {
        $this->setUpBackupFiles();
        $catalog = app(TrustedTreasuryTriggers::class);
        config(['backup-restore.release_id' => $catalog->releaseId()]);
        $profile = $catalog->reviewedProfile('root@localhost');
        $blocks = [];
        foreach ($catalog->definitions() as $name => $definition) {
            $blocks[] = "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `{$name}` BEFORE {$definition['event']} ON `{$definition['table']}` FOR EACH ROW\n{$definition['body']} */;;\nDELIMITER ;\n";
        }
        $native = implode('', $blocks);
        $native = match ($mutation) {
            'modified_body' => str_replace('append-only', 'editable', $native),
            'malicious_body' => str_replace('SIGNAL SQLSTATE', 'DELETE FROM users; SIGNAL SQLSTATE', $native),
            'unknown_definer' => str_replace('`root`@`localhost`', '`unknown`@`localhost`', $native),
            'unexpected_name' => str_replace('treasury_entries_no_update', 'unexpected_trigger', $native),
            'wrong_table' => str_replace('ON `treasury_entries`', 'ON `users`', $native),
            'wrong_timing' => str_replace(' BEFORE ', ' AFTER ', $native),
            'duplicate' => $native.$blocks[0],
            'wrong_order' => implode('', array_reverse($blocks)),
            'missing' => implode('', array_slice($blocks, 1)),
            'routine' => $native."DELIMITER ;;\nCREATE PROCEDURE bad() SELECT 1;;\nDELIMITER ;\n",
            'injected_wrapper' => str_replace('/*!50003 CREATE*/', '/*!50003 SET @bad=1 */;; CREATE', $native),
            'unterminated' => substr($native, 0, -13),
            default => $native,
        };
        if ($mutation === 'wrong_release') {
            $profile['release_id'] = 'untrusted-release';
        } elseif ($mutation === 'wrong_inventory') {
            $profile['inventory_checksum'] = str_repeat('a', 64);
        }
        $source = $this->backupTestRoot.'/native.sql';
        $output = $this->backupTestRoot.'/checked.sql';
        file_put_contents($source, "CREATE TABLE `sentinel` (`id` int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n".$native);
        try {
            if ($mutation !== 'valid') {
                $this->expectException(BackupFailure::class);
            }
            $catalog->prepare($source, $output, $profile, static fn () => null);
            $this->assertStringNotContainsString('TRIGGER', file_get_contents($output));
            $this->assertStringContainsString('sentinel', file_get_contents($output));
            $this->assertCount(8, $catalog->definitions());
        } finally {
            $this->removeBackupTestDirectory($this->backupTestRoot);
        }
    }

    public function test_current_erp_artifact_cannot_omit_the_authenticated_inventory(): void
    {
        $this->expectException(BackupFailure::class);
        app(TrustedTreasuryTriggers::class)->authenticate(['database' => ['database' => 'fox_hema_pos']]);
    }

    public function test_explicitly_configured_application_definer_is_authenticated_exactly(): void
    {
        $this->setUpBackupFiles();
        $catalog = app(TrustedTreasuryTriggers::class);
        config([
            'backup-restore.release_id' => $catalog->releaseId(),
            'backup-restore.trusted_trigger_definers' => ['fox_hema_app@localhost'],
        ]);
        $profile = $catalog->reviewedProfile('fox_hema_app@localhost');
        $blocks = [];
        foreach ($catalog->definitions() as $name => $definition) {
            $blocks[] = "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`fox_hema_app`@`localhost`*/ /*!50003 TRIGGER `{$name}` BEFORE {$definition['event']} ON `{$definition['table']}` FOR EACH ROW\n{$definition['body']} */;;\nDELIMITER ;\n";
        }
        $source = $this->backupTestRoot.'/configured-native.sql';
        $output = $this->backupTestRoot.'/configured-checked.sql';
        file_put_contents($source, "CREATE TABLE `sentinel` (`id` int);\n".implode('', $blocks));

        try {
            $catalog->prepare($source, $output, $profile, static fn () => null);
            $this->assertStringNotContainsString('TRIGGER', file_get_contents($output));
        } finally {
            $this->removeBackupTestDirectory($this->backupTestRoot);
        }
    }

    #[DataProvider('reviewedDatabaseCollations')]
    public function test_each_reviewed_database_collation_has_an_authenticated_manifest_checksum(string $databaseCollation): void
    {
        $catalog = app(TrustedTreasuryTriggers::class);
        config([
            'backup-restore.release_id' => $catalog->releaseId(),
            'backup-restore.trusted_trigger_definers' => ['fox_hema_app@localhost'],
        ]);
        $profile = $catalog->reviewedProfile('fox_hema_app@localhost', $databaseCollation);

        $this->assertSame($profile, $catalog->authenticate([
            'release_id' => $catalog->releaseId(),
            'database' => ['trigger_profile' => $profile],
        ]));
    }

    public function test_unsupported_database_collation_cannot_create_a_reviewed_profile(): void
    {
        config(['backup-restore.trusted_trigger_definers' => ['fox_hema_app@localhost']]);
        $this->expectException(BackupFailure::class);

        app(TrustedTreasuryTriggers::class)->reviewedProfile('fox_hema_app@localhost', 'utf8mb4_0900_ai_ci');
    }

    #[DataProvider('untrustedDefinerConfigurations')]
    public function test_unconfigured_or_non_exact_definers_are_rejected(array $trustedDefiners, string $candidate): void
    {
        config(['backup-restore.trusted_trigger_definers' => $trustedDefiners]);
        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('trigger_definer_untrusted');

        app(TrustedTreasuryTriggers::class)->reviewedProfile($candidate);
    }

    public static function untrustedDefinerConfigurations(): array
    {
        return [
            'not configured' => [[], 'fox_hema_app@localhost'],
            'different exact account' => [['root@localhost'], 'fox_hema_app@localhost'],
            'username wildcard' => [['%@localhost'], 'fox_hema_app@localhost'],
            'host wildcard' => [['fox_hema_app@%'], 'fox_hema_app@localhost'],
        ];
    }

    public static function reviewedDatabaseCollations(): array
    {
        return array_map(static fn (string $collation): array => [$collation], TrustedTreasuryTriggers::REVIEWED_DATABASE_COLLATIONS);
    }

    public static function mutations(): array
    {
        return array_map(static fn (string $value): array => [$value], ['valid', 'modified_body', 'malicious_body', 'unknown_definer', 'unexpected_name', 'wrong_table', 'wrong_timing', 'duplicate', 'wrong_order', 'missing', 'routine', 'injected_wrapper', 'unterminated', 'wrong_release', 'wrong_inventory']);
    }
}
