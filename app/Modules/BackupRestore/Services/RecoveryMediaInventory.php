<?php

namespace App\Modules\BackupRestore\Services;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class RecoveryMediaInventory
{
    /**
     * @return array{files: list<array{path: string, size: int, sha256: string}>, count: int, total_bytes: int, sha256: string}
     */
    public function inspect(string $workspacePath): array
    {
        $recovered = $workspacePath.DIRECTORY_SEPARATOR.'recovered';
        $mediaRoot = $recovered.DIRECTORY_SEPARATOR.'files';

        if (file_exists($recovered) || is_link($recovered)) {
            if (is_link($recovered) || ! is_dir($recovered)) {
                throw new BackupFailure('unsafe_path');
            }
            foreach (new \DirectoryIterator($recovered) as $entry) {
                if ($entry->isDot()) {
                    continue;
                }
                if ($entry->getFilename() !== 'files' || $entry->isLink() || ! $entry->isDir()) {
                    throw new BackupFailure('archive_invalid');
                }
            }
        }

        return $this->inspectDirectories([
            'public' => $mediaRoot.DIRECTORY_SEPARATOR.'public',
            'private' => $mediaRoot.DIRECTORY_SEPARATOR.'private',
        ]);
    }

    /**
     * @param  array{public: string, private: string}  $roots
     * @return array{files: list<array{path: string, size: int, sha256: string}>, count: int, total_bytes: int, sha256: string}
     */
    public function inspectDirectories(array $roots): array
    {
        $files = [];
        foreach (['public', 'private'] as $disk) {
            $root = $roots[$disk];
            if (! file_exists($root) && ! is_link($root)) {
                continue;
            }
            if (is_link($root) || ! is_dir($root)) {
                throw new BackupFailure('unsafe_path');
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
                if ($entry->isLink()) {
                    throw new BackupFailure('unsafe_path');
                }
                if ($entry->isDir()) {
                    continue;
                }
                if (! $entry->isFile()) {
                    throw new BackupFailure('archive_invalid');
                }
                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
                BackupWorkspace::assertRelative($relative);
                $path = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $stat = @lstat($path);
                $hash = @hash_file('sha256', $path);
                if (! is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || ! is_string($hash)) {
                    throw new BackupFailure('archive_invalid');
                }
                $files[] = ['path' => $disk.'/'.$relative, 'size' => (int) $stat['size'], 'sha256' => $hash];
            }
        }

        usort($files, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
        $totalBytes = 0;
        foreach ($files as $file) {
            if ($file['size'] < 0 || $totalBytes > PHP_INT_MAX - $file['size']) {
                throw new BackupFailure('restore_limit_exceeded');
            }
            $totalBytes += $file['size'];
        }
        if (count($files) > (int) config('backup-restore.max_files')
            || $totalBytes > (int) config('backup-restore.restore.max_bytes')) {
            throw new BackupFailure('restore_limit_exceeded');
        }

        return [
            'files' => $files,
            'count' => count($files),
            'total_bytes' => $totalBytes,
            'sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ];
    }
}
