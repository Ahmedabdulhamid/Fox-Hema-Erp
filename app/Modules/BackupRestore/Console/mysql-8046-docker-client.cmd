@echo off
setlocal EnableExtensions EnableDelayedExpansion

set "CONTAINER=fox-hema-recovery-test-mysql8046"
set "CLIENT=mysql"
set "ARGS="
set "REMOTE_DEFAULTS="
set "RESULT=1"

where docker.exe >nul 2>nul
if errorlevel 1 (
    >&2 echo Recovery client adapter: docker.exe is unavailable.
    goto finish
)

:next
if "%~1"=="" goto invoke
set "ARG=%~1"
if /I "!ARG:~0,16!"=="--defaults-file=" goto copy_defaults_equals
if /I "!ARG!"=="--defaults-file" goto copy_defaults_separate
if /I "!ARG!"=="--local-infile" goto local_infile_separate
set "ARGS=!ARGS! %1"
shift
goto next

:copy_defaults_equals
set "ARG=!ARG:~16!"
goto copy_defaults

:copy_defaults_separate
shift
if "%~1"=="" goto finish
set "ARG=%~1"

:copy_defaults
if defined REMOTE_DEFAULTS (
    >&2 echo Recovery client adapter: multiple defaults files are not allowed.
    goto finish
)
set "REMOTE_DEFAULTS=/tmp/fh-recovery-client-%RANDOM%-%RANDOM%-%RANDOM%.cnf"
docker exec "%CONTAINER%" sh -c "umask 077; if test -e '%REMOTE_DEFAULTS%'; then exit 1; fi" >nul 2>nul
if errorlevel 1 (
    >&2 echo Recovery client adapter: could not reserve a private credential path.
    goto finish
)
docker cp "!ARG!" "%CONTAINER%:%REMOTE_DEFAULTS%" >nul
if errorlevel 1 (
    >&2 echo Recovery client adapter: could not transfer the credential file.
    goto finish
)
docker exec "%CONTAINER%" sed -i -e "/^^host=/d" -e "/^^port=/d" -e "s/^^protocol=.*/protocol=socket/" "%REMOTE_DEFAULTS%" >nul
if errorlevel 1 (
    >&2 echo Recovery client adapter: could not apply the isolated container transport.
    goto finish
)
docker exec "%CONTAINER%" chmod 600 "%REMOTE_DEFAULTS%" >nul
if errorlevel 1 (
    >&2 echo Recovery client adapter: could not protect the credential file.
    goto finish
)
set "ARGS=!ARGS! --defaults-file=%REMOTE_DEFAULTS%"
shift
goto next

:local_infile_separate
shift
if "%~1"=="" goto finish
set "ARG=%~1"
set "ARGS=!ARGS! --local-infile=!ARG!"
shift
goto next

:invoke
docker exec -i "%CONTAINER%" "%CLIENT%" !ARGS!
set "RESULT=!ERRORLEVEL!"

:finish
if defined REMOTE_DEFAULTS docker exec "%CONTAINER%" rm -f -- "%REMOTE_DEFAULTS%" >nul 2>nul
exit /b !RESULT!
