<#
.SYNOPSIS
  Starts Campus TAB on this Windows PC without Docker, for demos only.

.DESCRIPTION
  Checks what is needed and says exactly what is missing: PHP 8.4 with the
  mongodb extension, Composer, Node 22, MongoDB answering as a replica set,
  and Mailpit. Then, when needed, copies backend/.env from
  backend/.env.native.example, runs composer install, npm install and
  php artisan migrate, and opens each part in its own window:

    API (port 8000), queue worker, scheduler, Reverb (8080),
    school app (5173), console (5174) and Mailpit (8025, SMTP 1025).

  Stop them all with scripts/windows/stop-native.ps1.
  Guide: docs/report/how-to/run-without-docker.md.
  The normal setup is Docker (infra/docker-compose.yml); this changes nothing there.

.PARAMETER SkipInstall
  Do not run composer install or npm install, even when they look needed.
#>
[CmdletBinding()]
param(
    [switch]$SkipInstall
)

# 'Continue', not 'Stop': Windows PowerShell 5.1 turns anything a program
# writes to stderr (composer and npm progress, notices) into an error, and
# 'Stop' would end the script there. Every program's exit code is checked
# below, and the PowerShell commands that matter use -ErrorAction Stop.
$ErrorActionPreference = 'Continue'
$Repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$Backend = Join-Path $Repo 'backend'
$PidFile = Join-Path $env:TEMP 'campus-tab-native.json'
$Missing = New-Object System.Collections.Generic.List[string]

function Write-Step([string]$Text) { Write-Host "==> $Text" -ForegroundColor Cyan }
function Write-Ok([string]$Text) { Write-Host "    OK  $Text" -ForegroundColor Green }
function Add-Missing([string]$Text) { $script:Missing.Add($Text); Write-Host "    NO  $Text" -ForegroundColor Red }

function Test-PortInUse([int]$Port) {
    $listeners = Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue
    return ($null -ne $listeners)
}

# A connection string with its password replaced by ****, for messages
# (an Atlas MONGODB_URI carries the database user's password).
function Hide-Password([string]$Text) {
    if ($null -eq $Text) { return $Text }
    return ($Text -replace '(?<=://[^:/@\s]+:)[^@\s]+(?=@)', '****')
}

function Get-EnvValue([string]$File, [string]$Name) {
    if (-not (Test-Path $File)) { return $null }
    foreach ($line in Get-Content $File) {
        if ($line -match "^\s*$Name\s*=\s*(.*)$") {
            return $Matches[1].Trim().Trim('"')
        }
    }
    return $null
}

if (Test-Path $PidFile) {
    Write-Host "Campus TAB already looks started (found $PidFile). Run scripts\windows\stop-native.ps1 first." -ForegroundColor Yellow
    exit 1
}

# ---------------------------------------------------------------- checks
Write-Step 'Checking what is needed'

# PHP 8.4 with the mongodb extension (and the others Laravel needs).
$php = Get-Command php -ErrorAction SilentlyContinue
if ($null -eq $php) {
    Add-Missing 'PHP 8.4 (x64 Thread Safe) is not on PATH. Install it and add its folder to PATH (guide, step 1).'
} else {
    $phpVersion = (& php -r 'echo PHP_VERSION;')
    if ($phpVersion -notmatch '^8\.4\.') {
        Add-Missing "PHP 8.4 is needed; 'php' on PATH is $phpVersion ($($php.Source))."
    } else {
        Write-Ok "PHP $phpVersion ($($php.Source))"
    }
    # No double quotes inside 'php -r' code: Windows PowerShell 5.1 drops them when it starts php.exe.
    $loaded = (& php -r 'echo implode(chr(44), get_loaded_extensions());').Split(',') | ForEach-Object { $_.ToLower() }
    $needed = @('mongodb', 'mbstring', 'openssl', 'fileinfo', 'curl', 'zip', 'intl')
    $absent = @($needed | Where-Object { $loaded -notcontains $_ })
    if ($absent.Count -gt 0) {
        $ini = (& php -r 'echo php_ini_loaded_file() ?: ''no php.ini loaded'';')
        Add-Missing ("PHP extensions not enabled: " + ($absent -join ', ') + ". Enable them in $ini (guide, step 1; the mongodb DLL must match PHP 8.4 x64 Thread Safe).")
    } else {
        $mongoExt = (& php -r 'echo phpversion(''mongodb'');')
        Write-Ok "PHP extensions, mongodb $mongoExt"
    }
}

