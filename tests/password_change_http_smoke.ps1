# Starts an isolated server with a temporary data directory and checks the
# forced password-change gate, validation, session rotation, and audit trail.
# Usage: powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\password_change_http_smoke.ps1

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$ini = Join-Path $root 'php-runtime.ini'
$port = 8013
$base = "http://127.0.0.1:$port/api.php"
$tmp = Join-Path $env:TEMP ('dukani-password-change-' + [guid]::NewGuid().ToString('N'))
$logDir = Join-Path $env:TEMP 'dukani-password-change-logs'
New-Item -ItemType Directory -Force -Path $tmp, $logDir | Out-Null
$stdout = Join-Path $logDir 'server.out.log'
$stderr = Join-Path $logDir 'server.err.log'
$failures = 0
$server = $null
$oldDataPath = $env:DUKANI_DATA_PATH
$auditScript = Join-Path $logDir 'audit-count.php'
$auditTemplate = @'
<?php
require '__ROOT__/lib.php';
init_db();
echo (int)db()->query("SELECT COUNT(*) FROM audit_logs WHERE actor = 'admin' AND action = 'PASSWORD_CHANGE'")->fetchColumn();
'@
$auditTemplate.Replace('__ROOT__', $root.Replace('\', '/')) | Set-Content -Path $auditScript -Encoding UTF8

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

function SessionCookie($session) {
    $cookie = $session.Cookies.GetCookies([Uri]$base) | Where-Object { $_.Name -eq 'DUKANIPOSID' } | Select-Object -First 1
    if ($cookie) { return $cookie.Value }
    return ''
}

function Post-Json($action, $body, $session, $headers = @{}) {
    return Invoke-RestMethod -Uri "${base}?action=${action}" -Method Post -Body ($body | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers
}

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
    $login = Post-Json 'login' @{ username = 'admin'; password = 'admin123' } $session
    Assert 'default admin login succeeds' ($login.user.username -eq 'admin')
    Assert 'default admin is flagged for forced change' ($login.user.must_change_password -eq $true)
    $headers = @{ 'X-CSRF-Token' = $login.csrf }

    $me = Invoke-RestMethod -Uri "${base}?action=me" -WebSession $session
    Assert 'me reports the forced change flag' ($me.user.must_change_password -eq $true)

    $gateStatus = 0
    $gateBody = ''
    try {
        Invoke-WebRequest -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $gateStatus = 200
    } catch {
        $gateStatus = [int]$_.Exception.Response.StatusCode
        $gateBody = Read-ErrorBody $_
    }
    Assert 'other actions are blocked before the password change' ($gateStatus -eq 403 -and $gateBody -match 'PASSWORD_CHANGE_REQUIRED') "status=$gateStatus body=$gateBody"

    $wrongStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=change_password" -Method Post -Body (@{ current_password = 'WrongCurrent123!'; new_password = 'AdminSecure123!'; confirm_password = 'AdminSecure123!' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $wrongStatus = 200
    } catch {
        $wrongStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'wrong current password is rejected' ($wrongStatus -eq 400) "status=$wrongStatus"

    $shortStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=change_password" -Method Post -Body (@{ current_password = 'admin123'; new_password = 'short'; confirm_password = 'short' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $shortStatus = 200
    } catch {
        $shortStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'short new password is rejected' ($shortStatus -eq 400) "status=$shortStatus"

    $mismatchStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=change_password" -Method Post -Body (@{ current_password = 'admin123'; new_password = 'AdminSecure123!'; confirm_password = 'AdminSecure456!' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $mismatchStatus = 200
    } catch {
        $mismatchStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'mismatched confirmation is rejected' ($mismatchStatus -eq 400) "status=$mismatchStatus"

    $cookieBefore = SessionCookie $session
    $changed = Post-Json 'change_password' @{ current_password = 'admin123'; new_password = 'AdminSecure123!'; confirm_password = 'AdminSecure123!' } $session $headers
    Assert 'valid password change succeeds' ($changed.ok -eq $true)
    if ($changed.csrf) { $headers['X-CSRF-Token'] = $changed.csrf }
    $cookieAfter = SessionCookie $session
    Assert 'password change rotates the session id' ([bool]$cookieBefore -and [bool]$cookieAfter -and $cookieBefore -ne $cookieAfter)

    $meAfter = Invoke-RestMethod -Uri "${base}?action=me" -WebSession $session
    Assert 'session stays signed in after the password change' ($meAfter.user.username -eq 'admin' -and $meAfter.user.must_change_password -eq $false)
    $dashboard = Invoke-RestMethod -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'app actions work after the password change' ($null -ne $dashboard.today)

    $oldLoginStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=login" -Method Post -Body (@{ username = 'admin'; password = 'admin123' } | ConvertTo-Json) -ContentType 'application/json' -WebSession (New-Object Microsoft.PowerShell.Commands.WebRequestSession) -UseBasicParsing | Out-Null
        $oldLoginStatus = 200
    } catch {
        $oldLoginStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'old default password no longer works' ($oldLoginStatus -eq 401) "status=$oldLoginStatus"

    $newSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $newLogin = Post-Json 'login' @{ username = 'admin'; password = 'AdminSecure123!' } $newSession
    Assert 'new password works on the next sign-in' ($newLogin.user.username -eq 'admin' -and $newLogin.user.must_change_password -eq $false)

    $env:DUKANI_DATA_PATH = $tmp
    try {
        $auditCount = (& php -c $ini $auditScript | Out-String).Trim()
    } finally {
        if ($null -eq $oldDataPath) { Remove-Item Env:DUKANI_DATA_PATH -ErrorAction SilentlyContinue }
        else { $env:DUKANI_DATA_PATH = $oldDataPath }
    }
    Assert 'password change is written to the audit trail' ($auditCount -eq '1') "count=$auditCount"
} finally {
    if ($server -and -not $server.HasExited) {
        Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue
    }
    if (Test-Path $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue }
    if (Test-Path $auditScript) { Remove-Item -LiteralPath $auditScript -Force -ErrorAction SilentlyContinue }
    if ($null -eq $oldDataPath) { Remove-Item Env:DUKANI_DATA_PATH -ErrorAction SilentlyContinue }
    else { $env:DUKANI_DATA_PATH = $oldDataPath }
}

Write-Output ""
Write-Output "$failures failure(s)"
exit $failures
