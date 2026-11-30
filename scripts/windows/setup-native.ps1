<#
.SYNOPSIS
  Installs what Campus TAB needs to run on this Windows PC without Docker.

.DESCRIPTION
  One-time set-up for the no-Docker demo mode. It installs, skipping
  anything already there:

    - PHP 8.4 x64 (winget PHP.PHP.8.4)
    - the PHP mongodb extension 2.5.9 (from GitHub, SHA-256 checked against
      the release), copied into PHP's ext folder as php_mongodb.dll
    - php.ini with the extensions and limits Campus TAB needs
    - Composer 2 (composer.phar from getcomposer.org, SHA-256 checked, with
      composer.bat next to php.exe; winget has no Composer package)
    - Node.js 22.22 or newer (through NVM for Windows if it manages Node on
      this PC, otherwise winget OpenJS.NodeJS.22)
    - Mailpit (winget axllent.mailpit)

  It checks each one afterwards and lists anything that failed. winget
  verifies the SHA-256 of what it downloads itself.

  MongoDB is not installed here: use MongoDB Atlas, or install MongoDB 8 as
  a replica set by hand (docs/report/how-to/run-without-docker.md, step 3).

  Then start Campus TAB with scripts\windows\start-native.ps1.
#>
[CmdletBinding()]
param()

# 'Continue': Windows PowerShell 5.1 turns what programs write to stderr into
# errors; every program's result is checked below instead.
$ErrorActionPreference = 'Continue'
$ProgressPreference = 'SilentlyContinue'   # Invoke-WebRequest is very slow with its progress bar
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