# Composer.
if ($null -eq (Get-Command composer -ErrorAction SilentlyContinue)) {
    Add-Missing 'Composer is not on PATH. Install it from https://getcomposer.org/download/ (guide, step 2).'
} else {
    Write-Ok ('Composer ' + ((& composer --version --no-ansi 2>$null) -replace '^Composer version\s+', '' -split ' ')[0])
}

# Node 22.
if ($null -eq (Get-Command node -ErrorAction SilentlyContinue)) {
    Add-Missing 'Node.js 22 is not on PATH. Install Node 22 LTS from https://nodejs.org/ (guide, step 2).'
} else {
    $nodeVersion = (& node -v).TrimStart('v')
    if ([int]($nodeVersion.Split('.')[0]) -lt 22) {
        Add-Missing "Node 22 is needed; 'node' on PATH is $nodeVersion."
    } else {
        Write-Ok "Node $nodeVersion"
        # The locked react-router and jsdom ask for 22.22 or newer; older 22.x runs the dev servers but warns.
        $nodeParts = $nodeVersion.Split('.')
        if ([int]$nodeParts[0] -eq 22 -and [int]$nodeParts[1] -lt 22) {
            Write-Host "    !!  Node 22.22 or newer is recommended (npm warns about some packages on $nodeVersion)." -ForegroundColor Yellow
        }
    }
}

# MongoDB, reachable as a replica set (transactions need one).
$envFile = Join-Path $Backend '.env'
$uri = Get-EnvValue $envFile 'MONGODB_URI'
if ([string]::IsNullOrEmpty($uri)) { $uri = Get-EnvValue (Join-Path $Backend '.env.native.example') 'MONGODB_URI' }
if ($null -ne $php -and $loaded -contains 'mongodb') {
    $probe = Join-Path $env:TEMP 'campus-tab-mongo-probe.php'
    @'
<?php
try {
    $m = new MongoDB\Driver\Manager(getenv('CT_MONGO_URI'), ['serverSelectionTimeoutMS' => 4000]);
    $r = $m->executeCommand('admin', new MongoDB\Driver\Command(['hello' => 1]))->toArray()[0];
    echo isset($r->setName) ? 'rs:' . $r->setName : 'standalone';
} catch (Throwable $e) {
    echo 'down:' . $e->getMessage();
}
'@ | Set-Content -Path $probe -Encoding ascii -ErrorAction Stop
    $env:CT_MONGO_URI = $uri
    $answer = (& php $probe)
    Remove-Item $probe -ErrorAction SilentlyContinue
    Remove-Item Env:\CT_MONGO_URI -ErrorAction SilentlyContinue
    if ($answer -like 'rs:*') {
        Write-Ok "MongoDB replica set '$($answer.Substring(3))'"
    } elseif ($answer -eq 'standalone') {
        Add-Missing "MongoDB answers but is not a replica set. Add 'replication: replSetName: rs0' to mongod.cfg, restart the MongoDB service, then run rs.initiate() in mongosh (guide, step 3)."
    } else {
        Add-Missing ("MongoDB is not reachable at $(Hide-Password $uri). Start the MongoDB service (services.msc), or for Atlas check MONGODB_URI in backend\.env and that Atlas allows this PC's IP address (guide, step 3). " + (Hide-Password ($answer -replace '^down:', '')))
    }
} else {
    Add-Missing 'MongoDB could not be checked: PHP with the mongodb extension comes first.'
}

