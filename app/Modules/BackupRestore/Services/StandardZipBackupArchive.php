<?php

namespace App\Modules\BackupRestore\Services;

use Closure;
use ZipArchive;

class StandardZipBackupArchive
{
    private const FORMAT = 'fox-hema-backup';

    private const README = "Fox & Hema ERP backup\n\n"
        ."This ZIP contains a database dump and application storage files.\n"
        ."Extract the archive with a standard ZIP utility. The application source code and deployment configuration are not included.\n";

    /**
     * @param  list<array<string, mixed>>  $files
     * @param  array<string, mixed>  $metadata
     * @return array{path: string, manifest_checksum: string, file_count: int}
     */
    public function build(BackupWorkspace $workspace, array $files, array $metadata, Closure $tick): array
    {
        $this->assertZipAvailable();
        $manifestFiles = $this->inspectSources($files, $tick);
        $database = $metadata['database'] ?? null;
        $release = $metadata['release_id'] ?? null;
        if (! is_array($database) || ! is_string($release) || $release === ''
            || ! is_string($database['schema_checksum'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $database['schema_checksum'])) {
            throw new BackupFailure('archive_invalid');
        }

        $manifest = [
            'format' => self::FORMAT,
            'version' => 1,
            'application_release' => $release,
            'release_id' => $release,
            'schema_checksum' => $database['schema_checksum'],
            'consistency_mode' => $metadata['consistency_mode'] ?? null,
            'run_uuid' => $metadata['run_uuid'] ?? null,
            'attempt_uuid' => $metadata['attempt_uuid'] ?? null,
            'fence' => $metadata['fence'] ?? null,
            'captured_at' => $metadata['captured_at'] ?? null,
            'composer_lock_checksum' => $metadata['composer_lock_checksum'] ?? null,
            'database' => $database,
            'files' => $manifestFiles,
        ];
        $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($manifestBytes) > (int) config('backup-restore.max_manifest_bytes')) {
            throw new BackupFailure('archive_invalid');
        }

        $path = $workspace->file('archive.zip');
        $stream = app(PrivateFiles::class)->create($path);
        fclose($stream);

        $archive = new ZipArchive;
        $open = $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($open !== true) {
            $workspace->remove('archive.zip');
            throw new BackupFailure('archive_invalid');
        }

        $opened = true;
        $success = false;
        try {
            $archive->registerProgressCallback(0.05, static function (float $progress) use ($tick): bool {
                $tick();

                return true;
            });
            if (! $archive->addEmptyDir('storage/public') || ! $archive->addEmptyDir('storage/private')) {
                throw new BackupFailure('archive_invalid');
            }

            foreach ($files as $file) {
                $entry = $this->archivePath($file['path']);
                if (! $archive->addFile($file['source'], $entry)
                    || ! $archive->setCompressionName($entry, ZipArchive::CM_DEFLATE, 6)) {
                    throw new BackupFailure('archive_invalid');
                }
                $tick();
            }

            if (! $archive->addFromString('manifest.json', $manifestBytes)
                || ! $archive->addFromString('README.txt', self::README)) {
                throw new BackupFailure('archive_invalid');
            }
            if (! $archive->setCompressionName('manifest.json', ZipArchive::CM_DEFLATE, 6)
                || ! $archive->setCompressionName('README.txt', ZipArchive::CM_DEFLATE, 6)) {
                throw new BackupFailure('archive_invalid');
            }
            if (! $archive->close()) {
                $opened = false;
                throw new BackupFailure('archive_invalid');
            }
            $opened = false;
            app(PrivateFiles::class)->assertPrivate($path);

            $verified = $this->verify($path, $tick);
            if (! hash_equals(hash('sha256', $manifestBytes), $verified['manifest_checksum'])) {
                throw new BackupFailure('checksum_mismatch');
            }
            $success = true;

            return ['path' => $path, 'manifest_checksum' => $verified['manifest_checksum'], 'file_count' => count($manifestFiles)];
        } finally {
            if ($opened) {
                $archive->close();
            }
            if (! $success && (is_file($path) || is_link($path))) {
                $workspace->remove('archive.zip');
            }
        }
    }

