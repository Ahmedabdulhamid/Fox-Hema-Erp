<?php

namespace App\Modules\BackupRestore\Services;

use Closure;

interface NativeBackupLock
{
    public function during(Closure $capture): mixed;

    public function assertHeld(): void;
}