# Mailpit: already running (port 1025 taken), or mailpit.exe on PATH or in MAILPIT_EXE.
$mailpitExe = $env:MAILPIT_EXE
if ([string]::IsNullOrEmpty($mailpitExe)) {
    $cmd = Get-Command mailpit -ErrorAction SilentlyContinue
    if ($null -ne $cmd) { $mailpitExe = $cmd.Source }
}
$mailpitRunning = (Test-PortInUse 1025) -and (Test-PortInUse 8025)
if ($mailpitRunning) {
    Write-Ok 'Mailpit already running (ports 1025 and 8025)'
} elseif ([string]::IsNullOrEmpty($mailpitExe) -or -not (Test-Path $mailpitExe)) {
    Add-Missing 'Mailpit is not found. Download mailpit-windows-amd64.zip from https://github.com/axllent/mailpit/releases, put mailpit.exe on PATH or set MAILPIT_EXE to its full path (guide, step 4).'
} else {
    Write-Ok "Mailpit ($mailpitExe)"
}

# The ports this setup uses must be free (Docker's Campus TAB uses the same ones).
$ports = @(
    @{ Port = 8000; Name = 'API' }, @{ Port = 8080; Name = 'Reverb' },
    @{ Port = 5173; Name = 'school app' }, @{ Port = 5174; Name = 'console' }
)
foreach ($p in $ports) {
    if (Test-PortInUse $p.Port) {
        Add-Missing "Port $($p.Port) ($($p.Name)) is already in use. If Docker's Campus TAB is running, stop it first: docker compose -f infra\docker-compose.yml stop"
    }
}

if ($Missing.Count -gt 0) {
    Write-Host ''
    Write-Host 'Campus TAB cannot start yet. Missing:' -ForegroundColor Red
    foreach ($m in $Missing) { Write-Host "  - $m" -ForegroundColor Red }
    Write-Host ''
    Write-Host 'PHP, Composer, Node or Mailpit missing? Run .\scripts\windows\setup-native.ps1, then open a new PowerShell.'
    Write-Host 'See docs\report\how-to\run-without-docker.md.'
    exit 1
}

# ---------------------------------------------------------------- setup
Write-Step 'Preparing'

if (-not (Test-Path $envFile)) {
    Copy-Item (Join-Path $Backend '.env.native.example') $envFile -ErrorAction Stop
    Write-Ok 'backend\.env made from backend\.env.native.example'
}
if ((Get-EnvValue $envFile 'APP_ENV') -ne 'local') {
    Write-Host "    APP_ENV in backend\.env must be 'local' for this setup (the 'off' PDF and virus-scan drivers are refused elsewhere)." -ForegroundColor Red
    exit 1
}

Push-Location $Backend
try {
    $lock = Join-Path $Backend 'composer.lock'
    $installed = Join-Path $Backend 'vendor\composer\installed.json'
    if (-not $SkipInstall -and (-not (Test-Path $installed) -or (Get-Item $lock).LastWriteTime -gt (Get-Item $installed).LastWriteTime)) {
        Write-Step 'composer install'
        # Horizon (Docker only) asks for pcntl and posix, which Windows PHP does not have; nothing here uses them.
        & composer install --no-interaction --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix
        if ($LASTEXITCODE -ne 0) { throw 'composer install failed.' }
    } else {
        Write-Ok 'PHP packages up to date'
    }

    if ([string]::IsNullOrEmpty((Get-EnvValue $envFile 'APP_KEY'))) {
        & php artisan key:generate --force
        if ($LASTEXITCODE -ne 0) { throw 'php artisan key:generate failed.' }
    }

    Write-Step 'php artisan migrate'
    & php artisan migrate --force
    if ($LASTEXITCODE -ne 0) { throw 'php artisan migrate failed.' }

    if ([string]::IsNullOrEmpty((Get-EnvValue $envFile 'LICENCE_SIGNING_PUBLIC_KEY'))) {
        Write-Host '    Licence keys are not set yet. Once, run in backend\: php artisan licence:keygen --write (guide, first run).' -ForegroundColor Yellow
    }
} finally {
    Pop-Location
}

