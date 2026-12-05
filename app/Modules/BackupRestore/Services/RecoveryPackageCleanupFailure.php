<?php

namespace App\Modules\BackupRestore\Services;

use RuntimeException;

final class RecoveryPackageCleanupFailure extends RuntimeException
{
    public function __construct(public readonly string $recoveryCode, public readonly string $cleanupCode)
    {
        parent::__construct('recovery_package_cleanup_failed');
    }
}
