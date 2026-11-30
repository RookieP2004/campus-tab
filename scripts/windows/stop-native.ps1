<#
.SYNOPSIS
  Stops Campus TAB started by scripts/windows/start-native.ps1 (no Docker).

.DESCRIPTION
  Closes every window the start script opened (API, queue worker,
  scheduler, Reverb, school app, console, Mailpit) together with what runs
  inside them (php, node, mailpit), using the list the start script saved
  in %TEMP%\campus-tab-native.json. MongoDB (a Windows service, or Atlas)
  keeps running.
#>
[CmdletBinding()]
param()

$PidFile = Join-Path $env:TEMP 'campus-tab-native.json'

if (-not (Test-Path $PidFile)) {
    Write-Host 'Nothing to stop: Campus TAB was not started with start-native.ps1 (no list of its windows was found).' -ForegroundColor Yellow
    Write-Host 'If its windows are still open, close them by hand.'
    exit 0
}

# Not @(... | ConvertFrom-Json): Windows PowerShell 5.1 passes the whole JSON
# array down the pipeline as one item, and @() would wrap it once more.
$entries = Get-Content $PidFile -Raw | ConvertFrom-Json
$failed = 0
foreach ($entry in $entries) {
    $process = Get-Process -Id $entry.pid -ErrorAction SilentlyContinue
    if ($null -eq $process) {
        Write-Host "    --  $($entry.title): already closed"
        continue
    }
    # /T closes the window and everything started inside it (php, node, mailpit).
    & taskkill.exe /PID $entry.pid /T /F | Out-Null
    if ($LASTEXITCODE -eq 0) {
        Write-Host "    OK  $($entry.title): stopped" -ForegroundColor Green
    } else {
        $failed++
        Write-Host "    NO  $($entry.title): could not be stopped (window process $($entry.pid)); close it by hand." -ForegroundColor Red
    }
}

if ($failed -gt 0) {
    Write-Host "$failed window(s) are still open. The list stays in $PidFile; run this script again after closing them." -ForegroundColor Yellow
    exit 1
}
Remove-Item $PidFile -ErrorAction SilentlyContinue
Write-Host 'Campus TAB is stopped. MongoDB (a Windows service, or Atlas) keeps running.' -ForegroundColor Green
