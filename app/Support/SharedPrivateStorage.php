<?php

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;

class SharedPrivateStorage
{
    public function directory(string $root, string $relativePath, string $access): string
    {
        if (! in_array($access, ['traverse', 'read', 'create', 'manage'], true)) {
            throw new InvalidArgumentException('Unsupported shared directory access.');
        }

        $relativePath = str_replace('\\', '/', $relativePath);
        $segments = explode('/', $relativePath);
        if ($relativePath === '' || array_filter($segments, fn (string $segment): bool => $segment === '' || $segment === '.' || $segment === '..'
            || preg_match('/\A[a-zA-Z0-9._-]+\z/D', $segment) !== 1) !== []) {
            throw new RuntimeException('Unsafe shared storage path.');
        }

        $mayCreate = in_array($access, ['create', 'manage'], true);
        if (is_link($root)) {
            throw new RuntimeException('Unsafe shared storage root.');
        }
        $rootCreated = false;
        $rootRaced = false;
        if (! is_dir($root)) {
            if (! $mayCreate) {
                throw new RuntimeException('Shared storage root is unavailable.');
            }
            $rootCreated = @mkdir($root, 0770, true);
            if (! $rootCreated && ! is_dir($root)) {
                throw new RuntimeException('Shared storage root could not be created.');
            }
            $rootRaced = ! $rootCreated;
        }
        if (is_link($root)) {
            throw new RuntimeException('Unsafe shared storage root.');
        }

        $resolvedRoot = realpath($root);
        if ($resolvedRoot === false) {
            throw new RuntimeException('Shared storage root is unavailable.');
        }
        if ($rootCreated) {
            $this->secureNewDirectory($resolvedRoot);
        }
        if ($rootRaced) {
            $this->waitForConcurrentDirectory($resolvedRoot, $access, false);
        } else {
            $this->assertDirectoryAccess($resolvedRoot, $access, false);
        }

        $current = $resolvedRoot;
        foreach ($segments as $segment) {
            $path = $current.DIRECTORY_SEPARATOR.$segment;
            if (is_link($path)) {
                throw new RuntimeException('Unsafe shared storage directory.');
            }

            $created = false;
            $raced = false;
            if (! is_dir($path)) {
                if (! $mayCreate) {
                    throw new RuntimeException('Shared storage directory is unavailable.');
                }
                $created = @mkdir($path, 0770);
                if (! $created && ! is_dir($path)) {
                    throw new RuntimeException('Shared storage directory could not be created.');
                }
                $raced = ! $created;
            }

            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new RuntimeException('Unsafe shared storage directory.');
            }
            $resolved = realpath($path);
            if ($resolved === false || ! $this->samePath(dirname($resolved), $current)) {
                throw new RuntimeException('Unsafe shared storage directory.');
            }

            if ($created) {
                $this->secureNewDirectory($resolved);
            }

            if ($raced) {
                $this->waitForConcurrentDirectory($resolved, $access);
            } else {
                $this->assertDirectoryAccess($resolved, $access);
            }
            $current = $resolved;
        }

        return $current;
    }

    public function restrictFile(string $path, int $mode = 0640): void
    {
        if (! in_array($mode, [0640, 0660], true)) {
            throw new InvalidArgumentException('Unsupported shared file mode.');
        }

        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path)) {
            throw new RuntimeException('Shared storage file is unavailable.');
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        $permissions = fileperms($path);
        $owner = fileowner($path);
        if ($permissions === false || $owner === false) {
            throw new RuntimeException('Shared storage file permissions are unavailable.');
        }

        $targetMode = ($permissions & 02000) | $mode;
        if (($permissions & 07777) === $targetMode) {
            $permissionsMatch = true;
        } elseif (function_exists('posix_geteuid') && $owner === posix_geteuid()) {
            $permissionsMatch = chmod($path, $targetMode);
        } else {
            $permissionsMatch = false;
        }

        if (! $permissionsMatch) {
            $groupPermissions = $permissions & 0070;
            $requiredGroupPermissions = $mode & 0070;
            if (($groupPermissions & $requiredGroupPermissions) !== $requiredGroupPermissions
                || ($permissions & 0777 & (~$mode & 0777)) !== 0 || ($permissions & 05000) !== 0) {
                throw new RuntimeException('Existing shared storage file permissions are insecure.');
            }
        }

        if (($permissions & 07777) !== $targetMode && $permissionsMatch) {
            clearstatcache(true, $path);
            $permissions = fileperms($path);
        }

        if ($permissions === false || ! is_readable($path)
            || (($mode & 0020) !== 0 && ! is_writable($path))
            || ($permissions & 0007) !== 0) {
            throw new RuntimeException('Shared storage file access is insufficient or insecure.');
        }

        if ($permissionsMatch && ($permissions & 07777) !== $targetMode) {
            throw new RuntimeException('Shared storage file permissions could not be updated.');
        }
    }

    public function assertReadableFile(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Shared storage file is unavailable or unreadable.');
        }
    }

    private function secureNewDirectory(string $path): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        clearstatcache(true, $path);
        $permissions = fileperms($path);
        if ($permissions === false) {
            throw new RuntimeException('Shared storage directory permissions are unavailable.');
        }

        $targetMode = ($permissions & 02000) | 0770;
        if (($permissions & 07777) !== $targetMode && ! chmod($path, $targetMode)) {
            throw new RuntimeException('New shared storage directory permissions could not be set.');
        }
    }

    private function assertDirectoryAccess(string $path, string $access, bool $private = true): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $path);
            $permissions = fileperms($path);
            if ($permissions === false || ($private && (($permissions & 0007) !== 0 || ($permissions & 0070) !== 0070))) {
                throw new RuntimeException('Shared storage directory permissions are insecure.');
            }
            if (! is_executable($path)) {
                throw new RuntimeException('Shared storage directory traversal is not permitted.');
            }
        }

        if (in_array($access, ['read', 'manage'], true) && ! is_readable($path)) {
            throw new RuntimeException('Shared storage directory read access is not permitted.');
        }
        if (in_array($access, ['create', 'manage'], true) && ! is_writable($path)) {
            throw new RuntimeException('Shared storage directory write access is not permitted.');
        }
    }

    private function waitForConcurrentDirectory(string $path, string $access, bool $private = true): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            if (is_link($path)) {
                throw new RuntimeException('Unsafe shared storage directory.');
            }
            try {
                $this->assertDirectoryAccess($path, $access, $private);

                return;
            } catch (RuntimeException $exception) {
                if ($attempt === 9) {
                    throw new RuntimeException('Shared storage directory remained unavailable after concurrent creation.', 0, $exception);
                }
                usleep(10000);
            }
        }
    }

    private function samePath(string $left, string $right): bool
    {
        $left = rtrim($left, DIRECTORY_SEPARATOR);
        $right = rtrim($right, DIRECTORY_SEPARATOR);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }
}
