param(
    [string]$OutDir = (Join-Path (Split-Path -Parent $PSScriptRoot) 'dist'),
    [switch]$SkipSign,
    [string]$CertThumbprint,
    [string]$TimestampUrl = 'http://timestamp.digicert.com',
    [switch]$NoBundlePhp,
    [string]$PhpSource = 'C:\Program Files\PHP\current',
    [string]$IsccPath
)

# Builds the Windows installer:
#   1. compiles the launcher (dukani-pos.exe) and the app icon
#   2. stages the portable build with the bundled PHP runtime
#   3. compiles the Inno Setup installer, signing setup.exe and the uninstaller
#   4. writes SHA256SUMS.txt for the release artifacts
#
# Usage:
#   .\packaging\build-installer.ps1
#   .\packaging\build-installer.ps1 -SkipSign
#   .\packaging\build-installer.ps1 -CertThumbprint ABCD... -TimestampUrl http://timestamp.sectigo.com

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$buildDir = Join-Path $PSScriptRoot 'build'
New-Item -ItemType Directory -Force -Path $buildDir | Out-Null
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$configText = Get-Content -Path (Join-Path $root 'config.php') -Raw
if ($configText -notmatch "define\('APP_VERSION',\s*'([^']+)'\)") {
    throw 'APP_VERSION was not found in config.php.'
}
$version = $Matches[1]
Write-Host "Building Dukani POS $version installer" -ForegroundColor Cyan

# --- icon -------------------------------------------------------------------
$iconPath = Join-Path $buildDir 'dukani-pos.ico'
& (Join-Path $PSScriptRoot 'make-icon.ps1') -OutFile $iconPath
if (-not (Test-Path $iconPath)) {
    throw "Icon generation failed: $iconPath"
}

# --- launcher ---------------------------------------------------------------
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
if (-not (Test-Path $csc)) {
    throw "csc.exe was not found at $csc. The .NET Framework 4 compiler is required."
}
$launcherExe = Join-Path $buildDir 'dukani-pos.exe'
& $csc /nologo /target:winexe /optimize+ /win32icon:$iconPath /out:$launcherExe `
    /reference:System.dll /reference:System.Windows.Forms.dll `
    (Join-Path $PSScriptRoot 'launcher\DukaniPosLauncher.cs')
if ($LASTEXITCODE -ne 0 -or -not (Test-Path $launcherExe)) {
    throw "Launcher compilation failed (csc exit code $LASTEXITCODE)."
}
Write-Host "Compiled $launcherExe"

# --- compiler ---------------------------------------------------------------
if (-not $IsccPath) {
    $candidates = @(
        (Join-Path $env:LOCALAPPDATA 'Programs\Inno Setup 6\ISCC.exe'),
        'C:\Program Files (x86)\Inno Setup 6\ISCC.exe',
        'C:\Program Files\Inno Setup 6\ISCC.exe'
    )
    $IsccPath = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
}
if (-not $IsccPath -or -not (Test-Path $IsccPath)) {
    throw 'Inno Setup 6 was not found. Install it with: winget install --id JRSoftware.InnoSetup --exact'
}

# --- signing certificate ----------------------------------------------------
$certificate = $null
if (-not $SkipSign) {
    if ($CertThumbprint) {
        $certificate = Get-ChildItem -Path "Cert:\CurrentUser\My\$CertThumbprint" -ErrorAction SilentlyContinue
        if (-not $certificate) {
            throw "No certificate with thumbprint $CertThumbprint in Cert:\CurrentUser\My."
        }
    }
    else {
        $certificate = Get-ChildItem -Path Cert:\CurrentUser\My -CodeSigningCert -ErrorAction SilentlyContinue |
            Sort-Object -Property NotAfter -Descending |
            Select-Object -First 1

        if (-not $certificate) {
            Write-Host 'No code-signing certificate found; creating a self-signed development certificate.' -ForegroundColor Yellow
            $certificate = New-SelfSignedCertificate `
                -Type CodeSigningCert `
                -Subject 'CN=Dukani POS (Development), O=Dukani POS, C=KE' `
                -KeyUsage DigitalSignature `
                -KeyExportPolicy NonExportable `
                -NotAfter (Get-Date).AddYears(3) `
                -CertStoreLocation Cert:\CurrentUser\My
        }
    }

    Write-Host ("Signing with: {0} [{1}]" -f $certificate.Subject, $certificate.Thumbprint)
}

