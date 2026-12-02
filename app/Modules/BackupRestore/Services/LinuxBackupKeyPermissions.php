<?php

namespace App\Modules\BackupRestore\Services;

final class LinuxBackupKeyPermissions
{
    /**
     * @param  array{uid: int, gid: int, mode: int, link: bool}  $file
     * @param  list<array{uid: int, gid: int, mode: int, link: bool, immediate: bool}>  $directories
     * @param  list<int>  $processGroups
     */
    public function assert(array $file, array $directories, int $approvedGroupId, int $effectiveUserId, array $processGroups): void
    {
        if ($file['link'] || $file['uid'] !== 0 || $file['gid'] !== $approvedGroupId || $file['mode'] !== 0640) {
            throw new BackupFailure('private_storage_unavailable');
        }
        if ($effectiveUserId !== 0 && ! in_array($approvedGroupId, $processGroups, true)) {
            throw new BackupFailure('private_storage_unavailable');
        }
        if ($directories === []) {
            throw new BackupFailure('private_storage_unavailable');
        }
        foreach ($directories as $directory) {
            if ($directory['link'] || $directory['uid'] !== 0 || ($directory['mode'] & 0022) !== 0) {
                throw new BackupFailure('private_storage_unavailable');
            }
            if ($directory['immediate'] && ($directory['gid'] !== $approvedGroupId
                || ($directory['mode'] & 0007) !== 0 || ($directory['mode'] & 0010) === 0)) {
                throw new BackupFailure('private_storage_unavailable');
            }
        }
    }
}