    /**
     * Reads and validates the whole ZIP without extracting any entries.
     *
     * @return array{manifest: array<string, mixed>, manifest_checksum: string, file_count: int}
     */
    public function verify(string $path, Closure $tick, ?int $maximumExpandedBytes = null): array
    {
        $this->assertZipAvailable();
        $this->assertPrivateRegularFile($path);
        $maximumExpandedBytes = min((int) config('backup-restore.max_archive_bytes'), $maximumExpandedBytes ?? (int) config('backup-restore.max_archive_bytes'));
        if ($maximumExpandedBytes < 1) {
            throw new BackupFailure('restore_limit_exceeded');
        }
        $maximumZipBytes = (int) config('backup-restore.max_archive_bytes')
            + (int) config('backup-restore.max_manifest_bytes')
            + ((int) config('backup-restore.max_files') * 2048) + 65536;
        $archiveStat = @lstat($path);
        if (! is_array($archiveStat) || ($archiveStat['size'] ?? 0) < 1 || $archiveStat['size'] > $maximumZipBytes) {
            throw new BackupFailure('restore_limit_exceeded');
        }

        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new BackupFailure('archive_invalid');
        }

        try {
            $maximumEntries = (int) config('backup-restore.max_files') + 5;
            if ($archive->numFiles < 5 || $archive->numFiles > $maximumEntries) {
                throw new BackupFailure('restore_limit_exceeded');
            }

            $entries = [];
            $canonicalNames = [];
            $totalExpandedBytes = 0;
            $manifestIndex = null;
            $manifestSize = null;
            $readmeFound = false;
            $readmeSize = null;
            $publicDirectoryFound = false;
            $privateDirectoryFound = false;

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $stat = $archive->statIndex($index);
                if (! is_array($stat) || ! is_string($stat['name'] ?? null)) {
                    throw new BackupFailure('archive_invalid');
                }
                $name = $stat['name'];
                if (! preg_match('//u', $name)) {
                    throw new BackupFailure('archive_invalid');
                }
                $this->assertZipEntryType($archive, $index, $name);
                $canonical = mb_strtolower($name, 'UTF-8');
                if (isset($canonicalNames[$canonical])) {
                    throw new BackupFailure('archive_invalid');
                }
                $canonicalNames[$canonical] = true;

                $size = $stat['size'] ?? null;
                $compressedSize = $stat['comp_size'] ?? null;
                $compressionMethod = $stat['comp_method'] ?? null;
                $encryptionMethod = $stat['encryption_method'] ?? ZipArchive::EM_NONE;
                if (! is_int($size) || $size < 0 || ! is_int($compressedSize) || $compressedSize < 0
                    || ! in_array($compressionMethod, [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
                    || $encryptionMethod !== ZipArchive::EM_NONE) {
                    throw new BackupFailure('archive_invalid');
                }

                $isDirectory = str_ends_with($name, '/');
                if ($isDirectory) {
                    $directory = substr($name, 0, -1);
                    if (! in_array($directory, ['storage', 'storage/public', 'storage/private'], true)
                        || $size !== 0 || $compressedSize !== 0) {
                        throw new BackupFailure('archive_invalid');
                    }
                    $publicDirectoryFound = $publicDirectoryFound || $directory === 'storage/public';
                    $privateDirectoryFound = $privateDirectoryFound || $directory === 'storage/private';

                    continue;
                }

                $this->assertArchivePath($name);
                if ($name === 'manifest.json') {
                    if ($size < 2 || $size > (int) config('backup-restore.max_manifest_bytes')) {
                        throw new BackupFailure('archive_invalid');
                    }
                    $manifestIndex = $index;
                    $manifestSize = $size;
                } elseif ($name === 'README.txt') {
                    if ($size < 1 || $size > 65536) {
                        throw new BackupFailure('archive_invalid');
                    }
                    $readmeFound = true;
                    $readmeSize = $size;
                } else {
                    if ($size > $maximumExpandedBytes || $size > $maximumExpandedBytes - $totalExpandedBytes) {
                        throw new BackupFailure('restore_limit_exceeded');
                    }
                    $totalExpandedBytes += $size;
                    $entries[$name] = ['index' => $index, 'size' => $size, 'sha256' => null];
                }
            }

            if (! $publicDirectoryFound || ! $privateDirectoryFound || ! $readmeFound || $manifestIndex === null
                || ! isset($entries['database.sql'])) {
                throw new BackupFailure('archive_invalid');
            }

            $manifestBytes = $this->readEntry($archive, $manifestIndex, (int) config('backup-restore.max_manifest_bytes'), $tick);
            if (strlen($manifestBytes) !== $manifestSize) {
                throw new BackupFailure('archive_invalid');
            }
            try {
                $manifest = json_decode($manifestBytes, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new BackupFailure('archive_invalid');
            }
            if (! is_array($manifest)) {
                throw new BackupFailure('archive_invalid');
            }
            $manifestFiles = $this->validateManifest($manifest, $maximumExpandedBytes);
            if (count($manifestFiles) !== count($entries)) {
                throw new BackupFailure('archive_invalid');
            }

            foreach ($manifestFiles as $file) {
                $entry = $entries[$file['path']] ?? null;
                if (! is_array($entry) || $entry['size'] !== $file['size']) {
                    throw new BackupFailure('archive_invalid');
                }
                $hash = hash_init('sha256');
                $bytesRead = 0;
                $this->streamEntry($archive, $entry['index'], $file['size'], static function (string $chunk) use ($hash, &$bytesRead, $file, $tick): void {
                    $bytesRead += strlen($chunk);
                    if ($bytesRead > $file['size']) {
                        throw new BackupFailure('restore_limit_exceeded');
                    }
                    hash_update($hash, $chunk);
                    $tick();
                });
                if ($bytesRead !== $file['size'] || ! hash_equals($file['sha256'], hash_final($hash))) {
                    throw new BackupFailure('checksum_mismatch');
                }
            }

            $readmeBytes = $this->readEntry($archive, $archive->locateName('README.txt'), 65536, $tick);
            if (strlen($readmeBytes) !== $readmeSize) {
                throw new BackupFailure('archive_invalid');
            }

            return [
                'manifest' => $manifest,
                'manifest_checksum' => hash('sha256', $manifestBytes),
                'file_count' => count($manifestFiles),
            ];
        } finally {
            $archive->close();
        }
    }

    /**
     * Validates the complete archive before writing any entry, then streams entries
     * into the private recovery workspace while checking their recorded checksums again.
     *
     * @return array{manifest: array<string, mixed>, manifest_checksum: string, file_count: int}
     */
    public function extractVerified(string $path, BackupWorkspace $workspace, string $expectedManifestChecksum, Closure $tick): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $expectedManifestChecksum)) {
            throw new BackupFailure('restore_identity_mismatch');
        }
        $verified = $this->verify($path, $tick, (int) config('backup-restore.restore.max_bytes'));
        if (! hash_equals($expectedManifestChecksum, $verified['manifest_checksum'])) {
            throw new BackupFailure('checksum_mismatch');
        }
        $files = $verified['manifest']['files'];
        $totalBytes = 0;
        foreach ($files as $file) {
            if ($file['size'] > (int) config('backup-restore.restore.max_bytes') - $totalBytes) {
                throw new BackupFailure('restore_limit_exceeded');
            }
            $totalBytes += $file['size'];
        }

        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new BackupFailure('archive_invalid');
        }
        $createdFiles = [];
        $success = false;
        try {
            foreach ($files as $file) {
                $this->assertArchivePath($file['path']);
                $destination = $this->recoveryPath($file['path']);
                $output = app(PrivateFiles::class)->create($workspace->file($destination));
                $createdFiles[] = $destination;
                $hash = hash_init('sha256');
                $bytesWritten = 0;
                $index = $archive->locateName($file['path']);
                if (! is_int($index)) {
                    fclose($output);
                    throw new BackupFailure('archive_invalid');
                }
                try {
                    $this->streamEntry($archive, $index, $file['size'], static function (string $chunk) use ($output, $hash, &$bytesWritten, $file, $tick): void {
                        $bytesWritten += strlen($chunk);
                        if ($bytesWritten > $file['size']) {
                            throw new BackupFailure('restore_limit_exceeded');
                        }
                        hash_update($hash, $chunk);
                        PrivateFiles::write($output, $chunk);
                        $tick();
                    });
                } finally {
                    fclose($output);
                }
                if ($bytesWritten !== $file['size'] || ! hash_equals($file['sha256'], hash_final($hash))) {
                    throw new BackupFailure('checksum_mismatch');
                }
            }
            $success = true;

            return $verified;
        } finally {
            $archive->close();
            if (! $success) {
                foreach ($createdFiles as $createdFile) {
                    $workspace->remove($createdFile);
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @return list<array{path: string, size: int, sha256: string}>
     */
    private function inspectSources(array $files, Closure $tick): array
    {
        if (! class_exists(ZipArchive::class) || $files === [] || count($files) > (int) config('backup-restore.max_files')) {
            if (! class_exists(ZipArchive::class)) {
                throw new BackupFailure('zip_unavailable');
            }
            throw new BackupFailure('archive_invalid');
        }

        $seen = [];
        $manifestFiles = [];
        $totalBytes = 0;
        foreach ($files as $file) {
            if (! is_array($file) || ! is_string($file['path'] ?? null) || ! is_string($file['source'] ?? null)
                || ! is_int($file['size'] ?? null) || $file['size'] < 0
                || ! is_string($file['sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256'])) {
                throw new BackupFailure('archive_invalid');
            }

            $archivePath = $this->archivePath($file['path']);
            $canonical = mb_strtolower($archivePath, 'UTF-8');
            if (isset($seen[$canonical]) || ($archivePath === 'database.sql' && $file['size'] < 1)
                || $file['size'] > (int) config('backup-restore.max_archive_bytes') - $totalBytes) {
                throw new BackupFailure('archive_invalid');
            }
            $seen[$canonical] = true;
            $totalBytes += $file['size'];
            $this->assertSourceMatches($file['source'], $file['size'], $file['sha256'], $tick);
            $manifestFiles[] = ['path' => $archivePath, 'size' => $file['size'], 'sha256' => $file['sha256']];
        }

        if (($manifestFiles[0]['path'] ?? null) !== 'database.sql') {
            throw new BackupFailure('archive_invalid');
        }

        return $manifestFiles;
    }

    /** @param array<string, mixed> $manifest
     * @return list<array{path: string, size: int, sha256: string}>
     */
    private function validateManifest(array $manifest, int $maximumExpandedBytes): array
    {
        if (($manifest['format'] ?? null) !== self::FORMAT || ($manifest['version'] ?? null) !== 1
            || ! is_string($manifest['application_release'] ?? null) || $manifest['application_release'] === ''
            || ($manifest['release_id'] ?? null) !== $manifest['application_release']
            || ! is_string($manifest['schema_checksum'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $manifest['schema_checksum'])
            || ! is_array($manifest['database'] ?? null)
            || ($manifest['database']['schema_checksum'] ?? null) !== $manifest['schema_checksum']
            || ! is_array($manifest['files'] ?? null) || ! array_is_list($manifest['files']) || count($manifest['files']) < 1
            || count($manifest['files']) > (int) config('backup-restore.max_files')
            || ($manifest['files'][0]['path'] ?? null) !== 'database.sql') {
            throw new BackupFailure('archive_invalid');
        }

        $seen = [];
        $total = 0;
        foreach ($manifest['files'] as $file) {
            if (! is_array($file) || ! is_string($file['path'] ?? null)
                || ! is_int($file['size'] ?? null) || $file['size'] < 0
                || ! is_string($file['sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256'])) {
                throw new BackupFailure('archive_invalid');
            }
            $this->assertArchivePath($file['path']);
            if (in_array($file['path'], ['manifest.json', 'README.txt'], true)) {
                throw new BackupFailure('archive_invalid');
            }
            $canonical = mb_strtolower($file['path'], 'UTF-8');
            if (isset($seen[$canonical]) || ($file['path'] === 'database.sql' && $file['size'] < 1)
                || $file['size'] > $maximumExpandedBytes - $total) {
                throw new BackupFailure('archive_invalid');
            }
            if (str_starts_with($file['path'], 'storage/private/')
                && ! app(PrivateStoragePolicy::class)->acceptsArchivePath('files/private/'.substr($file['path'], strlen('storage/private/')))) {
                throw new BackupFailure('archive_invalid');
            }
            $seen[$canonical] = true;
            $total += $file['size'];
        }

        return $manifest['files'];
    }

    private function assertSourceMatches(string $path, int $expectedSize, string $expectedChecksum, Closure $tick): void
    {
        if (is_link($path)) {
            throw new BackupFailure('unsafe_path');
        }
        $pathStat = @lstat($path);
        if (! is_array($pathStat) || (($pathStat['mode'] & 0170000) !== 0100000)
            || ($pathStat['size'] ?? null) !== $expectedSize) {
            throw new BackupFailure('archive_invalid');
        }
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new BackupFailure('archive_invalid');
        }
        try {
            $openedStat = fstat($input);
            if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
                || ($openedStat['size'] ?? null) !== $expectedSize
                || is_link($path) || $this->fileIdentityChanged($pathStat, $openedStat)) {
                throw new BackupFailure('files_changed');
            }
            $hash = hash_init('sha256');
            $size = 0;
            while (! feof($input)) {
                $chunk = fread($input, 1024 * 1024);
                if ($chunk === false || ($chunk === '' && ! feof($input))) {
                    throw new BackupFailure('archive_invalid');
                }
                $size += strlen($chunk);
                hash_update($hash, $chunk);
                $tick();
            }
            $after = fstat($input);
            if ($size !== $expectedSize || ! is_array($after)
                || $this->fileIdentityChanged($openedStat, $after)
                || ! hash_equals($expectedChecksum, hash_final($hash))) {
                throw new BackupFailure('checksum_mismatch');
            }
        } finally {
            fclose($input);
        }
    }

    private function archivePath(string $sourcePath): string
    {
        BackupWorkspace::assertRelative($sourcePath);
        if ($sourcePath === 'database/database.sql') {
            return 'database.sql';
        }
        foreach (['files/public/' => 'storage/public/', 'files/private/' => 'storage/private/'] as $sourcePrefix => $archivePrefix) {
            if (str_starts_with($sourcePath, $sourcePrefix)) {
                $relative = substr($sourcePath, strlen($sourcePrefix));
                BackupWorkspace::assertRelative($relative);
                if ($sourcePrefix === 'files/private/' && ! app(PrivateStoragePolicy::class)->acceptsArchivePath($sourcePath)) {
                    throw new BackupFailure('archive_invalid');
                }

                return $archivePrefix.$relative;
            }
        }

        throw new BackupFailure('archive_invalid');
    }

    private function assertArchivePath(string $path): void
    {
        BackupWorkspace::assertRelative($path);
        if (! in_array($path, ['database.sql', 'manifest.json', 'README.txt'], true)
            && ! str_starts_with($path, 'storage/public/') && ! str_starts_with($path, 'storage/private/')) {
            throw new BackupFailure('archive_invalid');
        }

        if ($path === 'storage/public/' || $path === 'storage/private/') {
            throw new BackupFailure('archive_invalid');
        }
    }

    private function recoveryPath(string $archivePath): string
    {
        if ($archivePath === 'database.sql') {
            return 'database/database.sql';
        }
        if (str_starts_with($archivePath, 'storage/public/')) {
            return 'recovered/files/public/'.substr($archivePath, strlen('storage/public/'));
        }
        if (str_starts_with($archivePath, 'storage/private/')) {
            return 'recovered/files/private/'.substr($archivePath, strlen('storage/private/'));
        }

        throw new BackupFailure('archive_invalid');
    }

    private function assertZipEntryType(ZipArchive $archive, int $index, string $name): void
    {
        $attributes = 0;
        $operatingSystem = 0;
        if (! $archive->getExternalAttributesIndex($index, $operatingSystem, $attributes)) {
            return;
        }
        if ($operatingSystem === ZipArchive::OPSYS_DOS && ($attributes & 0x400) !== 0) {
            throw new BackupFailure('archive_invalid');
        }
        if ($operatingSystem !== ZipArchive::OPSYS_UNIX) {
            return;
        }
        $type = ($attributes >> 16) & 0170000;
        $directory = str_ends_with($name, '/');
        $allowedTypes = $directory ? [0, 0040000] : [0, 0100000];
        if (! in_array($type, $allowedTypes, true)) {
            throw new BackupFailure('archive_invalid');
        }
    }

    private function readEntry(ZipArchive $archive, int|false $index, int $maximumBytes, Closure $tick): string
    {
        if (! is_int($index)) {
            throw new BackupFailure('archive_invalid');
        }
        $contents = '';
        $this->streamEntry($archive, $index, $maximumBytes, static function (string $chunk) use (&$contents, $maximumBytes, $tick): void {
            if (strlen($contents) + strlen($chunk) > $maximumBytes) {
                throw new BackupFailure('restore_limit_exceeded');
            }
            $contents .= $chunk;
            $tick();
        });

        return $contents;
    }

    private function streamEntry(ZipArchive $archive, int $index, int $maximumBytes, Closure $consume): void
    {
        $stream = $archive->getStreamIndex($index);
        if ($stream === false) {
            throw new BackupFailure('archive_invalid');
        }
        $size = 0;
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new BackupFailure('archive_invalid');
                }
                $size += strlen($chunk);
                if ($size > $maximumBytes) {
                    throw new BackupFailure('restore_limit_exceeded');
                }
                if ($chunk !== '') {
                    $consume($chunk);
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private function assertPrivateRegularFile(string $path): void
    {
        if (is_link($path)) {
            throw new BackupFailure('unsafe_path');
        }
        $stat = @lstat($path);
        if (! is_array($stat) || (($stat['mode'] & 0170000) !== 0100000)) {
            throw new BackupFailure('archive_invalid');
        }
        app(PrivateFiles::class)->assertPrivate($path);
    }

    /** @param array<string, mixed> $before
     * @param  array<string, mixed>  $after
     */
    private function fileIdentityChanged(array $before, array $after): bool
    {
        foreach (['dev', 'ino'] as $field) {
            if (isset($before[$field], $after[$field]) && $before[$field] !== $after[$field]) {
                return true;
            }
        }

        return false;
    }

    private function assertZipAvailable(): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupFailure('zip_unavailable');
        }
    }
}
