<#
.SYNOPSIS
    Publish the static marketing site in docs/ to the repository's gh-pages branch.

.DESCRIPTION
    GitHub Pages for Slayknoxx/sajihardware-main is served from the gh-pages
    branch (root). This script builds a throwaway orphan repository from the
    contents of docs/ and force-pushes it, so the branch always mirrors docs/
    exactly — no other project files are published.

    Re-export first if the site changed:

        $env:PHP_INI_SCAN_DIR=""
        php -c .\php-runtime.ini tools\export-static-site.php `
            --url=https://slayknoxx.github.io/sajihardware-main

.EXAMPLE
    powershell -File tools\publish-pages.ps1
#>
[CmdletBinding()]
param(
    [string]$Message = 'Publish static marketing site'
)

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$docs = Join-Path $root 'docs'

if (-not (Test-Path (Join-Path $docs 'index.html'))) {
    throw 'docs/index.html is missing. Run tools\export-static-site.php first.'
}

$origin = (& git -C $root remote get-url origin).Trim()
if (-not $origin) {
    throw "No git 'origin' remote is configured."
}

$temp = Join-Path ([IO.Path]::GetTempPath()) ('dukani-pages-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $temp | Out-Null

try {
    Copy-Item -Recurse -Force (Join-Path $docs '*') $temp

    & git -C $temp init -q
    & git -C $temp checkout -q -b gh-pages
    & git -C $temp add -A
    & git -C $temp -c user.name='Dukani POS' -c user.email='sales@dukanipos.co.ke' commit -q -m $Message
    if ($LASTEXITCODE -ne 0) { throw 'git commit failed.' }

    & git -C $temp push --force $origin gh-pages
    if ($LASTEXITCODE -ne 0) { throw 'git push failed.' }
}
finally {
    # Leave the temporary folder behind on failure for inspection; Windows will
    # clean %TEMP% eventually.
    if ($LASTEXITCODE -eq 0 -and (Test-Path $temp)) {
        Remove-Item -Recurse -Force $temp -ErrorAction SilentlyContinue
    }
}

Write-Host ''
Write-Host 'Published. GitHub needs a few seconds to rebuild:'
Write-Host '  https://slayknoxx.github.io/sajihardware-main/'
