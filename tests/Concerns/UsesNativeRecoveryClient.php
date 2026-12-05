<?php

namespace Tests\Concerns;

use App\Modules\BackupRestore\Services\PrivateFiles;
use Symfony\Component\Process\Process;

trait UsesNativeRecoveryClient
{
    /** @return array{host: string, port: int, username: string, password: string} */
    protected function recoveryDatabaseSettings(): array
    {
        return [
            'host' => '127.0.0.1',
            'port' => (int) (getenv('TREASURY_TEST_PORT') ?: '33316'),
            'username' => getenv('TREASURY_TEST_USER') ?: 'root',
            'password' => getenv('TREASURY_TEST_PASSWORD') ?: '',
        ];
    }

    protected function recoveryPort(): int
    {
        return $this->recoveryDatabaseSettings()['port'];
    }

    protected function recoveryClientBinary(string $directory): string
    {
        return $this->clientBinary($directory, 'mysql');
    }

    protected function recoveryDumpBinary(string $directory): string
    {
        return $this->clientBinary($directory, 'mysqldump');
    }

    protected function recoveryDump(string $directory, string $database, array $options = []): string
    {
        $settings = $this->recoveryDatabaseSettings();
        $defaults = $directory.'/dump-client.cnf';
        $stream = app(PrivateFiles::class)->create($defaults);
        PrivateFiles::write($stream, "[client]\nprotocol=tcp\nhost=127.0.0.1\nport=".$settings['port']."\nuser=".$settings['username']."\npassword=".$this->optionValue($settings['password'])."\n");
        fclose($stream);

        try {
            $process = new Process([$this->recoveryDumpBinary($directory), '--defaults-file='.$defaults, ...$options, $database]);
            $process->setTimeout(120)->mustRun();

            return $process->getOutput();
        } finally {
            if (is_file($defaults)) {
                app(PrivateFiles::class)->assertPrivate($defaults);
                if (! unlink($defaults)) {
                    throw new \RuntimeException('The isolated native-client defaults file could not be removed.');
                }
            }
        }
    }

    private function clientBinary(string $directory, string $client): string
    {
        $container = getenv('RECOVERY_TEST_MYSQL_CONTAINER');
        if ($container === false || $container === '') {
            $configured = getenv($client === 'mysql' ? 'RECOVERY_TEST_MYSQL_CLIENT' : 'RECOVERY_TEST_MYSQLDUMP');

            return $configured ?: 'C:/xampp/mysql/bin/'.$client.'.exe';
        }
        if (! preg_match('/\A[a-zA-Z0-9_.-]+\z/D', $container)) {
            throw new \LogicException('The isolated MySQL container name is invalid.');
        }
        if ($client === 'mysql' && $container === 'fox-hema-recovery-test-mysql8046') {
            return base_path('app/Modules/BackupRestore/Console/mysql-8046-docker-client.cmd');
        }

        $path = $directory.'/'.$client.'.cmd';
        $stream = app(PrivateFiles::class)->create($path);
        PrivateFiles::write($stream, $this->dockerClientWrapper($container, $client));
        fclose($stream);

        return $path;
    }

    private function dockerClientWrapper(string $container, string $client): string
    {
        return "@echo off\r\n".
            "setlocal EnableExtensions EnableDelayedExpansion\r\n".
            "set \"ARGS=\"\r\n".
            "set \"REMOTE_DEFAULTS=\"\r\n".
            "set \"RESULT=1\"\r\n".
            ":next\r\n".
            "if \"%~1\"==\"\" goto invoke\r\n".
            "set \"ARG=%~1\"\r\n".
            "if /I \"!ARG:~0,16!\"==\"--defaults-file=\" goto copydefaultseq\r\n".
            "if /I \"!ARG!\"==\"--defaults-file\" goto copydefaults\r\n".
            "if /I \"!ARG!\"==\"--local-infile\" goto localinfile\r\n".
            "set \"ARGS=!ARGS! %1\"\r\n".
            "shift\r\n".
            "goto next\r\n".
            ":copydefaultseq\r\n".
            "set \"ARG=!ARG:~16!\"\r\n".
            "goto copydefaultspath\r\n".
            ":copydefaults\r\n".
            "shift\r\n".
            "set \"ARG=%~1\"\r\n".
            ":copydefaultspath\r\n".
            "if defined REMOTE_DEFAULTS goto finish\r\n".
            "set \"REMOTE_DEFAULTS=/tmp/fh-recovery-client-%RANDOM%-%RANDOM%-%RANDOM%.cnf\"\r\n".
            'docker exec '.$container.' sh -c "umask 077; if test -e \'!REMOTE_DEFAULTS!\'; then exit 1; fi" >nul 2>nul'."\r\n".
            "if errorlevel 1 goto finish\r\n".
            'docker cp "!ARG!" '.$container.":!REMOTE_DEFAULTS! >nul\r\n".
            "if errorlevel 1 goto finish\r\n".
            'docker exec '.$container.' sed -i -e "s/^^host=.*/host=host.docker.internal/" "!REMOTE_DEFAULTS!" >nul'."\r\n".
            "if errorlevel 1 goto finish\r\n".
            'docker exec '.$container.' chmod 600 "!REMOTE_DEFAULTS!" >nul'."\r\n".
            "if errorlevel 1 goto finish\r\n".
            "set \"ARGS=!ARGS! --defaults-file=!REMOTE_DEFAULTS!\"\r\n".
            "shift\r\n".
            "goto next\r\n".
            ":localinfile\r\n".
            "shift\r\n".
            "set \"ARG=%~1\"\r\n".
            "set \"ARGS=!ARGS! --local-infile=!ARG!\"\r\n".
            "shift\r\n".
            "goto next\r\n".
            ":invoke\r\n".
            'docker exec -i '.$container.' '.$client." !ARGS!\r\n".
            "set \"RESULT=!ERRORLEVEL!\"\r\n".
            ":finish\r\n".
            'if defined REMOTE_DEFAULTS docker exec '.$container.' rm -f -- "!REMOTE_DEFAULTS!" >nul 2>nul'."\r\n".
            "exit /b !RESULT!\r\n";
    }

    private function optionValue(string $value): string
    {
        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new \LogicException('A test database credential contains a line break.');
        }

        return addcslashes($value, '\\"');
    }
}
