<?php

/** Interactive replacement recovery without loading the original application bootstrap or database. */
use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\BackupWorkspace;
use App\Modules\BackupRestore\Services\PrivateFiles;
use App\Modules\BackupRestore\Services\RecoveryDatabase;
use App\Modules\BackupRestore\Services\RecoveryPackageCleanupFailure;
use App\Modules\BackupRestore\Services\RecoveryPackageVerifier;
use App\Modules\BackupRestore\Services\RecoveryResultAuthenticator;
use App\Modules\BackupRestore\Services\RecoveryResultRecorder;
use App\Modules\BackupRestore\Services\RecoveryWorkspace;
use App\Modules\BackupRestore\Services\ReplacementRecoveryInstaller;
use App\Modules\BackupRestore\Services\ReplacementFinalizationFailure;
use App\Modules\BackupRestore\Services\R2Storage;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$ask = static function (string $prompt): ?string {
    fwrite(STDOUT, $prompt.': ');
    $value = fgets(STDIN);
    if ($value === false) {
        return null;
    }
    $value = trim($value);

    return in_array(strtolower($value), ['cancel', 'quit', 'q'], true) ? null : $value;
};
$confirm = static function (string $prompt, string $expected) use ($ask): bool {
    $answer = $ask($prompt.' ['.$expected.'/cancel]');

    return $answer !== null && hash_equals($expected, $answer);
};
$absolutePath = static function (string $path): bool {
    if (PHP_OS_FAMILY !== 'Windows') {
        return str_starts_with($path, '/');
    }

    return preg_match('/\A[A-Za-z]:[\\\\\/]/D', $path) === 1
        || str_starts_with($path, '\\\\')
        || str_starts_with($path, '//');
};
$existingDirectory = static function (string $path) use ($absolutePath): ?string {
    if (! $absolutePath($path)) {
        return null;
    }
    for ($probe = $path; dirname($probe) !== $probe; $probe = dirname($probe)) {
        if (is_link($probe)) {
            return null;
        }
    }
    $resolved = realpath($path);

    return $resolved !== false && is_dir($resolved) && ! is_link($path) ? $resolved : null;
};
$assertRegularFile = static function (string $path, bool $private) use ($absolutePath): array {
    if (! $absolutePath($path) || is_link($path)) {
        throw new BackupFailure('unsafe_path');
    }
    $stat = @lstat($path);
    if (! is_array($stat) || (($stat['mode'] & 0170000) !== 0100000)) {
        throw new BackupFailure('unsafe_path');
    }
    if ($private) {
        app(PrivateFiles::class)->assertPrivate($path);
    }

    return $stat;
};
$loadJson = static function (string $path): array {
    $pathStat = @lstat($path);
    if (! is_array($pathStat) || is_link($path)
        || (($pathStat['mode'] & 0170000) !== 0100000)
        || ($pathStat['size'] ?? 0) > 65536) {
        throw new BackupFailure('restore_identity_mismatch');
    }
    $stream = @fopen($path, 'rb');
    if ($stream === false) {
        throw new BackupFailure('restore_identity_mismatch');
    }
    try {
        $openedStat = fstat($stream);
        if (! is_array($openedStat) || (($openedStat['mode'] & 0170000) !== 0100000)
            || ($openedStat['size'] ?? null) !== ($pathStat['size'] ?? null)
            || (($openedStat['dev'] ?? null) !== ($pathStat['dev'] ?? null))
            || (($openedStat['ino'] ?? null) !== ($pathStat['ino'] ?? null))
            || is_link($path)) {
            throw new BackupFailure('restore_identity_mismatch');
        }
        $contents = stream_get_contents($stream, 65537);
        if (! is_string($contents) || strlen($contents) > 65536) {
            throw new BackupFailure('restore_identity_mismatch');
        }
        $decoded = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new BackupFailure('restore_identity_mismatch');
    } finally {
        fclose($stream);
    }
    if (! is_array($decoded)) {
        throw new BackupFailure('restore_identity_mismatch');
    }

    return $decoded;
};
$diskSpace = static function (string $path) use ($existingDirectory): float|false {
    $directory = $existingDirectory($path);
    if ($directory === null) {
        $directory = $existingDirectory(dirname($path));
    }

    return $directory === null ? false : @disk_free_space($directory);
};

