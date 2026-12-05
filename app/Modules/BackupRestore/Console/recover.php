<?php

/** Standalone: no .env loading, providers, sessions, queues or application database boot. */
use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\PrivateFiles;
use App\Modules\BackupRestore\Services\RecoveryPackageVerifier;
use App\Modules\BackupRestore\Services\RecoveryPackageCleanupFailure;
use App\Modules\BackupRestore\Services\RecoveryResultRecorder;
use App\Modules\BackupRestore\Services\StandaloneRecovery;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;

require dirname(__DIR__, 4).'/vendor/autoload.php';

try {
    $options = getopt('', ['kit:', 'descriptor:', 'artifact:', 'package:', 'approve-isolated', 'approve-replacement',
        'result-signing-key-file:', 'result-signing-key-id:', 'help']);
    if (isset($options['help'])) {
        echo "Usage: php app/Modules/BackupRestore/Console/recover.php --kit=PRIVATE_JSON --descriptor=TRUSTED_JSON [--artifact=PRIVATE_FHBK] --approve-isolated\n";
        echo "       php app/Modules/BackupRestore/Console/recover.php --kit=PRIVATE_JSON --package=PRIVATE_TAR --approve-isolated\n";
        echo "       php app/Modules/BackupRestore/Console/recover.php --kit=PRIVATE_JSON --package=PRIVATE_TAR --approve-replacement --result-signing-key-file=PRIVATE_KEY --result-signing-key-id=KEY_ID\n";
        exit(0);
    }
    $hasPackage = array_key_exists('package', $options);
    $hasDescriptor = array_key_exists('descriptor', $options);
    $hasArtifact = array_key_exists('artifact', $options);
    $approveIsolated = array_key_exists('approve-isolated', $options);
    $approveReplacement = array_key_exists('approve-replacement', $options);
    $hasResultSigningKey = array_key_exists('result-signing-key-file', $options);
    $hasResultSigningKeyId = array_key_exists('result-signing-key-id', $options);
    if ($approveIsolated === $approveReplacement || ! is_string($options['kit'] ?? null) || $options['kit'] === ''
        || ($approveReplacement && (! $hasPackage || $hasDescriptor || $hasArtifact
            || ! is_string($options['package']) || $options['package'] === ''
            || ! is_string($options['result-signing-key-file'] ?? null) || $options['result-signing-key-file'] === ''
            || ! is_string($options['result-signing-key-id'] ?? null) || $options['result-signing-key-id'] === ''))
        || ($approveIsolated && ($hasResultSigningKey || $hasResultSigningKeyId))
        || ($hasPackage && (! is_string($options['package']) || $options['package'] === '' || $hasDescriptor || $hasArtifact))
        || (! $hasPackage && (! is_string($options['descriptor'] ?? null) || $options['descriptor'] === ''
            || ($hasArtifact && (! is_string($options['artifact']) || $options['artifact'] === ''))))) {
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
        'public' => ['root' => $app->storagePath('app/public')], 'local' => ['root' => $app->storagePath('app/private')],
    ]]]));
    $app->make(PrivateFiles::class)->assertPrivate($options['kit']);
    if (filesize($options['kit']) > 65536) {
        throw new RuntimeException;
    }
    $kit = json_decode(file_get_contents($options['kit']), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($kit)) {
        throw new RuntimeException;
    }
    if ($approveReplacement) {
        $resultSigningKeyPath = $options['result-signing-key-file'];
        $resultSigningKeyId = $options['result-signing-key-id'];
        $result = $app->make(RecoveryPackageVerifier::class)->recover(
            $options['package'],
            $kit,
            static function (array $package, array $verification) use ($kit, $resultSigningKeyPath, $resultSigningKeyId): array {
                return app(RecoveryResultRecorder::class)->record(
                    $kit,
                    $package,
                    $verification,
                    $resultSigningKeyPath,
                    $resultSigningKeyId,
                );
            },
        );
    } elseif ($hasPackage) {
        $result = $app->make(RecoveryPackageVerifier::class)->recover($options['package'], $kit);
    } else {
        $app->make(PrivateFiles::class)->assertPrivate($options['descriptor']);
        if (filesize($options['descriptor']) > 65536) {
            throw new RuntimeException;
        }
        $descriptor = json_decode(file_get_contents($options['descriptor']), true, flags: JSON_THROW_ON_ERROR);
        $artifact = $options['artifact'] ?? null;
        if ($artifact !== null && ! is_string($artifact)) {
            throw new BackupFailure('restore_identity_mismatch');
        }
        $result = $app->make(StandaloneRecovery::class)->run($kit, $descriptor, $artifact);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $failure) {
    if ($failure instanceof RecoveryPackageCleanupFailure) {
        fwrite(STDERR, 'Recovery outcome: recovery='.$failure->recoveryCode.'; package_cleanup='.$failure->cleanupCode.PHP_EOL);
        exit(1);
    }
    fwrite(STDERR, 'Recovery refused: '.($failure instanceof BackupFailure ? $failure->getMessage() : 'restore_failed').PHP_EOL);
    exit(1);
}
