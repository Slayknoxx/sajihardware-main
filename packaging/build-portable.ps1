param(
    [string]$OutDir = (Join-Path (Split-Path -Parent $PSScriptRoot) 'dist'),
    [switch]$BundlePhp,
    [string]$PhpSource = 'C:\Program Files\PHP\current',
    [string]$LauncherExe,
    [string]$IconFile
)

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$appName = 'Dukani-POS'
$stage = Join-Path $OutDir $appName
$configPath = Join-Path $root 'config.php'

if (-not (Test-Path $configPath)) {
    throw "Run this script from inside the project (config.php not found)."
}

$version = '1.0.0'
$configText = Get-Content $configPath -Raw
if ($configText -match "define\('APP_VERSION',\s*'([^']+)'\)") {
    $version = $Matches[1]
}

Write-Host "Building $appName $version in $stage"
if (Test-Path $stage) {
    Remove-Item -Recurse -Force $stage
}
New-Item -ItemType Directory -Force -Path $stage | Out-Null

$exclude = @('.git', '.opencode', '.vscode', 'dist', 'tests', 'tools', 'packaging', 'data', 'site', 'docs', 'node_modules', '.env', '.env.example', 'php.ini', 'PHASES.MD', 'BACKLOG.md', 'php-conf.d', 'run-site-admin.bat')
Get-ChildItem -Force $root | Where-Object { $exclude -notcontains $_.Name } | ForEach-Object {
    Copy-Item -Path $_.FullName -Destination $stage -Recurse -Force
}

# Never ship local uploaded product/branding images from the build machine.
$stageUploads = Join-Path $stage 'public\uploads'
if (Test-Path $stageUploads) {
    Remove-Item -Recurse -Force $stageUploads
}

$toolsDir = Join-Path $stage 'tools'
New-Item -ItemType Directory -Force -Path $toolsDir | Out-Null
Copy-Item -Path (Join-Path $root 'tools\reset_password.php') -Destination $toolsDir -Force

foreach ($dir in @('data', 'data\backups', 'data\logs', 'public\uploads')) {
    New-Item -ItemType Directory -Force -Path (Join-Path $stage $dir) | Out-Null
}

# Keep the deny-all rule in the packaged data folder (Apache defense in depth).
$dataHtaccess = Join-Path $root 'data\.htaccess'
if (Test-Path $dataHtaccess) {
    Copy-Item -Path $dataHtaccess -Destination (Join-Path $stage 'data\.htaccess') -Force
}

# Strip Python bytecode caches and the repo-only gitignore from the package.
Get-ChildItem -Path $stage -Recurse -Directory -Filter '__pycache__' -ErrorAction SilentlyContinue |
    Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
Remove-Item -Path (Join-Path $stage '.gitignore') -Force -ErrorAction SilentlyContinue

# The compiled launcher and its icon come from packaging\build. They are
# optional so the plain source-only zip can still be produced without csc.
if ($LauncherExe -and (Test-Path $LauncherExe)) {
    Copy-Item -Path $LauncherExe -Destination (Join-Path $stage 'dukani-pos.exe') -Force
}
if ($IconFile -and (Test-Path $IconFile)) {
    Copy-Item -Path $IconFile -Destination (Join-Path $stage 'dukani-pos.ico') -Force
}

if ($BundlePhp) {
    if (-not (Test-Path $PhpSource)) {
        throw "PHP source folder not found: $PhpSource"
    }
    Write-Host "Bundling PHP from $PhpSource"
    Copy-Item -Path $PhpSource -Destination (Join-Path $stage 'php') -Recurse -Force
    $iniPath = Join-Path $stage 'php-runtime.ini'
    (Get-Content $iniPath) -replace '^extension_dir=.*$', 'extension_dir="ext"' | Set-Content -Path $iniPath -Encoding ASCII
}

# Packages log PHP errors next to the data they belong to instead of stderr,
# which is invisible when the launcher starts the server without a console.
$iniPath = Join-Path $stage 'php-runtime.ini'
if (Test-Path $iniPath) {
    $iniText = Get-Content $iniPath -Raw
    if ($iniText -notmatch '(?m)^error_log=') {
        Add-Content -Path $iniPath -Value 'error_log="data/logs/php-error.log"' -Encoding ASCII
    }
}

$launcher = @'
@echo off
setlocal
cd /d "%~dp0"
if exist "%~dp0dukani-pos.exe" (
  start "" "%~dp0dukani-pos.exe"
  exit /b 0
)
if not exist "%~dp0php\php.exe" (
  call "%~dp0run-pos.bat"
  exit /b 0
)
start "Dukani POS Server" /min "%~dp0php\php.exe" -c "%~dp0php-runtime.ini" -S 127.0.0.1:8000 "%~dp0router.php"
timeout /t 2 /nobreak >nul
start "" "http://127.0.0.1:8000"
endlocal
'@
Set-Content -Path (Join-Path $stage 'start-dukani-pos.bat') -Value $launcher -Encoding ASCII

$readme = @"
Dukani POS $version - portable build

1. Double-click dukani-pos.exe (or start-dukani-pos.bat)
2. Your browser opens at http://127.0.0.1:8000
3. Initialize the admin password once:
   - bundled PHP: php\php.exe -c php-runtime.ini tools\reset_password.php --user=admin
   - system PHP:  php -c php-runtime.ini tools\reset_password.php --user=admin
   The command prints a strong temporary password once; sign in with it and
   choose your own password when prompted, then keep it private.

Data is stored in the data folder next to this file. Back it up regularly.
If port 8000 is already in use, the launcher automatically tries 8001-8010.
To stop the server, run dukani-pos.exe --stop (or use the Start Menu shortcut
"Stop Dukani POS Server" when installed).

Licence check-in is optional and keeps working fully offline. To show key
activation automatically in the sales-site admin, create a file named .env
next to dukani-pos.exe containing:
LICENSE_SERVER_URL=https://your-sales-site.example

A one-click Windows installer (Dukani-POS-$version-setup.exe) is built from this
same folder by packaging\build-installer.ps1.
"@
Set-Content -Path (Join-Path $stage 'README-PORTABLE.txt') -Value $readme -Encoding ASCII

$zipName = if ($BundlePhp) { "$appName-$version-with-php.zip" } else { "$appName-$version.zip" }
$zipPath = Join-Path $OutDir $zipName
if (Test-Path $zipPath) {
    Remove-Item -Force $zipPath
}
Compress-Archive -Path (Join-Path $stage '*') -DestinationPath $zipPath -CompressionLevel Optimal
Write-Host "Created $zipPath"

# Record a checksum for release verification.
$hash = (Get-FileHash -Path $zipPath -Algorithm SHA256).Hash.ToLower()
$checksumPath = Join-Path $OutDir 'SHA256SUMS.txt'
$existing = @()
if (Test-Path $checksumPath) {
    $existing = @(Get-Content $checksumPath | Where-Object { $_.Trim() -ne '' -and $_ -notmatch [regex]::Escape($zipName) })
}
$existing += "$hash  $zipName"
Set-Content -Path $checksumPath -Value $existing -Encoding ASCII
Write-Host "SHA256 $hash"
