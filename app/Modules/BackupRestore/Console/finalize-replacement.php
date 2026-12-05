<?php

/** Standalone finalizer: no .env loading, providers, sessions, queues or application bootstrap. */
use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\PrivateFiles;
use App\Modules\BackupRestore\Services\ReplacementRecoveryInstaller;
use App\Modules\BackupRestore\Services\ReplacementFinalizationFailure;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;

require dirname(__DIR__, 4).'/vendor/autoload.php';

try {
    $options = getopt('', [
        'kit:',
        'trusted-result-public-key-file:',
        'trusted-result-key-id:',
        'public-destination:',
        'private-destination:',
        'approve-finalization',
        'help',
    ]);
    if (isset($options['help'])) {
        echo "Usage: php app/Modules/BackupRestore/Console/finalize-replacement.php --kit=PRIVATE_JSON --trusted-result-public-key-file=TRUSTED_PUBLIC_KEY --trusted-result-key-id=KEY_ID --public-destination=EMPTY_ABSOLUTE_DIR --private-destination=EMPTY_ABSOLUTE_DIR --approve-finalization\n";
        exit(0);
    }
    foreach (['kit', 'trusted-result-public-key-file', 'trusted-result-key-id', 'public-destination', 'private-destination'] as $required) {
        if (! is_string($options[$required] ?? null) || $options[$required] === '') {
            throw new RuntimeException;
        }
    }
    if (! array_key_exists('approve-finalization', $options)) {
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
    $privateFiles = $app->make(PrivateFiles::class);
    $privateFiles->assertPrivate($options['kit']);
    if (filesize($options['kit']) > 65536) {
        throw new RuntimeException;
    }
    $kit = json_decode(file_get_contents($options['kit']), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($kit)) {
        throw new RuntimeException;
    }
    if (! is_string($kit['root'] ?? null) || $kit['root'] === '') {
        throw new RuntimeException;
    }
    config(['backup-restore.restore.root' => $kit['root']]);
    $result = $app->make(ReplacementRecoveryInstaller::class)->finalize(
        $kit,
        $options['trusted-result-public-key-file'],
        $options['trusted-result-key-id'],
        $options['public-destination'],
        $options['private-destination'],
    );
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable $failure) {
    if ($failure instanceof ReplacementFinalizationFailure) {
        fwrite(STDERR, 'Finalization outcome: operation='.$failure->operationCode.'; safeguard='.$failure->safeguardCode
            .'. Preserve all destination, stage, rollback, and workspace files; do not rerun finalization. Inspect the operation journal and verify checksums before manual action.'.PHP_EOL);
        exit(1);
    }
    fwrite(STDERR, 'Replacement finalization refused: '.($failure instanceof BackupFailure ? $failure->getMessage() : 'restore_failed').PHP_EOL);
    exit(1);
}
