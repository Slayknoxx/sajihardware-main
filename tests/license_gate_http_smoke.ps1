# Starts an isolated server with a temporary data directory and checks the
# licensing API gate, exempt actions, and the license status endpoints.
# Usage: powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\license_gate_http_smoke.ps1

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$ini = Join-Path $root 'php-runtime.ini'
$port = 8012
$base = "http://127.0.0.1:$port/api.php"
$tmp = Join-Path $env:TEMP ('dukani-license-gate-' + [guid]::NewGuid().ToString('N'))
$logDir = Join-Path $env:TEMP 'dukani-license-gate-logs'
New-Item -ItemType Directory -Force -Path $tmp, $logDir | Out-Null
$stdout = Join-Path $logDir 'server.out.log'
$stderr = Join-Path $logDir 'server.err.log'
$failures = 0
$server = $null
$oldDataPath = $env:DUKANI_DATA_PATH
$stateScript = Join-Path $logDir 'set-license-state.php'
$stateTemplate = @'
<?php
require '__ROOT__/lib.php';
init_db();
foreach (array_slice($argv, 1) as $pair) {
    $parts = explode('=', $pair, 2);
    if (count($parts) === 2) {
        settings_set($parts[0], $parts[1]);
    }
}
'@
$stateTemplate.Replace('__ROOT__', $root.Replace('\', '/')) | Set-Content -Path $stateScript -Encoding UTF8

function Assert($name, $condition, $detail = '') {
    if ($condition) { Write-Output "PASS  $name" }
    else { Write-Output "FAIL  $name $detail"; $script:failures++ }
}

function Read-ErrorBody($err) {
    try {
        $stream = $err.Exception.Response.GetResponseStream()
        $reader = New-Object System.IO.StreamReader($stream)
        return $reader.ReadToEnd()
    } catch { return '' }
}

function Set-LicenseSetting([string[]]$pairs) {
    $env:DUKANI_DATA_PATH = $tmp
    try {
        & php -c $ini $stateScript @pairs | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "PHP setting update failed" }
    } finally {
        if ($null -eq $oldDataPath) { Remove-Item Env:DUKANI_DATA_PATH -ErrorAction SilentlyContinue }
        else { $env:DUKANI_DATA_PATH = $oldDataPath }
    }
}

$nowStamp = [DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ss+00:00')
$oldTrialStamp = [DateTime]::UtcNow.AddDays(-20).ToString('yyyy-MM-ddTHH:mm:ss+00:00')

try {
    if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) {
        throw "Port $port is already in use."
    }

    $env:DUKANI_DATA_PATH = $tmp
    try {
        $server = Start-Process -FilePath 'php' `
            -ArgumentList @('-c', $ini, '-S', "127.0.0.1:$port", 'router.php') `
            -WorkingDirectory $root -PassThru -WindowStyle Hidden `
            -RedirectStandardOutput $stdout -RedirectStandardError $stderr
    } finally {
        if ($null -eq $oldDataPath) { Remove-Item Env:DUKANI_DATA_PATH -ErrorAction SilentlyContinue }
        else { $env:DUKANI_DATA_PATH = $oldDataPath }
    }

    $ready = $false
    for ($i = 0; $i -lt 40; $i++) {
        if ($server.HasExited) { break }
        try {
            $health = Invoke-RestMethod -Uri "${base}?action=health" -TimeoutSec 2
            if ($health.ok) { $ready = $true; break }
        } catch {
            Start-Sleep -Milliseconds 250
        }
    }
    if (-not $ready) {
        $details = if (Test-Path $stderr) { Get-Content $stderr -Raw } else { '' }
        throw "Server did not become ready: $details"
    }

    $session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $me = Invoke-RestMethod -Uri "${base}?action=me" -WebSession $session
    Assert 'fresh install starts on a valid trial' ($me.license.state -eq 'trial' -and $me.license.valid -eq $true)

    $loginBody = @{ username = 'admin'; password = 'admin123' } | ConvertTo-Json
    $login = Invoke-RestMethod -Uri "${base}?action=login" -Method Post -Body $loginBody -ContentType 'application/json' -WebSession $session
    $headers = @{ 'X-CSRF-Token' = $login.csrf }
    Assert 'login response includes license' ($login.license.state -eq 'trial' -and $login.license.valid -eq $true)

    $dashboard = Invoke-RestMethod -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'licensed trial can reach dashboard' ($null -ne $dashboard.today)

    # Expired trial blocks regular actions with 402 but leaves exempt actions open.
    Set-LicenseSetting @("trial_started_at=$oldTrialStamp", 'license_clock_tampered=0', "license_last_seen_at=$nowStamp")
    $blockedStatus = 0
    $blockedBody = ''
    try {
        Invoke-WebRequest -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $blockedStatus = 200
    } catch {
        $blockedStatus = [int]$_.Exception.Response.StatusCode
        $blockedBody = Read-ErrorBody $_
    }
    Assert 'expired trial blocks dashboard with 402' ($blockedStatus -eq 402 -and $blockedBody -match 'LICENSE_REQUIRED') "status=$blockedStatus body=$blockedBody"

    $status = Invoke-RestMethod -Uri "${base}?action=license_status" -WebSession $session -Headers $headers
    Assert 'license_status stays reachable while unlicensed' ($status.license.state -eq 'trial_expired' -and $status.license.valid -eq $false)
    $backups = Invoke-RestMethod -Uri "${base}?action=backup_list" -WebSession $session -Headers $headers
    Assert 'backup_list stays reachable while unlicensed' ($null -ne $backups.backups)

    $badKeyStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=license_activate" -Method Post -Body (@{ key = 'not-a-license' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $badKeyStatus = 200
    } catch {
        $badKeyStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'license_activate stays reachable and rejects bad keys' ($badKeyStatus -eq 400) "status=$badKeyStatus"

    # Clock tampering also blocks and explains itself.
    Set-LicenseSetting @("trial_started_at=$nowStamp", 'license_clock_tampered=1', "license_last_seen_at=$nowStamp")
    $clockStatus = 0
    $clockBody = ''
    try {
        Invoke-WebRequest -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $clockStatus = 200
    } catch {
        $clockStatus = [int]$_.Exception.Response.StatusCode
        $clockBody = Read-ErrorBody $_
    }
    Assert 'clock tampering blocks dashboard' ($clockStatus -eq 402 -and $clockBody -match 'clock_tampered') "status=$clockStatus body=$clockBody"

    # Clear the tampered flag and confirm access returns.
    Set-LicenseSetting @("trial_started_at=$nowStamp", 'license_clock_tampered=0', "license_last_seen_at=$nowStamp")
    $restored = Invoke-RestMethod -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'dashboard works again after clock flag is cleared' ($null -ne $restored.today)
} finally {
    if ($server -and -not $server.HasExited) {
        Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue
    }
    if (Test-Path $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue }
    if (Test-Path $stateScript) { Remove-Item -LiteralPath $stateScript -Force -ErrorAction SilentlyContinue }
    if ($null -eq $oldDataPath) { Remove-Item Env:DUKANI_DATA_PATH -ErrorAction SilentlyContinue }
    else { $env:DUKANI_DATA_PATH = $oldDataPath }
}

Write-Output ""
Write-Output "$failures failure(s)"
exit $failures
