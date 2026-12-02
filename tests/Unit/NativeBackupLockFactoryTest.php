<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\MariaDbDdlLock;
use App\Modules\BackupRestore\Services\MySqlInstanceBackupLock;
use App\Modules\BackupRestore\Services\NativeBackupLockFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class NativeBackupLockFactoryTest extends TestCase
{
    #[TestWith(['10.4.32-MariaDB-1:10.4.32+maria~ubu2004', false, MariaDbDdlLock::class])]
    #[TestWith(['8.0.46-0ubuntu0.24.04.1', false, MySqlInstanceBackupLock::class])]
    public function test_supported_server_identity_selects_the_native_lock(string $version, bool $wsrepAvailable, string $expected): void
    {
        $account = ['host' => '127.0.0.1', 'port' => 3306, 'username' => 'guard', 'password' => 'secret'];

        $this->assertInstanceOf($expected, (new NativeBackupLockFactory)->make($version, $wsrepAvailable, $account));
    }

    #[TestWith(['10.4.31-MariaDB', false])]
    #[TestWith(['10.4.32-MariaDB', true])]
    #[TestWith(['8.0.45', false])]
    #[TestWith(['8.4.0', false])]
    #[TestWith(['8.0.46-MariaDB', false])]
    #[TestWith(['invalid', false])]
    public function test_unreviewed_or_clustered_server_identity_fails_closed(string $version, bool $wsrepAvailable): void
    {
        $this->assertFalse((new NativeBackupLockFactory)->supports($version, $wsrepAvailable));
        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('capture_protection_unavailable');

        (new NativeBackupLockFactory)->make($version, $wsrepAvailable, [
            'host' => '127.0.0.1', 'port' => 3306, 'username' => 'guard', 'password' => 'secret',
        ]);
    }
}
