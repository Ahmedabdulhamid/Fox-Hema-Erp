<?php

namespace App\Modules\BackupRestore\Services;

class PrivateStoragePolicy
{
    private const UUID = '[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}';

    public function classifyFile(string $relative): string
    {
        BackupWorkspace::assertRelative($relative);

        foreach ($this->includedFilePatterns() as $pattern) {
            if (preg_match($pattern, $relative) === 1) {
                return 'include';
            }
        }

        foreach ($this->excludedFilePatterns() as $pattern) {
            if (preg_match($pattern, $relative) === 1) {
                return 'exclude';
            }
        }

        if (in_array($relative, config('backup-restore.private_excluded_files'), true)) {
            return 'exclude';
        }

        foreach (config('backup-restore.private_paths') as $approved) {
            BackupWorkspace::assertRelative($approved);
            if ($relative === $approved || str_starts_with($relative, rtrim($approved, '/').'/')) {
                return 'include';
            }
        }

        return 'unknown';
    }

    public function excludesDirectory(string $relative): bool
    {
        BackupWorkspace::assertRelative($relative);

        if (in_array(basename($relative), config('backup-restore.excluded_directories'), true)) {
            return true;
        }

        foreach ($this->excludedDirectoryPatterns() as $pattern) {
            if (preg_match($pattern, $relative) === 1) {
                return true;
            }
        }

        return false;
    }

    public function acceptsArchivePath(string $path): bool
    {
        $prefix = 'files/private/';

        return str_starts_with($path, $prefix)
            && $this->classifyFile(substr($path, strlen($prefix))) === 'include';
    }

    /** @return list<string> */
    private function includedFilePatterns(): array
    {
        $uuid = self::UUID;

        return [
            '~\Amaster-data/(?:imports|exports)/'.$uuid.'\.xlsx\z~D',
            '~\Amaster-data/reports/'.$uuid.'-errors\.xlsx\z~D',
            '~\Aproduct-imports/'.$uuid.'/(?:source\.xlsx|'.$uuid.'\.(?:asset|allocation|intent|xlsx))\z~D',
            '~\Aproduct-exports/'.$uuid.'\.zip\z~D',
            '~\Aproduct-exports/'.$uuid.'\.zip\.ids\z~D',
            '~\Apurchase-order-excel/(?:imports|exports)/'.$uuid.'\.xlsx\z~D',
        ];
    }

    /** @return list<string> */
    private function excludedFilePatterns(): array
    {
        return [
            '~\Amaster-data/templates/[a-z0-9_-]+-(?:ar|en)-template\.xlsx\.lock\z~D',
        ];
    }

    /** @return list<string> */
    private function excludedDirectoryPatterns(): array
    {
        return [
            '~\Amaster-data/templates\z~D',
            '~\Aproduct-imports/'.self::UUID.'/parser\z~D',
            '~\Apurchase-order-excel/templates\z~D',
        ];
    }
}
