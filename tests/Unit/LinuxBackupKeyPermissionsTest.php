<?php

namespace Tests\Unit;

use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\LinuxBackupKeyPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LinuxBackupKeyPermissionsTest extends TestCase
{
    private LinuxBackupKeyPermissions $permissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->permissions = new LinuxBackupKeyPermissions;
    }

    public function test_root_owned_0640_key_in_protected_group_directory_is_allowed(): void
    {
        $this->permissions->assert($this->file(), $this->directories(), 1200, 1001, [1001, 1200]);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('unsafeFiles')]
    public function test_unsafe_key_files_are_rejected(array $file): void
    {
        $this->expectException(BackupFailure::class);
        $this->permissions->assert($file, $this->directories(), 1200, 1001, [1200]);
    }

    public static function unsafeFiles(): array
    {
        return [
            'unauthorized group' => [['uid' => 0, 'gid' => 1300, 'mode' => 0640, 'link' => false]],
            'world readable' => [['uid' => 0, 'gid' => 1200, 'mode' => 0644, 'link' => false]],
            'group writable' => [['uid' => 0, 'gid' => 1200, 'mode' => 0660, 'link' => false]],
            'unsafe owner' => [['uid' => 1001, 'gid' => 1200, 'mode' => 0640, 'link' => false]],
            'symlink' => [['uid' => 0, 'gid' => 1200, 'mode' => 0640, 'link' => true]],
        ];
    }

    public function test_process_without_group_membership_is_rejected(): void
    {
        $this->expectException(BackupFailure::class);
        $this->permissions->assert($this->file(), $this->directories(), 1200, 1001, [1001]);
    }

    #[DataProvider('unsafeDirectories')]
    public function test_unsafe_parent_directories_are_rejected(array $directories): void
    {
        $this->expectException(BackupFailure::class);
        $this->permissions->assert($this->file(), $directories, 1200, 1001, [1200]);
    }

    public static function unsafeDirectories(): array
    {
        $safeAncestor = ['uid' => 0, 'gid' => 0, 'mode' => 0755, 'link' => false, 'immediate' => false];

        return [
            'unauthorized immediate group' => [[['uid' => 0, 'gid' => 1300, 'mode' => 0750, 'link' => false, 'immediate' => true], $safeAncestor]],
            'world accessible immediate parent' => [[['uid' => 0, 'gid' => 1200, 'mode' => 0755, 'link' => false, 'immediate' => true], $safeAncestor]],
            'group writable parent' => [[['uid' => 0, 'gid' => 1200, 'mode' => 0770, 'link' => false, 'immediate' => true], $safeAncestor]],
            'unsafe ancestor owner' => [[['uid' => 0, 'gid' => 1200, 'mode' => 0750, 'link' => false, 'immediate' => true], ['uid' => 1001, 'gid' => 0, 'mode' => 0755, 'link' => false, 'immediate' => false]]],
            'symlinked ancestor' => [[['uid' => 0, 'gid' => 1200, 'mode' => 0750, 'link' => false, 'immediate' => true], ['uid' => 0, 'gid' => 0, 'mode' => 0755, 'link' => true, 'immediate' => false]]],
        ];
    }

    private function file(): array
    {
        return ['uid' => 0, 'gid' => 1200, 'mode' => 0640, 'link' => false];
    }

    private function directories(): array
    {
        return [
            ['uid' => 0, 'gid' => 1200, 'mode' => 0750, 'link' => false, 'immediate' => true],
            ['uid' => 0, 'gid' => 0, 'mode' => 0755, 'link' => false, 'immediate' => false],
        ];
    }
}