try {
    if (in_array('--help', $argv, true)) {
        echo "Usage: php app/Modules/BackupRestore/Console/recovery-wizard.php\n";
        exit(0);
    }
    if (count($argv) !== 1) {
        throw new RuntimeException;
    }
    $environment = getenv('APP_ENV') ?: 'local';
    if (! in_array($environment, ['local', 'testing'], true)) {
        throw new BackupFailure('restore_disabled');
    }

    $app = new Application(dirname(__DIR__, 4));
    $app->instance('env', $environment);
    $settings = require $app->basePath('config/backup-restore.php');
    $app->instance('config', new Repository(['backup-restore' => $settings, 'filesystems' => ['disks' => [
        'public' => ['root' => $app->storagePath('app/public')],
        'local' => ['root' => $app->storagePath('app/private')],
    ]]]));
    fwrite(STDOUT, "Fox & Hema replacement recovery\nNo live application database or service will be started.\nType cancel at any prompt to stop safely.\n\n");

    $packagePath = $ask('Path to downloaded recovery package TAR');
    $kitPath = $packagePath === null ? null : $ask('Path to existing private recovery kit JSON');
    $packageKeyPath = $kitPath === null ? null : $ask('Path to independently preserved package signing public key (raw 32-byte key)');
    $packageKeyId = $packageKeyPath === null ? null : $ask('Matching package signing key ID');
    $resultPrivateKeyPath = $packageKeyId === null ? null : $ask('Path to separate private recovery-result signing key (raw 64-byte key)');
    $resultPublicKeyPath = $resultPrivateKeyPath === null ? null : $ask('Path to independently preserved matching recovery-result public key');
    $resultKeyId = $resultPublicKeyPath === null ? null : $ask('Recovery-result signing key ID');
    $publicParent = $resultKeyId === null ? null : $ask('Trusted parent directory for replacement public-media destination');
    $publicDestination = $publicParent === null ? null : $ask('Existing empty public-media destination directory');
    $privateParent = $publicDestination === null ? null : $ask('Trusted parent directory for replacement private-media destination');
    $privateDestination = $privateParent === null ? null : $ask('Existing empty private-media destination directory');
    if (in_array(null, [$packagePath, $kitPath, $packageKeyPath, $packageKeyId, $resultPrivateKeyPath, $resultPublicKeyPath, $resultKeyId,
        $publicParent, $publicDestination, $privateParent, $privateDestination], true)) {
        fwrite(STDOUT, "Recovery cancelled. No database was created.\n");
        exit(0);
    }
    foreach ([$packagePath, $kitPath, $packageKeyPath, $resultPrivateKeyPath, $resultPublicKeyPath] as $path) {
        if (! $absolutePath($path)) {
            throw new BackupFailure('unsafe_path');
        }
    }

    $privateFiles = app(PrivateFiles::class);
    $assertRegularFile($kitPath, true);
    $kit = $loadJson($kitPath);
    $packageStat = $assertRegularFile($packagePath, true);
    $privateFiles->assertPrivate($kitPath);
    if (($packageStat['size'] ?? 0) < 1024) {
        throw new BackupFailure('archive_invalid');
    }
    $packageKeyStat = $assertRegularFile($packageKeyPath, false);
    $resultPublicStat = $assertRegularFile($resultPublicKeyPath, false);
    if (($packageKeyStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        || ($resultPublicStat['size'] ?? null) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        throw new BackupFailure('authentication_failed');
    }
    $packagePublicKey = @file_get_contents($packageKeyPath);
    if (! is_string($packagePublicKey) || strlen($packagePublicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        throw new BackupFailure('authentication_failed');
    }
    $resultAuthenticator = app(RecoveryResultAuthenticator::class);
    $resultAuthenticator->assertKeyId($packageKeyId);
    $resultAuthenticator->assertKeyId($resultKeyId);
    $resultAuthenticator->assertPublicKey($resultPublicKeyPath);
    config([
        'backup-restore.package_signing.key_id' => $packageKeyId,
        'backup-restore.package_signing.public_key' => base64_encode($packagePublicKey),
    ]);
    $resultAuthenticator->assertKeyPairMatches($resultPrivateKeyPath, $resultPublicKeyPath);
    $resultAuthenticator->assertCanSign($resultPrivateKeyPath, $resultKeyId);

    foreach (['endpoint', 'bucket', 'prefix', 'operation', 'target', 'root', 'key_id', 'key_file', 'release_id', 'client_binary'] as $field) {
        if (! is_string($kit[$field] ?? null) || $kit[$field] === '') {
            throw new BackupFailure('restore_disabled');
        }
    }
    if (! is_array($kit['database'] ?? null) || ! is_string($kit['database']['host'] ?? null)
        || $kit['database']['host'] !== '127.0.0.1' || ! is_int($kit['database']['port'] ?? null)
        || ! is_string($kit['database']['username'] ?? null) || ! is_string($kit['database']['password'] ?? null)
        || $kit['target'] !== 'fh_recovery_'.$kit['operation']
        || ! preg_match('/\A[a-f0-9]{32}\z/D', $kit['operation'])) {
        throw new BackupFailure('restore_identity_mismatch');
    }
    if (! R2Storage::validEndpoint($kit['endpoint'])
        || ! preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/D', $kit['bucket'])) {
        throw new BackupFailure('restore_identity_mismatch');
    }
    BackupWorkspace::assertRelative($kit['prefix']);
    $privateFiles->assertBackupEncryptionKey($kit['key_file'], config('backup-restore.key_group'));
    if (! is_string($packageKeyId) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $packageKeyId)
        || ! is_string($resultKeyId) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $resultKeyId)) {
        throw new BackupFailure('authentication_failed');
    }

    config([
        'backup-restore.restore.root' => $kit['root'],
        'backup-restore.replacement_media.public_parent' => $publicParent,
        'backup-restore.replacement_media.private_parent' => $privateParent,
    ]);
    RecoveryWorkspace::assertSafeRoot(false);
    $root = rtrim($kit['root'], '\\/');
    $operationWorkspace = $root.DIRECTORY_SEPARATOR.$kit['operation'];
    if (file_exists($operationWorkspace) || is_link($operationWorkspace)) {
        throw new BackupFailure('restore_busy');
    }
    foreach ([[$publicParent, $publicDestination], [$privateParent, $privateDestination]] as [$parentPath, $destinationPath]) {
        $parent = $existingDirectory($parentPath);
        $destination = $existingDirectory($destinationPath);
        if ($parent === null || $destination === null || dirname($destination) !== $parent) {
            throw new BackupFailure('unsafe_path');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $metadata = @lstat($parent);
            if (! is_array($metadata) || (($metadata['mode'] & 0170000) !== 0040000)
                || (($metadata['mode'] & 0022) !== 0) || ! is_writable($parent)) {
                throw new BackupFailure('unsafe_path');
            }
        }
        foreach (new DirectoryIterator($destination) as $entry) {
            if (! $entry->isDot()) {
                throw new BackupFailure('restore_target_unsafe');
            }
        }
    }
    $publicParentResolved = $existingDirectory($publicParent);
    $privateParentResolved = $existingDirectory($privateParent);
    $normalizedPublicParent = str_replace('\\', '/', rtrim($publicParentResolved, '\\/'));
    $normalizedPrivateParent = str_replace('\\', '/', rtrim($privateParentResolved, '\\/'));
    if (PHP_OS_FAMILY === 'Windows') {
        $normalizedPublicParent = strtolower($normalizedPublicParent);
        $normalizedPrivateParent = strtolower($normalizedPrivateParent);
    }
    if ($normalizedPublicParent !== $normalizedPrivateParent
        && (str_starts_with($normalizedPublicParent.'/', $normalizedPrivateParent.'/')
            || str_starts_with($normalizedPrivateParent.'/', $normalizedPublicParent.'/'))) {
        throw new BackupFailure('unsafe_path');
    }

    fwrite(STDOUT, "\nChecking package signature, manifest, and member checksums...\n");
    $package = app(RecoveryPackageVerifier::class)->preflight($packagePath);
    fwrite(STDOUT, "Package authentication passed. Checking isolated target and free space...\n");
    $workspaceParent = dirname($root);
    $requiredBytes = (int) $packageStat['size'] + 5 * (int) config('backup-restore.restore.max_bytes');
    foreach ([
        [$packagePath, $requiredBytes],
        [$root, $requiredBytes],
        [$workspaceParent, $requiredBytes],
        [$publicParentResolved, (int) config('backup-restore.restore.max_bytes')],
        [$privateParentResolved, (int) config('backup-restore.restore.max_bytes')],
    ] as [$path, $minimum]) {
        $free = $diskSpace($path);
        if (! is_float($free) && ! is_int($free) || $free < $minimum) {
            throw new BackupFailure('restore_limit_exceeded');
        }
    }

    $admin = app(RecoveryDatabase::class)->administrator($kit['database']);
    try {
        $serverVersion = (string) $admin->query('SELECT VERSION()')->fetchColumn();
        app(RecoveryDatabase::class)->inspectClient($kit['client_binary'], $serverVersion);
        $exists = $admin->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $exists->execute([$kit['target']]);
        if ((int) $exists->fetchColumn() !== 0) {
            throw new BackupFailure('restore_target_unsafe');
        }
    } finally {
        $admin = null;
    }

    $identity = $package['descriptor']['identity'];
    if (($package['release']['release_id'] ?? null) !== ($kit['release_id'] ?? null)) {
        throw new BackupFailure('restore_identity_mismatch');
    }
    fwrite(STDOUT, "\nReplacement recovery summary\n");
    fwrite(STDOUT, 'Backup reference: '.$identity['run_uuid'].PHP_EOL);
    fwrite(STDOUT, 'Encrypted backup size: '.number_format((int) $identity['size_bytes'])." bytes\n");
    fwrite(STDOUT, 'Replacement target: '.$kit['target'].PHP_EOL);
    fwrite(STDOUT, 'Application release: '.$identity['release_id'].PHP_EOL);
    fwrite(STDOUT, "Package signature and checksums: verified\n");
    if (! $confirm('Type REPLACE to approve isolated replacement recovery', 'REPLACE')) {
        fwrite(STDOUT, "Recovery cancelled. No database was created.\n");
        exit(0);
    }

    $verification = app(RecoveryPackageVerifier::class)->recover(
        $packagePath,
        $kit,
        static fn (array $verifiedPackage, array $findings): array => app(RecoveryResultRecorder::class)->record(
            $kit,
            $verifiedPackage,
            $findings,
            $resultPrivateKeyPath,
            $resultKeyId,
        ),
    );
    fwrite(STDOUT, "\nIsolated recovery verified\n");
    fwrite(STDOUT, 'Database tables verified: '.($verification['tables_verified'] ?? '—').PHP_EOL);
    fwrite(STDOUT, 'Media files verified: '.($verification['files_verified'] ?? '—').PHP_EOL);
    fwrite(STDOUT, "The recovered database and media remain quarantined.\n");
    if (! $confirm('Type FINALIZE to approve media installation into the two selected empty directories', 'FINALIZE')) {
        fwrite(STDOUT, "Finalization cancelled. Verified database and quarantined media were preserved.\n");
        exit(0);
    }

    $finalized = app(ReplacementRecoveryInstaller::class)->finalize(
        $kit,
        $resultPublicKeyPath,
        $resultKeyId,
        $publicDestination,
        $privateDestination,
    );
    fwrite(STDOUT, "\nMedia finalization completed. Application services remain stopped.\n");
    fwrite(STDOUT, 'Installed files: '.$finalized['installed_files'].PHP_EOL);
    fwrite(STDOUT, "Media files are readable by the recovery process identity; verify the application service identity separately if different.\n");
    fwrite(STDOUT, "Next: configure the matching application release, database connection, secrets, and media roots manually.\n");
    fwrite(STDOUT, "Then verify authentication, critical business workflows, database reads, and media reads/uploads before enabling any traffic.\n");
    fwrite(STDOUT, "Disaster recovery readiness is not declared by this wizard.\n");
} catch (RecoveryPackageCleanupFailure $failure) {
    fwrite(STDERR, 'Recovery outcome: recovery='.$failure->recoveryCode.'; package_cleanup='.$failure->cleanupCode.PHP_EOL);
    exit(1);
} catch (ReplacementFinalizationFailure $failure) {
    fwrite(STDERR, 'Finalization outcome: operation='.$failure->operationCode.'; safeguard='.$failure->safeguardCode
        .'. Preserve all destination, stage, rollback, and workspace files; do not rerun finalization. Inspect the operation journal and verify checksums before manual action.'.PHP_EOL);
    exit(1);
} catch (Throwable $failure) {
    fwrite(STDERR, 'Recovery wizard stopped safely: '.($failure instanceof BackupFailure ? $failure->getMessage() : 'restore_failed').PHP_EOL);
    exit(1);
}
