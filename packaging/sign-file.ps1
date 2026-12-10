param(
    [Parameter(Mandatory = $true)]
    [string]$File,

    [string]$Thumbprint = $env:DUKANI_SIGN_THUMBPRINT,

    [string]$TimestampUrl = $(if ($env:DUKANI_SIGN_TIMESTAMP) { $env:DUKANI_SIGN_TIMESTAMP } else { 'http://timestamp.digicert.com' })
)

# Signs one file with an Authenticode certificate from the current user's
# personal store. Called by Inno Setup through sign-tool.cmd, and directly by
# build-installer.ps1 for the final setup.exe.

$ErrorActionPreference = 'Stop'

if (-not (Test-Path -LiteralPath $File)) {
    throw "File to sign not found: $File"
}

$certificate = $null
if ($Thumbprint) {
    $certificate = Get-ChildItem -Path "Cert:\CurrentUser\My\$Thumbprint" -ErrorAction SilentlyContinue
} else {
    $certificate = Get-ChildItem -Path Cert:\CurrentUser\My -CodeSigningCert -ErrorAction SilentlyContinue |
        Sort-Object -Property NotAfter -Descending |
        Select-Object -First 1
}

if (-not $certificate) {
    throw 'No code-signing certificate found in Cert:\CurrentUser\My. Run build-installer.ps1 once without -SkipSign to create one.'
}

$signParams = @{
    FilePath      = (Resolve-Path -LiteralPath $File).Path
    Certificate   = $certificate
    HashAlgorithm = 'SHA256'
}

$signature = $null
try {
    $signature = Set-AuthenticodeSignature @signParams -TimestampServer $TimestampUrl -ErrorAction Stop
}
catch {
    Write-Warning "Timestamping failed ($($_.Exception.Message)); signing without a timestamp."
    $signature = Set-AuthenticodeSignature @signParams -ErrorAction Stop
}

if ($null -eq $signature.SignerCertificate) {
    throw "Signing failed for $File : $($signature.Status) $($signature.StatusMessage)"
}

Write-Host ("Signed {0} with {1} [{2}]" -f (Split-Path -Leaf $File), $certificate.Subject, $signature.Status)
