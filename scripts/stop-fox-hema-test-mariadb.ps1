$ErrorActionPreference = 'Stop'

$port = 33316
$dataDir = 'C:\Users\ahmed\AppData\Local\Temp\fox-hema-isolated-mariadb'
$pidFile = Join-Path $PSScriptRoot '.fox-hema-test-mariadb.pid'

$listener = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue
if (-not $listener) {
    Remove-Item $pidFile -Force -ErrorAction SilentlyContinue
    Write-Output 'Isolated MariaDB is not listening.'
    exit 0
}
$serverPid = $listener.OwningProcess
$process = Get-CimInstance Win32_Process -Filter "ProcessId=$serverPid"
if ($null -eq $process -or $process.CommandLine -notmatch [regex]::Escape($dataDir)) {
    throw "Refusing to stop PID ${serverPid}: it is not the isolated Fox/Hema MariaDB process."
}
Stop-Process -Id $serverPid
Remove-Item $pidFile -Force -ErrorAction SilentlyContinue
Write-Output "Stopped isolated MariaDB PID $serverPid."