# --- staged portable build --------------------------------------------------
$portableArgs = @{
    OutDir      = $OutDir
    PhpSource   = $PhpSource
    LauncherExe = $launcherExe
    IconFile    = $iconPath
}
if (-not $NoBundlePhp) {
    $portableArgs['BundlePhp'] = $true
}
& (Join-Path $PSScriptRoot 'build-portable.ps1') @portableArgs

$stage = Join-Path $OutDir 'Dukani-POS'
if (-not (Test-Path (Join-Path $stage 'dukani-pos.exe'))) {
    throw 'The staged build is missing dukani-pos.exe.'
}

# --- compile installer ------------------------------------------------------
$isccArgs = @(
    "/DAppVersion=$version",
    "/DSourceDir=$stage",
    "/DOutputDir=$OutDir",
    "/DAppIcon=$iconPath"
)

$previousThumbprint = $env:DUKANI_SIGN_THUMBPRINT
$previousTimestamp = $env:DUKANI_SIGN_TIMESTAMP
try {
    if ($certificate) {
        $env:DUKANI_SIGN_THUMBPRINT = $certificate.Thumbprint
        $env:DUKANI_SIGN_TIMESTAMP = $TimestampUrl
        $signTool = Join-Path $PSScriptRoot 'sign-tool.cmd'
        $isccArgs += '/DSignToolName=dukanisign'
        $isccArgs += "/Sdukanisign=`"$signTool `$f`""
    }

    $isccArgs += (Join-Path $PSScriptRoot 'dukani-pos.iss')
    & $IsccPath @isccArgs
    if ($LASTEXITCODE -ne 0) {
        throw "Inno Setup failed with exit code $LASTEXITCODE."
    }
}
finally {
    $env:DUKANI_SIGN_THUMBPRINT = $previousThumbprint
    $env:DUKANI_SIGN_TIMESTAMP = $previousTimestamp
}

$setupExe = Join-Path $OutDir "Dukani-POS-$version-setup.exe"
if (-not (Test-Path $setupExe)) {
    throw "Installer was not created: $setupExe"
}

# --- verify (and repair) the signature --------------------------------------
if ($certificate) {
    $signature = Get-AuthenticodeSignature -FilePath $setupExe
    if ($null -eq $signature.SignerCertificate) {
        Write-Warning 'Inno Setup did not sign setup.exe; signing it now.'
        & (Join-Path $PSScriptRoot 'sign-file.ps1') -File $setupExe -Thumbprint $certificate.Thumbprint -TimestampUrl $TimestampUrl
        $signature = Get-AuthenticodeSignature -FilePath $setupExe
    }

    Write-Host ("Signature: {0} (certificate {1})" -f $signature.Status, $signature.SignerCertificate.Thumbprint)

    # Publish the public certificate so customers can inspect the signature.
    $cerPath = Join-Path $OutDir 'Dukani-POS-code-signing.cer'
    Export-Certificate -Cert $certificate -FilePath $cerPath -Type CERT -Force | Out-Null
    Write-Host "Exported public certificate to $cerPath"
}

# --- checksums --------------------------------------------------------------
$artifacts = @()
$artifacts += Get-ChildItem -Path $OutDir -Filter "Dukani-POS-$version*.zip" -File
$artifacts += Get-ChildItem -Path $OutDir -Filter "Dukani-POS-$version-setup.exe" -File
$artifacts = $artifacts | Sort-Object -Property Name -Unique

$checksumLines = foreach ($artifact in $artifacts) {
    $hash = (Get-FileHash -Path $artifact.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
    "{0}  {1}" -f $hash, $artifact.Name
}

$checksumPath = Join-Path $OutDir 'SHA256SUMS.txt'
Set-Content -Path $checksumPath -Value $checksumLines -Encoding ASCII

Write-Host ''
Write-Host "Release artifacts in $OutDir" -ForegroundColor Green
foreach ($artifact in $artifacts) {
    Write-Host ("  {0,-40} {1,10:N0} bytes" -f $artifact.Name, $artifact.Length)
}
Write-Host "  SHA256SUMS.txt"
Write-Host ''
Get-Content -Path $checksumPath | ForEach-Object { Write-Host "  $_" }
