$ErrorActionPreference = 'Stop'

$port = 33316
$dataDir = 'C:\Users\ahmed\AppData\Local\Temp\fox-hema-isolated-mariadb'
$mysqlBin = 'C:\xampp\mysql\bin'
$pidFile = Join-Path $PSScriptRoot '.fox-hema-test-mariadb.pid'

$listener = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue
if ($listener) {
    $process = Get-CimInstance Win32_Process -Filter "ProcessId=$($listener.OwningProcess)"
    if ($null -eq $process -or $process.CommandLine -notmatch [regex]::Escape($dataDir)) {
        throw "Port $port is occupied outside the isolated Fox/Hema data directory."
    }
    Set-Content -Path $pidFile -Value $listener.OwningProcess -NoNewline
    Write-Output "Isolated MariaDB is already running (PID $($listener.OwningProcess), port $port)."
    exit 0
}

if (-not (Test-Path (Join-Path $dataDir 'mysql'))) {
    New-Item -ItemType Directory -Path $dataDir -Force | Out-Null
    & (Join-Path $mysqlBin 'mysql_install_db.exe') '-d' $dataDir '-p' '' '-P' $port '-D' '-s'
    if ($LASTEXITCODE -ne 0) {
        throw 'MariaDB initialization failed.'
    }
}

$process = Start-Process -FilePath (Join-Path $mysqlBin 'mysqld.exe') -ArgumentList @(
    '--console',
    "--datadir=$dataDir",
    "--port=$port",
    '--bind-address=127.0.0.1',
    '--skip-networking=0'
) -PassThru
Set-Content -Path $pidFile -Value $process.Id -NoNewline
Write-Output "Started isolated MariaDB (PID $($process.Id), port $port)."
