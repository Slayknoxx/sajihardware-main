$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$ini = Join-Path $root 'php-runtime.ini'
$resetScript = Join-Path $root 'tests\reset_admin.php'
$base = 'http://127.0.0.1:8011/api.php'
$failures = 0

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

# Known starting state.
& php -c $ini $resetScript | Out-Null

try {
    # 1. Security headers on a public endpoint
    $health = Invoke-WebRequest -Uri "${base}?action=health" -UseBasicParsing
    Assert 'health endpoint responds' ($health.StatusCode -eq 200)
    Assert 'CSP header present' ([bool]$health.Headers['Content-Security-Policy'])
    Assert 'nosniff header present' ($health.Headers['X-Content-Type-Options'] -contains 'nosniff')

    # 2. Session + CSRF token issued by /me
    $me = Invoke-RestMethod -Uri "${base}?action=me" -SessionVariable session
    Assert 'me returns csrf token' ([bool]$me.csrf)
    Assert 'me returns version' ([bool]$me.version)
    Assert 'me returns license status' ([bool]$me.license.state -and $null -ne $me.license.valid)

    # 3. Login (exempt from CSRF) and read the returned token
    $loginBody = @{ username = 'admin'; password = 'admin123' } | ConvertTo-Json
    $login = Invoke-RestMethod -Uri "${base}?action=login" -Method Post -Body $loginBody -ContentType 'application/json' -WebSession $session
    Assert 'login returns user' ([bool]$login.user.id)
    Assert 'login returns csrf token' ([bool]$login.csrf)
    Assert 'login returns license status' ([bool]$login.license.state -and $null -ne $login.license.valid)
    $csrf = $login.csrf
    $headers = @{ 'X-CSRF-Token' = $csrf }

    # 3b. License status endpoint and invalid-key rejection
    $licenseStatus = Invoke-RestMethod -Uri "${base}?action=license_status" -WebSession $session -Headers $headers
    Assert 'license_status endpoint responds' ([bool]$licenseStatus.license.state -and [bool]$licenseStatus.version)
    $badLicenseStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=license_activate" -Method Post -Body (@{ key = 'not-a-license' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $badLicenseStatus = 200
    } catch {
        $badLicenseStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'license_activate rejects a malformed key' ($badLicenseStatus -eq 400) "status=$badLicenseStatus"

    # 4. Mutating request without CSRF must be rejected. Use a separate session
    # because -Headers on the main WebRequestSession can persist in PowerShell.
    $noCsrfSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    Invoke-RestMethod -Uri "${base}?action=login" -Method Post -Body $loginBody -ContentType 'application/json' -WebSession $noCsrfSession | Out-Null
    $noCsrfStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $noCsrfSession -UseBasicParsing | Out-Null
        $noCsrfStatus = 200
    } catch {
        $noCsrfStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'request without CSRF is rejected' ($noCsrfStatus -eq 403) "status=$noCsrfStatus"

    # 5. Login proceeds directly to the application without a password-change gate
    $dashboard = Invoke-RestMethod -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'dashboard is available immediately after login' ($null -ne $dashboard.today)

    # 8. Backup listing
    $backups = Invoke-RestMethod -Uri "${base}?action=backup_list" -WebSession $session -Headers $headers
    Assert 'backup_list returns backups' ($backups.backups.Count -gt 0)
    Assert 'backup_list returns auto setting' ($null -ne $backups.auto_enabled)

    # 10. Create and delete a manual backup through the API
    $created = Invoke-RestMethod -Uri "${base}?action=backup" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'manual backup created' ($created.ok -eq $true -and [bool]$created.file)
    $deleteBody = @{ file = $created.file } | ConvertTo-Json
    $deleted = Invoke-RestMethod -Uri "${base}?action=backup_delete" -Method Post -Body $deleteBody -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'manual backup deleted' ($deleted.ok -eq $true)

    # 11. Restore requires the typed confirmation
    $restoreStatus = 0
    try {
        $restoreBody = @{ file = $backups.backups[0].file; confirm = 'NO' } | ConvertTo-Json
        Invoke-WebRequest -Uri "${base}?action=backup_restore" -Method Post -Body $restoreBody -ContentType 'application/json' -WebSession $session -Headers $headers -UseBasicParsing | Out-Null
        $restoreStatus = 200
    } catch {
        $restoreStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'restore rejects missing confirmation' ($restoreStatus -eq 400) "status=$restoreStatus"

    # 12. Path traversal on download is rejected
    $traversalStatus = 0
    try {
        Invoke-WebRequest -Uri "${base}?action=backup_download&file=..%5Cconfig.php" -WebSession $session -UseBasicParsing | Out-Null
        $traversalStatus = 200
    } catch {
        $traversalStatus = [int]$_.Exception.Response.StatusCode
    }
    Assert 'backup download rejects traversal' ($traversalStatus -eq 400 -or $traversalStatus -eq 404) "status=$traversalStatus"

    # 13. Router path traversal (the built-in server does not apply .htaccess)
    $traversalPaths = @(
        'http://127.0.0.1:8011/..%2fconfig.php',
        'http://127.0.0.1:8011/..%2fdata%2fdukani_pos.sqlite3',
        'http://127.0.0.1:8011/..%2ftools%2fkeys%2fprivate.key',
        'http://127.0.0.1:8011/%2e%2e%2fconfig.php',
        'http://127.0.0.1:8011/api/config.php',
        'http://127.0.0.1:8011/api/bootstrap.php',
        'http://127.0.0.1:8011/api/VsculEtims.php'
    )
    foreach ($traversalPath in $traversalPaths) {
        $traversalHttpStatus = 0
        try {
            Invoke-WebRequest -Uri $traversalPath -UseBasicParsing | Out-Null
            $traversalHttpStatus = 200
        } catch {
            $traversalHttpStatus = [int]$_.Exception.Response.StatusCode
        }
        Assert "blocked traversal $traversalPath" ($traversalHttpStatus -eq 404) "status=$traversalHttpStatus"
    }

    # 14. CSV import template and preview (preview never writes)
    $template = Invoke-RestMethod -Uri "${base}?action=import_template&type=products" -WebSession $session -Headers $headers
    Assert 'import template returns csv' ($template.csv -match 'sku' -and $template.csv -match 'selling_price')
    $previewCsv = "sku,name,category,selling_price`nSMOKE-1,Smoke Product,Test,10`n"
    $previewBody = @{ type = 'products'; mode = 'skip'; csv = $previewCsv } | ConvertTo-Json
    $preview = Invoke-RestMethod -Uri "${base}?action=import_preview" -Method Post -Body $previewBody -ContentType 'application/json' -WebSession $session -Headers $headers
    Assert 'import preview counts rows' ($preview.row_count -eq 1 -and $preview.insert -eq 1) "row_count=$($preview.row_count) insert=$($preview.insert)"
    Assert 'import preview has no errors' (@($preview.errors).Count -eq 0)

    # 15. New users and temporary reset passwords must be changed before use
    $resetUsername = 'smoke_reset_' + (Get-Random -Minimum 10000 -Maximum 99999)
    $resetUserId = $null
    try {
        $createBody = @{ username = $resetUsername; full_name = 'Smoke Reset'; password = 'InitialPass123!'; role = 'EMPLOYEE'; branch = 'Main' } | ConvertTo-Json
        Invoke-RestMethod -Uri "${base}?action=create_user" -Method Post -Body $createBody -ContentType 'application/json' -WebSession $session -Headers $headers | Out-Null
        $users = (Invoke-RestMethod -Uri "${base}?action=list&table=users" -WebSession $session -Headers $headers).rows
        $resetUser = $users | Where-Object { $_.username -eq $resetUsername } | Select-Object -First 1
        $resetUserId = $resetUser.id
        Assert 'reset test user created' ($null -ne $resetUserId)

        $resetSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
        $initialLoginBody = @{ username = $resetUsername; password = 'InitialPass123!' } | ConvertTo-Json
        $initialLogin = Invoke-RestMethod -Uri "${base}?action=login" -Method Post -Body $initialLoginBody -ContentType 'application/json' -WebSession $resetSession
        Assert 'reset test user can sign in with the initial password' ($initialLogin.user.username -eq $resetUsername)
        Assert 'new user must change the initial password' ($initialLogin.user.must_change_password -eq $true)
        $employeeHeaders = @{ 'X-CSRF-Token' = $initialLogin.csrf }
        $gateStatus = 0
        $gateBody = ''
        try {
            Invoke-WebRequest -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $resetSession -Headers $employeeHeaders -UseBasicParsing | Out-Null
            $gateStatus = 200
        } catch {
            $gateStatus = [int]$_.Exception.Response.StatusCode
            $gateBody = Read-ErrorBody $_
        }
        Assert 'new user is blocked by the password-change gate' ($gateStatus -eq 403 -and $gateBody -match 'PASSWORD_CHANGE_REQUIRED') "status=$gateStatus body=$gateBody"

        $changed = Invoke-RestMethod -Uri "${base}?action=change_password" -Method Post -Body (@{ current_password = 'InitialPass123!'; new_password = 'EmployeeNewPass123!'; confirm_password = 'EmployeeNewPass123!' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $resetSession -Headers $employeeHeaders
        Assert 'new user can choose a new password' ($changed.ok -eq $true)
        if ($changed.csrf) { $employeeHeaders['X-CSRF-Token'] = $changed.csrf }

        $employeeLicenseStatus = 0
        $employeeLicenseBody = ''
        try {
            Invoke-WebRequest -Uri "${base}?action=license_activate" -Method Post -Body (@{ key = 'not-a-license' } | ConvertTo-Json) -ContentType 'application/json' -WebSession $resetSession -Headers $employeeHeaders -UseBasicParsing | Out-Null
            $employeeLicenseStatus = 200
        } catch {
            $employeeLicenseStatus = [int]$_.Exception.Response.StatusCode
            $employeeLicenseBody = Read-ErrorBody $_
        }
        Assert 'employees cannot activate a license after changing password' ($employeeLicenseStatus -eq 403 -and $employeeLicenseBody -match 'permission') "status=$employeeLicenseStatus body=$employeeLicenseBody"

        $reset = Invoke-RestMethod -Uri "${base}?action=reset_user_password" -Method Post -Body (@{ id = $resetUserId } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers
        Assert 'password reset returns a temporary password' ($reset.temporary_password.Length -ge 10)
        $afterReset = Invoke-RestMethod -Uri "${base}?action=me" -WebSession $resetSession
        Assert 'password reset invalidates the old session' ($null -eq $afterReset.user)

        $tempSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
        $tempLoginBody = @{ username = $resetUsername; password = $reset.temporary_password } | ConvertTo-Json
        $tempLogin = Invoke-RestMethod -Uri "${base}?action=login" -Method Post -Body $tempLoginBody -ContentType 'application/json' -WebSession $tempSession
        Assert 'temporary password works and forces a change' ($tempLogin.user.username -eq $resetUsername -and $tempLogin.user.must_change_password -eq $true)
        $tempGateStatus = 0
        $tempGateBody = ''
        try {
            Invoke-WebRequest -Uri "${base}?action=dashboard" -Method Post -Body '{}' -ContentType 'application/json' -WebSession $tempSession -Headers @{ 'X-CSRF-Token' = $tempLogin.csrf } -UseBasicParsing | Out-Null
            $tempGateStatus = 200
        } catch {
            $tempGateStatus = [int]$_.Exception.Response.StatusCode
            $tempGateBody = Read-ErrorBody $_
        }
        Assert 'temporary password is blocked by the password-change gate' ($tempGateStatus -eq 403 -and $tempGateBody -match 'PASSWORD_CHANGE_REQUIRED') "status=$tempGateStatus body=$tempGateBody"
    } finally {
        if ($resetUserId) {
            try {
                Invoke-RestMethod -Uri "${base}?action=delete_user" -Method Post -Body (@{ id = $resetUserId } | ConvertTo-Json) -ContentType 'application/json' -WebSession $session -Headers $headers | Out-Null
            } catch { }
        }
    }

    # 16. Login throttling (dummy username, leaves the real admin untouched)
    $throttleStatus = 0
    $ghostSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    for ($i = 1; $i -le 6; $i++) {
        $body = @{ username = 'ghost_user'; password = 'wrong' } | ConvertTo-Json
        try {
            Invoke-WebRequest -Uri "${base}?action=login" -Method Post -Body $body -ContentType 'application/json' -WebSession $ghostSession -UseBasicParsing | Out-Null
            $throttleStatus = 200
        } catch {
            $throttleStatus = [int]$_.Exception.Response.StatusCode
        }
    }
    Assert 'repeated failed logins are throttled' ($throttleStatus -eq 429) "status=$throttleStatus"

    # 17. VAT Return CSV export and image upload endpoint
    $vatExport = Invoke-WebRequest -Uri "${base}?action=export_csv&type=vat_return&period=mtd" -WebSession $session -Headers $headers -UseBasicParsing
    Assert 'VAT Return CSV export returns the card rows' ($vatExport.StatusCode -eq 200 -and $vatExport.Content -match 'Taxable Sales \(16%\)' -and $vatExport.Content -match 'VAT Payable to KRA')

    Add-Type -AssemblyName System.Net.Http
    $tmpPng = Join-Path $env:TEMP ('dukani-smoke-' + [guid]::NewGuid().ToString('N') + '.png')
    $pngBytes = [Convert]::FromBase64String('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
    [System.IO.File]::WriteAllBytes($tmpPng, $pngBytes)
    $uploadedFsPath = $null
    try {
        $handler = New-Object System.Net.Http.HttpClientHandler
        $handler.CookieContainer = $session.Cookies
        $client = New-Object System.Net.Http.HttpClient($handler)
        $form = New-Object System.Net.Http.MultipartFormDataContent
        $fileContent = New-Object System.Net.Http.ByteArrayContent(,$pngBytes)
        $fileContent.Headers.ContentType = [System.Net.Http.Headers.MediaTypeHeaderValue]::Parse('image/png')
        $form.Add($fileContent, 'file', 'smoke.png')
        $form.Add((New-Object System.Net.Http.StringContent('products')), 'folder')
        $uploadRequest = New-Object System.Net.Http.HttpRequestMessage([System.Net.Http.HttpMethod]::Post, "${base}?action=upload_image")
        $uploadRequest.Content = $form
        $uploadRequest.Headers.Add('X-CSRF-Token', $csrf)
        $uploadResponse = $client.SendAsync($uploadRequest).Result
        $uploadBody = $uploadResponse.Content.ReadAsStringAsync().Result
        Assert 'image upload endpoint accepts a PNG' ($uploadResponse.IsSuccessStatusCode -and $uploadBody -match '"path":\s*"uploads\\/products\\/') "body=$uploadBody"
        if ($uploadBody -match '"path":\s*"(uploads\\/products\\/[^"]+)"') {
            $uploadedPath = $Matches[1] -replace '\\/', '/'
            $uploadedFsPath = Join-Path $root (($uploadedPath -replace '/', '\') -replace '^', 'public\')
            $photo = Invoke-WebRequest -Uri ("http://127.0.0.1:8011/" + $uploadedPath) -UseBasicParsing
            Assert 'uploaded image is served by the router' ($photo.StatusCode -eq 200 -and $photo.Headers['Content-Type'] -match 'image/png')
        }
        $badForm = New-Object System.Net.Http.MultipartFormDataContent
        $badContent = New-Object System.Net.Http.ByteArrayContent(,[System.Text.Encoding]::UTF8.GetBytes('not an image'))
        $badForm.Add($badContent, 'file', 'evil.png')
        $badForm.Add((New-Object System.Net.Http.StringContent('products')), 'folder')
        $badRequest = New-Object System.Net.Http.HttpRequestMessage([System.Net.Http.HttpMethod]::Post, "${base}?action=upload_image")
        $badRequest.Content = $badForm
        $badRequest.Headers.Add('X-CSRF-Token', $csrf)
        $badResponse = $client.SendAsync($badRequest).Result
        Assert 'upload endpoint rejects a non-image' ([int]$badResponse.StatusCode -eq 400) "status=$([int]$badResponse.StatusCode)"
        $client.Dispose()
    } finally {
        Remove-Item -LiteralPath $tmpPng -ErrorAction SilentlyContinue
        if ($uploadedFsPath -and (Test-Path -LiteralPath $uploadedFsPath)) {
            Remove-Item -LiteralPath $uploadedFsPath -Force -ErrorAction SilentlyContinue
            $uploadDir = Split-Path -Parent $uploadedFsPath
            if ((Test-Path -LiteralPath $uploadDir) -and -not (Get-ChildItem -LiteralPath $uploadDir -Force)) {
                Remove-Item -LiteralPath $uploadDir -Force -ErrorAction SilentlyContinue
            }
            $uploadsRoot = Join-Path $root 'public\uploads'
            if ((Test-Path -LiteralPath $uploadsRoot) -and -not (Get-ChildItem -LiteralPath $uploadsRoot -Force)) {
                Remove-Item -LiteralPath $uploadsRoot -Force -ErrorAction SilentlyContinue
            }
        }
    }

    # 18. Launcher runtime signals (only recorded while the supervisor flag exists)
    $runtimeDir = Join-Path $root 'data\logs'
    $superviseFlag = Join-Path $runtimeDir 'runtime.supervise'
    $heartbeatFile = Join-Path $runtimeDir 'runtime.heartbeat'
    $goodbyeFile = Join-Path $runtimeDir 'runtime.goodbye'
    Remove-Item -LiteralPath $superviseFlag,$heartbeatFile,$goodbyeFile -Force -ErrorAction SilentlyContinue
    try {
        $noSignal = Invoke-RestMethod -Uri "${base}?action=heartbeat" -UseBasicParsing
        Assert 'heartbeat is ignored without the supervisor flag' ($noSignal.ok -and -not (Test-Path -LiteralPath $heartbeatFile))
        New-Item -ItemType Directory -Force -Path $runtimeDir | Out-Null
        Set-Content -LiteralPath $superviseFlag -Value '1' -NoNewline
        $beat = Invoke-RestMethod -Uri "${base}?action=heartbeat" -UseBasicParsing
        Assert 'heartbeat writes a timestamp while supervised' ($beat.ok -and (Test-Path -LiteralPath $heartbeatFile) -and ((Get-Content -LiteralPath $heartbeatFile -Raw) -match '^\d+\.\d+$'))
        $bye = Invoke-RestMethod -Uri "${base}?action=goodbye" -UseBasicParsing
        Assert 'goodbye writes a timestamp while supervised' ($bye.ok -and (Test-Path -LiteralPath $goodbyeFile) -and ((Get-Content -LiteralPath $goodbyeFile -Raw) -match '^\d+\.\d+$'))
    } finally {
        Remove-Item -LiteralPath $superviseFlag,$heartbeatFile,$goodbyeFile -Force -ErrorAction SilentlyContinue
    }
}
finally {
    # Always leave the documented default login in place.
    & php -c $ini $resetScript | Out-Null
}

Write-Output ""
Write-Output "$failures failure(s)"
exit $failures