$rootLock = Join-Path $Repo 'package-lock.json'
$nodeMarker = Join-Path $Repo 'node_modules\.package-lock.json'
if (-not $SkipInstall -and (-not (Test-Path $nodeMarker) -or (Get-Item $rootLock).LastWriteTime -gt (Get-Item $nodeMarker).LastWriteTime)) {
    Write-Step 'npm install'
    Push-Location $Repo
    try {
        & npm.cmd install --no-audit --no-fund
        if ($LASTEXITCODE -ne 0) { throw 'npm install failed.' }
    } finally {
        Pop-Location
    }
} else {
    Write-Ok 'Node packages up to date'
}

# ---------------------------------------------------------------- start
Write-Step 'Starting, each in its own window'

# npm.cmd, not npm: in PowerShell 'npm' runs npm.ps1, which swallows '--' and the
# --host/--port flags meant for Vite.
$windows = @(
    @{ Title = 'Campus TAB - API (8000)';      Dir = $Backend; Command = 'php artisan serve --host=127.0.0.1 --port=8000' },
    @{ Title = 'Campus TAB - queue worker';    Dir = $Backend; Command = 'php artisan queue:work mongodb --tries=3 --timeout=120' },
    @{ Title = 'Campus TAB - scheduler';       Dir = $Backend; Command = 'php artisan schedule:work' },
    @{ Title = 'Campus TAB - Reverb (8080)';   Dir = $Backend; Command = 'php artisan reverb:start --host=127.0.0.1 --port=8080' },
    @{ Title = 'Campus TAB - school app (5173)'; Dir = $Repo; Command = '$env:VITE_API_PROXY_TARGET = ''http://127.0.0.1:8000''; npm.cmd run dev -w @campus-tab/frontend -- --host 127.0.0.1 --port 5173 --strictPort' },
    @{ Title = 'Campus TAB - console (5174)';  Dir = $Repo; Command = '$env:VITE_API_PROXY_TARGET = ''http://127.0.0.1:8000''; npm.cmd run dev:console -w @campus-tab/frontend -- --host 127.0.0.1 --port 5174 --strictPort' }
)
if (-not $mailpitRunning) {
    $windows += @{ Title = 'Campus TAB - Mailpit (8025)'; Dir = $Repo; Command = "& '$mailpitExe' --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025" }
}

$started = @()
foreach ($w in $windows) {
    $script = "`$Host.UI.RawUI.WindowTitle = '$($w.Title)'; Set-Location -LiteralPath '$($w.Dir)'; $($w.Command)"
    $p = Start-Process -FilePath 'powershell.exe' -ArgumentList @('-NoExit', '-NoProfile', '-Command', $script) -WorkingDirectory $w.Dir -PassThru -ErrorAction Stop
    $started += [pscustomobject]@{ title = $w.Title; pid = $p.Id }
    Write-Ok "$($w.Title) (window process $($p.Id))"
}
$started | ConvertTo-Json | Set-Content -Path $PidFile -Encoding utf8 -ErrorAction Stop

Write-Host ''
Write-Host 'Campus TAB is starting (give it 20 to 30 seconds):' -ForegroundColor Green
Write-Host '  School app   http://127.0.0.1:5173   (school code SUNRISE-BPL after the demo seeder)'
Write-Host '  Console      http://127.0.0.1:5174'
Write-Host '  Mailpit      http://127.0.0.1:8025'
Write-Host '  API          http://127.0.0.1:8000'
Write-Host 'Use 127.0.0.1, not "localhost". Stop everything with scripts\windows\stop-native.ps1.'