$MongoExtVersion = '2.5.9'   # the version Docker uses (infra/docker/api/Dockerfile)
$NodeMinimum = [version]'22.22.0'
$Failed = New-Object System.Collections.Generic.List[string]
$Work = Join-Path $env:TEMP ('campus-tab-setup-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force $Work | Out-Null

function Write-Step([string]$Text) { Write-Host "==> $Text" -ForegroundColor Cyan }
function Write-Ok([string]$Text) { Write-Host "    OK  $Text" -ForegroundColor Green }
function Write-Skip([string]$Text) { Write-Host "    --  $Text (already installed)" }
function Add-Failed([string]$Text) { $script:Failed.Add($Text); Write-Host "    NO  $Text" -ForegroundColor Red }

# New installs change PATH in the registry; read it again so this window sees them.
function Update-Path {
    $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
}

function Test-Command([string]$Name) { return ($null -ne (Get-Command $Name -ErrorAction SilentlyContinue)) }

function Install-Winget([string]$Id) {
    & winget install --id $Id --exact --source winget --accept-package-agreements --accept-source-agreements --silent --disable-interactivity
    Update-Path
}

function Get-Sha256([string]$File) { return (Get-FileHash $File -Algorithm SHA256).Hash.ToLower() }

# No double quotes inside 'php -r' code: Windows PowerShell 5.1 drops them when it starts php.exe.
# display_startup_errors=0: otherwise PHP prints "Unable to load dynamic library" to stdout, into the answer.
function Invoke-PhpCode([string]$Code) { return (& php -d display_startup_errors=0 -r $Code 2>$null) }

# ---------------------------------------------------------------- winget
if (-not (Test-Command 'winget')) {
    Write-Host 'winget is not available. Install "App Installer" from the Microsoft Store, open a new PowerShell and run this again.' -ForegroundColor Red
    exit 1
}

# ---------------------------------------------------------------- PHP 8.4
Write-Step 'PHP 8.4'
$phpVersion = if (Test-Command 'php') { Invoke-PhpCode 'echo PHP_VERSION;' } else { $null }
if ($phpVersion -match '^8\.4\.') {
    Write-Skip "PHP $phpVersion"
} else {
    if ($null -ne $phpVersion) { Write-Host "    'php' on PATH is $phpVersion; installing PHP 8.4 as well." -ForegroundColor Yellow }
    Install-Winget 'PHP.PHP.8.4'
    $phpVersion = if (Test-Command 'php') { Invoke-PhpCode 'echo PHP_VERSION;' } else { $null }
}

$phpDir = $null
if ($phpVersion -match '^8\.4\.') {
    $phpExe = Get-Item (Invoke-PhpCode 'echo PHP_BINARY;')
    # winget may put a link to php.exe on PATH; php.ini and ext live next to the real one.
    if ($phpExe.LinkType -and $phpExe.Target) { $phpExe = Get-Item (@($phpExe.Target)[0]) }
    $phpDir = $phpExe.DirectoryName
    Write-Ok "PHP $phpVersion ($phpDir)"
} else {
    Add-Failed "PHP 8.4: not on PATH after winget install PHP.PHP.8.4 (found: $(if ($phpVersion) { $phpVersion } else { 'none' })). Open a new PowerShell and run this again; if it still fails, install it by hand (guide, step 1)."
}

# ---------------------------------------------------------------- php.ini and the mongodb extension
if ($null -ne $phpDir) {
    Write-Step 'php.ini'
    $ini = Join-Path $phpDir 'php.ini'
    if (-not (Test-Path $ini)) {
        Copy-Item (Join-Path $phpDir 'php.ini-development') $ini
        Write-Ok 'php.ini made from php.ini-development'
    }
    $lines = [System.Collections.Generic.List[string]](Get-Content $ini)
    $changed = $false
    function Set-IniLine([string]$Pattern, [string]$Line) {
        for ($i = 0; $i -lt $lines.Count; $i++) {
            if ($lines[$i] -match $Pattern) {
                if ($lines[$i] -ne $Line) { $lines[$i] = $Line; $script:changed = $true }
                return
            }
        }
        $lines.Add($Line); $script:changed = $true
    }
    # An absolute extension_dir: a relative "ext" depends on the folder PHP is started from.
    Set-IniLine '^\s*(extension_dir\s*=|;\s*extension_dir\s*=\s*"ext")' ('extension_dir = "' + (Join-Path $phpDir 'ext') + '"')
    foreach ($ext in 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'sodium', 'sockets', 'zip', 'mongodb') {
        Set-IniLine "^\s*;?\s*extension\s*=\s*(php_)?$ext(\.dll)?\s*$" "extension=$ext"
    }
    Set-IniLine '^\s*;?\s*memory_limit\s*=' 'memory_limit = 512M'
    Set-IniLine '^\s*;?\s*upload_max_filesize\s*=' 'upload_max_filesize = 12M'
    Set-IniLine '^\s*;?\s*post_max_size\s*=' 'post_max_size = 16M'
    if ($changed) {
        Set-Content -Path $ini -Value $lines -Encoding ascii
        Write-Ok "php.ini updated ($ini)"
    } else {
        Write-Skip 'php.ini settings'
    }

    Write-Step "PHP mongodb extension $MongoExtVersion"
    $dll = Join-Path $phpDir 'ext\php_mongodb.dll'
    $current = Invoke-PhpCode 'echo phpversion(''mongodb'');'
    if (-not [string]::IsNullOrEmpty($current)) {
        Write-Skip "mongodb $current"
    } else {
        $ts = if ((Invoke-PhpCode 'echo PHP_ZTS;') -eq '1') { 'ts' } else { 'nts' }
        $asset = "php_mongodb-$MongoExtVersion-8.4-$ts-vs17-x86_64"
        try {
            $release = Invoke-RestMethod "https://api.github.com/repos/mongodb/mongo-php-driver/releases/tags/$MongoExtVersion" -UseBasicParsing
            $entry = $release.assets | Where-Object { $_.name -eq "$asset.zip" }
            if ($null -eq $entry) { throw "the release has no $asset.zip" }
            $expected = ([string]$entry.digest) -replace '^sha256:', ''
            $zip = Join-Path $Work "$asset.zip"
            Invoke-WebRequest $entry.browser_download_url -OutFile $zip -UseBasicParsing
            if ([string]::IsNullOrEmpty($expected) -or (Get-Sha256 $zip) -ne $expected.ToLower()) { throw "$asset.zip does not match the SHA-256 GitHub publishes" }
            Expand-Archive $zip -DestinationPath (Join-Path $Work 'mongodb') -Force
            # The DLL in the zip carries the version in its name; PHP looks for php_mongodb.dll.
            $source = Get-ChildItem (Join-Path $Work 'mongodb') -Recurse -Filter 'php_mongodb*.dll' | Select-Object -First 1
            if ($null -eq $source) { throw "no php_mongodb DLL in $asset.zip" }
            Copy-Item $source.FullName $dll -Force -ErrorAction Stop
            Write-Ok "$($source.Name) copied to $dll"
        } catch {
            Add-Failed "PHP mongodb extension: $($_.Exception.Message). Download $asset.zip from https://github.com/mongodb/mongo-php-driver/releases by hand (guide, step 1)."
        }
    }
    $loaded = (Invoke-PhpCode 'echo implode(chr(44), get_loaded_extensions());') -split ',' | ForEach-Object { $_.ToLower() }
    $absent = @(@('mongodb', 'mbstring', 'openssl', 'fileinfo', 'curl', 'zip', 'intl', 'gd', 'sodium', 'sockets') | Where-Object { $loaded -notcontains $_ })
    if ($absent.Count -gt 0) {
        Add-Failed ("PHP extensions not loading: " + ($absent -join ', ') + ". Run 'php -m' to see PHP's message.")
    } else {
        Write-Ok "PHP extensions load (mongodb $(Invoke-PhpCode 'echo phpversion(''mongodb'');'))"
    }
}

# ---------------------------------------------------------------- Composer
Write-Step 'Composer 2'
if (Test-Command 'composer') {
    Write-Skip ('Composer ' + ((& composer --version --no-ansi 2>$null) -replace '^Composer version\s+', '' -split ' ')[0])
} elseif ($null -eq $phpDir) {
    Add-Failed 'Composer: needs PHP first.'
} else {
    $composerFailed = $false
    try {
        $phar = Join-Path $phpDir 'composer.phar'
        Invoke-WebRequest 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile $phar -UseBasicParsing
        $expected = ((Invoke-WebRequest 'https://getcomposer.org/download/latest-stable/composer.phar.sha256sum' -UseBasicParsing).Content -split '\s+')[0]
        if ((Get-Sha256 $phar) -ne $expected.ToLower()) {
            Remove-Item $phar -ErrorAction SilentlyContinue
            throw 'composer.phar does not match the SHA-256 getcomposer.org publishes'
        }
        Set-Content (Join-Path $phpDir 'composer.bat') '@php "%~dp0composer.phar" %*' -Encoding ascii -ErrorAction Stop
        Update-Path
    } catch {
        $composerFailed = $true
        Add-Failed "Composer: $($_.Exception.Message). Install it from https://getcomposer.org/Composer-Setup.exe (guide, step 2)."
    }
    if (Test-Command 'composer') {
        Write-Ok ('Composer ' + ((& composer --version --no-ansi 2>$null) -replace '^Composer version\s+', '' -split ' ')[0])
    } elseif (-not $composerFailed) {
        Add-Failed 'Composer: not on PATH after installing. Open a new PowerShell and run this again.'
    }
}

# ---------------------------------------------------------------- Node 22.22+
Write-Step "Node.js $NodeMinimum or newer"
function Get-NodeVersion {
    if (-not (Test-Command 'node')) { return $null }
    try { return [version]((& node -v).TrimStart('v')) } catch { return $null }
}
$node = Get-NodeVersion
if ($null -ne $node -and $node -ge $NodeMinimum) {
    Write-Skip "Node $node"
} else {
    if (Test-Command 'nvm') {
        # NVM for Windows manages Node here: a winget Node would sit behind it in PATH.
        try {
            $latest = (Invoke-RestMethod 'https://nodejs.org/dist/index.json' -UseBasicParsing | Where-Object { $_.version -like 'v22.*' } | Select-Object -First 1).version.TrimStart('v')
            & nvm install $latest
            & nvm use $latest
        } catch {
            Write-Host "    Could not find the latest Node 22: $($_.Exception.Message)" -ForegroundColor Yellow
        }
    } else {
        Install-Winget 'OpenJS.NodeJS.22'
    }
    Update-Path
    $node = Get-NodeVersion
    if ($null -ne $node -and $node -ge $NodeMinimum) {
        Write-Ok "Node $node"
    } else {
        Add-Failed "Node.js: $(if ($node) { "'node' is $node" } else { 'not on PATH' }) after installing; $NodeMinimum or newer is needed. Open a new PowerShell and run this again, or install Node 22 LTS from https://nodejs.org/ (guide, step 2)."
    }
}

# ---------------------------------------------------------------- Mailpit
Write-Step 'Mailpit'
$hasMailpit = (Test-Command 'mailpit') -or (-not [string]::IsNullOrEmpty($env:MAILPIT_EXE) -and (Test-Path $env:MAILPIT_EXE))
if ($hasMailpit) {
    Write-Skip 'Mailpit'
} else {
    Install-Winget 'axllent.mailpit'
    if (Test-Command 'mailpit') {
        Write-Ok "Mailpit ($((Get-Command mailpit).Source))"
    } else {
        Add-Failed 'Mailpit: not on PATH after winget install axllent.mailpit. Open a new PowerShell and run this again, or download it by hand (guide, step 4).'
    }
}

Remove-Item $Work -Recurse -Force -ErrorAction SilentlyContinue

# ---------------------------------------------------------------- result
Write-Host ''
if ($Failed.Count -gt 0) {
    Write-Host 'Set-up is NOT complete. These failed:' -ForegroundColor Red
    foreach ($f in $Failed) { Write-Host "  - $f" -ForegroundColor Red }
    Write-Host 'See docs\report\how-to\run-without-docker.md.'
    exit 1
}
Write-Host 'Everything is installed.' -ForegroundColor Green
Write-Host 'Next: the database (MongoDB Atlas in backend\.env, or a local MongoDB replica set, guide step 3),'
Write-Host 'then, in a NEW PowerShell window (so PATH is current): .\scripts\windows\start-native.ps1'
