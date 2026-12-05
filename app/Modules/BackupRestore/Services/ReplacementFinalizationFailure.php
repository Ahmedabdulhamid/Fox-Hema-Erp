<?php

namespace App\Modules\BackupRestore\Services;

use RuntimeException;

final class ReplacementFinalizationFailure extends RuntimeException
{
    public function __construct(public readonly string $operationCode, public readonly string $safeguardCode)
    {
        parent::__construct('replacement_finalization_incomplete');
    }
}
