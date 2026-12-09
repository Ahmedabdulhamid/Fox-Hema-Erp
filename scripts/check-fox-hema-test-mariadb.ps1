$ErrorActionPreference = 'Stop'

$credentialFile = 'C:\Users\ahmed\.copilot\session-state\d5aa9411-07f8-4a2e-bb83-bca8674cbcd5\files\fox-hema-isolated-mariadb.credentials.json'
$credential = Get-Content $credentialFile -Raw | ConvertFrom-Json
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$result = & $mysql '-h127.0.0.1' '-P33316' "-u$($credential.username)" "-p$($credential.password)" '-Nse' "SELECT CONCAT(VERSION(),'|',@@port,'|',@@datadir,'|',@@bind_address);"
if ($LASTEXITCODE -ne 0) {
    throw 'Dedicated isolated MariaDB account is not reachable.'
}
$parts = $result.Trim().Split('|')
if ($parts[1] -ne '33316' -or $parts[2] -notmatch 'fox-hema-isolated-mariadb' -or $parts[3].Trim() -ne '127.0.0.1') {
    throw "Unexpected isolated MariaDB identity: $result"
}
Write-Output $result
