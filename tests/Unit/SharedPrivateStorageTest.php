<?php

namespace Tests\Unit;

use App\Support\SharedPrivateStorage;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

class SharedPrivateStorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'shared-private-storage-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_new_shared_directory_is_created_and_accessible(): void
    {
        $path = (new SharedPrivateStorage)->directory($this->root, 'master-data/imports', 'manage');

        $this->assertDirectoryExists($path);
        $this->assertTrue(is_readable($path));
        $this->assertTrue(is_writable($path));
        if (PHP_OS_FAMILY !== 'Windows') {
            $permissions = fileperms($path);
            $this->assertSame(0770, $permissions & 0777);
            $this->assertSame(0, $permissions & 0007);
        }
    }

    public function test_existing_directory_mode_and_setgid_are_preserved(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX mode and SetGID checks require Linux.');
        }

        $path = $this->root.DIRECTORY_SEPARATOR.'existing';
        mkdir($path, 02770);
        chmod($path, 02770);
        clearstatcache(true, $path);
        $before = fileperms($path) & 07777;

        (new SharedPrivateStorage)->directory($this->root, 'existing', 'manage');

        clearstatcache(true, $path);
        $this->assertSame($before, fileperms($path) & 07777);
        $this->assertNotSame(0, fileperms($path) & 02000);
    }

    public function test_insufficient_shared_access_fails_without_repairing_existing_directory(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission checks require Linux.');
        }

        $path = $this->root.DIRECTORY_SEPARATOR.'restricted';
        mkdir($path, 0500);
        chmod($path, 0500);

        try {
            (new SharedPrivateStorage)->directory($this->root, 'restricted', 'manage');
            $this->fail('Insufficient shared access must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('permissions', strtolower($exception->getMessage()));
        }

        clearstatcache(true, $path);
        $this->assertSame(0500, fileperms($path) & 0777);
    }

    public function test_path_traversal_and_symlink_directories_are_rejected(): void
    {
        $storage = new SharedPrivateStorage;
        try {
            $storage->directory($this->root, '../outside', 'manage');
            $this->fail('Traversal must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unsafe shared storage path.', $exception->getMessage());
        }

        $outside = sys_get_temp_dir().DIRECTORY_SEPARATOR.'shared-private-outside-'.bin2hex(random_bytes(8));
        mkdir($outside, 0700, true);
        $link = $this->root.DIRECTORY_SEPARATOR.'linked';
        try {
            if (! @symlink($outside, $link)) {
                $this->markTestSkipped('The current platform does not allow creating directory symlinks.');
            }
            $this->expectException(RuntimeException::class);
            $storage->directory($this->root, 'linked/child', 'manage');
        } finally {
            $this->removeTree($outside);
        }
    }

    public function test_concurrent_directory_creation_is_race_safe(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('Process creation is unavailable.');
        }

        $autoload = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
        $sharedRoot = $this->root.DIRECTORY_SEPARATOR.'new-root';
        $code = 'require '.var_export($autoload, true).';'
            .'(new \\App\\Support\\SharedPrivateStorage)->directory('
            .var_export($sharedRoot, true).', "concurrent/imports", "manage");';
        $processes = [];

        for ($index = 0; $index < 2; $index++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $code], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $stdout.$stderr);
        }

        $this->assertDirectoryExists($sharedRoot.DIRECTORY_SEPARATOR.'concurrent'.DIRECTORY_SEPARATOR.'imports');
    }

    public function test_file_restriction_is_platform_compatible(): void
    {
        $path = $this->root.DIRECTORY_SEPARATOR.'shared.xlsx';
        file_put_contents($path, 'test');

        (new SharedPrivateStorage)->restrictFile($path);

        $this->assertFileExists($path);
        if (PHP_OS_FAMILY !== 'Windows' && function_exists('posix_geteuid')) {
            clearstatcache(true, $path);
            $this->assertSame(0640, fileperms($path) & 0777);
        }
    }

    private function removeTree(string $path): void
    {
        if (! file_exists($path) && ! is_link($path)) {
            return;
        }
        if (is_link($path) || ! is_dir($path)) {
            unlink($path);

            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            /** @var SplFileInfo $entry */
            $entryPath = $entry->getPathname();
            if ($entry->isLink() || ! $entry->isDir()) {
                unlink($entryPath);
            } else {
                rmdir($entryPath);
            }
        }
        rmdir($path);
    }
}
