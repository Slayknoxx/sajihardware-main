$ErrorActionPreference = 'Stop'

# Role matrix and UI/cache regression smoke test.
# Runs against an already-started server on 127.0.0.1:8011 (see run_http_smoke.ps1).
# Verifies MANAGER and EMPLOYEE page-load API access, denied admin/role actions,
# the employee Returns panel gating, and no-store cache-busted asset delivery.

$root = Split-Path -Parent $PSScriptRoot
$ini = Join-Path $root 'php-runtime.ini'
$resetScript = Join-Path $root 'tests\reset_admin.php'
$base = 'http://127.0.0.1:8011/api.php'
$site = 'http://127.0.0.1:8011'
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

function Invoke-Api {
    param(
        [string]$Method = 'GET',
        [string]$Action,
        [Microsoft.PowerShell.Commands.WebRequestSession]$Session,
        [string]$Csrf = '',
        [object]$Payload = $null,
        [string]$Query = ''
    )
    $uri = "${base}?action=${Action}${Query}"
    $params = @{ Uri = $uri; Method = $Method; WebSession = $Session; UseBasicParsing = $true }
    if ($Csrf) { $params.Headers = @{ 'X-CSRF-Token' = $Csrf } }
    if ($null -ne $Payload) {
        $params.Body = ($Payload | ConvertTo-Json -Depth 10)
        $params.ContentType = 'application/json'
    }
    try {
        $resp = Invoke-WebRequest @params
        return [pscustomobject]@{ Status = [int]$resp.StatusCode; Body = [string]$resp.Content }
    } catch {
        $status = 0
        try { $status = [int]$_.Exception.Response.StatusCode } catch { }
        return [pscustomobject]@{ Status = $status; Body = (Read-ErrorBody $_) }
    }
}

function Get-Json($result) {
    try { return $result.Body | ConvertFrom-Json } catch { return $null }
}

function New-LoginSession([string]$Username, [string]$Password) {
    $session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $result = Invoke-Api -Method POST -Action 'login' -Session $session -Payload @{ username = $Username; password = $Password }
    $json = Get-Json $result
    return [pscustomobject]@{ Session = $session; Result = $result; Json = $json; Csrf = if ($json) { [string]$json.csrf } else { '' } }
}

function Assert-Status($Name, $Result, [int]$Expected) {
    Assert $Name ($Result.Status -eq $Expected) "status=$($Result.Status) body=$($Result.Body)"
}

# Known starting state.
& php -c $ini $resetScript | Out-Null

$managerUser = 'role_mgr_' + (Get-Random -Minimum 10000 -Maximum 99999)
$employeeUser = 'role_emp_' + (Get-Random -Minimum 10000 -Maximum 99999)
$productId = $null
$quoteIds = @()
$backupFile = $null
$managerId = $null
$employeeId = $null

try {
    # Static regression guards for the fixes that are hard to hit from HTTP alone.
    $htmlResponse = Invoke-WebRequest -Uri "${site}/" -UseBasicParsing
    Assert 'HTML is served with no-store cache headers' (($htmlResponse.Headers['Cache-Control'] -join ',') -match 'no-store') "cache-control=$($htmlResponse.Headers['Cache-Control'])"
    Assert 'HTML cache-busts app.js with version + mtime' ($htmlResponse.Content -match 'assets/app\.js\?v=\d+(?:\.\d+)+-\d+')
    Assert 'HTML cache-busts styles.css with version + mtime' ($htmlResponse.Content -match 'assets/styles\.css\?v=\d+(?:\.\d+)+-\d+')
    Assert 'HTML declares a favicon' ($htmlResponse.Content -match 'rel="icon"')
    Assert 'returns panel exists in the sales markup' ($htmlResponse.Content -match 'id="returnsPanel"')

    $jsResponse = Invoke-WebRequest -Uri "${site}/assets/app.js" -UseBasicParsing
    Assert 'app.js is served with no-store cache headers' (($jsResponse.Headers['Cache-Control'] -join ',') -match 'no-store') "cache-control=$($jsResponse.Headers['Cache-Control'])"
    Assert 'app.js gates returns panel to ADMIN/MANAGER' ($jsResponse.Content -match 'function canManageReturns\(\)[\s\S]{0,120}ADMIN[\s\S]{0,60}MANAGER')
    Assert 'app.js hides returns panel for employees' ($jsResponse.Content -match "qs\('#returnsPanel'\)\?\.classList\.toggle\('hidden', !canManageReturns\(\)\)")
    Assert 'app.js skips returns API load for employees' ($jsResponse.Content -match 'if \(canManageReturns\(\)\) panelLoads\.push\(refreshReturnsPanel\(\)\)')

    $cssResponse = Invoke-WebRequest -Uri "${site}/assets/styles.css" -UseBasicParsing
    Assert 'styles.css is served with no-store cache headers' (($cssResponse.Headers['Cache-Control'] -join ',') -match 'no-store') "cache-control=$($cssResponse.Headers['Cache-Control'])"

    $apiSource = Get-Content -LiteralPath (Join-Path $root 'api.php') -Raw
    Assert 'sync_queue list role includes MANAGER' ($apiSource -match "'sync_queue'\s*=>\s*\['ADMIN',\s*'MANAGER'\]")

    # Admin session.
    $admin = New-LoginSession 'admin' 'admin123'
    Assert 'admin login succeeds from known reset state' ($admin.Result.Status -eq 200 -and $admin.Json.user.username -eq 'admin') "status=$($admin.Result.Status) body=$($admin.Result.Body)"
    Assert 'admin does not need a password change after reset helper' ($admin.Json.user.must_change_password -eq $false)
    $adminCsrf = $admin.Csrf
    $adminConfig = Get-Json (Invoke-Api -Action 'admin_settings' -Session $admin.Session -Csrf $adminCsrf)
    $managerCostView = $false
    $employeeCostView = $false
    if ($adminConfig -and $adminConfig.permissions) {
        $mCost = $adminConfig.permissions.MANAGER.PSObject.Properties['cost.view']
        $eCost = $adminConfig.permissions.EMPLOYEE.PSObject.Properties['cost.view']
        if ($mCost) { $managerCostView = [bool]$mCost.Value }
        if ($eCost) { $employeeCostView = [bool]$eCost.Value }
    }

    # Create a product for quotation and cost-visibility tests.
    $sku = 'ROLE-' + (Get-Random -Minimum 10000 -Maximum 99999)
    $productResult = Invoke-Api -Method POST -Action 'save_product' -Session $admin.Session -Csrf $adminCsrf -Payload @{
        sku = $sku; name = 'Role Smoke Product'; category = 'Electronics'; buying_price = '10';
        selling_price = '20'; vat_rate = '0.16'; quantity = '10'; reorder_level = '2'
    }
    $productJson = Get-Json $productResult
    Assert-Status 'admin creates a product for role tests' $productResult 200
    if ($productJson) { $productId = [int]$productJson.id }
    Assert 'role test product has an id' ($productId -gt 0)

    # Create MANAGER and EMPLOYEE accounts.
    $createManager = Invoke-Api -Method POST -Action 'create_user' -Session $admin.Session -Csrf $adminCsrf -Payload @{
        username = $managerUser; full_name = 'Role Manager'; password = 'InitialPass123!'; role = 'MANAGER'; branch = 'Main'
    }
    Assert-Status 'admin creates a MANAGER account' $createManager 200
    $createEmployee = Invoke-Api -Method POST -Action 'create_user' -Session $admin.Session -Csrf $adminCsrf -Payload @{
        username = $employeeUser; full_name = 'Role Employee'; password = 'InitialPass123!'; role = 'EMPLOYEE'; branch = 'Main'
    }
    Assert-Status 'admin creates an EMPLOYEE account' $createEmployee 200

    $users = Get-Json (Invoke-Api -Action 'list' -Session $admin.Session -Csrf $adminCsrf -Query '&table=users')
    if ($users) {
        $mRow = $users.rows | Where-Object { $_.username -eq $managerUser } | Select-Object -First 1
        $eRow = $users.rows | Where-Object { $_.username -eq $employeeUser } | Select-Object -First 1
        if ($mRow) { $managerId = [int]$mRow.id }
        if ($eRow) { $employeeId = [int]$eRow.id }
    }
    Assert 'created role users are listed' ($managerId -gt 0 -and $employeeId -gt 0)

    # Manager login + forced password change.
    $manager = New-LoginSession $managerUser 'InitialPass123!'
    Assert 'manager can sign in with temporary password' ($manager.Result.Status -eq 200 -and $manager.Json.user.must_change_password -eq $true)
    $managerGate = Invoke-Api -Method POST -Action 'dashboard' -Session $manager.Session -Csrf $manager.Csrf -Payload @{}
    Assert 'manager is blocked until temporary password is changed' ($managerGate.Status -eq 403 -and $managerGate.Body -match 'PASSWORD_CHANGE_REQUIRED') "status=$($managerGate.Status) body=$($managerGate.Body)"
    $managerChange = Invoke-Api -Method POST -Action 'change_password' -Session $manager.Session -Csrf $manager.Csrf -Payload @{
        current_password = 'InitialPass123!'; new_password = 'ManagerFinal123!'; confirm_password = 'ManagerFinal123!'
    }
    Assert-Status 'manager can change temporary password' $managerChange 200
    $managerChanged = Get-Json $managerChange
    if ($managerChanged -and $managerChanged.csrf) { $manager.Csrf = [string]$managerChanged.csrf }
    $managerCsrf = $manager.Csrf

    # Employee login + forced password change.
    $employee = New-LoginSession $employeeUser 'InitialPass123!'
    Assert 'employee can sign in with temporary password' ($employee.Result.Status -eq 200 -and $employee.Json.user.must_change_password -eq $true)
    $employeeGate = Invoke-Api -Method POST -Action 'dashboard' -Session $employee.Session -Csrf $employee.Csrf -Payload @{}
    Assert 'employee is blocked until temporary password is changed' ($employeeGate.Status -eq 403 -and $employeeGate.Body -match 'PASSWORD_CHANGE_REQUIRED') "status=$($employeeGate.Status) body=$($employeeGate.Body)"
    $employeeChange = Invoke-Api -Method POST -Action 'change_password' -Session $employee.Session -Csrf $employee.Csrf -Payload @{
        current_password = 'InitialPass123!'; new_password = 'EmployeeFinal123!'; confirm_password = 'EmployeeFinal123!'
    }
    Assert-Status 'employee can change temporary password' $employeeChange 200
    $employeeChanged = Get-Json $employeeChange
    if ($employeeChanged -and $employeeChanged.csrf) { $employee.Csrf = [string]$employeeChanged.csrf }
    $employeeCsrf = $employee.Csrf

    # Manager allowed endpoints (every page loader for MANAGER).
    $today = Get-Date -Format 'yyyy-MM-dd'
    $managerGets = @(
        @('dashboard', '', 'dashboard'),
        @('license_status', '', 'license_status'),
        @('stock_analytics', '', 'stock_analytics'),
        @('receivables', '', 'receivables'),
        @('shift_current', '', 'shift_current'),
        @('shift_history', '', 'shift_history'),
        @('backup_list', '', 'backup_list'),
        @('customer_options', '', 'customer_options'),
        @('import_template', '&type=products', 'import_template'),
        @('export_csv', '&type=products', 'export_csv')
    )
    foreach ($entry in $managerGets) {
        $r = Invoke-Api -Action $entry[0] -Session $manager.Session -Csrf $managerCsrf -Query $entry[1]
        Assert-Status "manager GET $($entry[2]) is allowed" $r 200
    }
    $managerTables = @(
        'products', 'customers', 'suppliers', 'employees', 'branches', 'held_sales',
        'returns', 'expenses', 'cash_transactions', 'quotations', 'purchase_orders',
        'purchase_order_items', 'customer_payments', 'supplier_payments', 'sync_queue',
        'sales', 'sale_items'
    )
    foreach ($table in $managerTables) {
        $r = Invoke-Api -Action 'list' -Session $manager.Session -Csrf $managerCsrf -Query "&table=$table"
        Assert-Status "manager list $table is allowed" $r 200
    }

    $managerPosts = @(
        @('analytics', @{ period = 'mtd' }, 'analytics'),
        @('cash_flow', @{ period = 'mtd'; date = $today }, 'cash_flow'),
        @('retry_sync', @{}, 'retry_sync'),
        @('import_preview', @{ type = 'products'; mode = 'skip'; csv = "sku,name,category,selling_price`nROLE-M-1,Role Import,Test,10`n" }, 'import_preview'),
        @('restock_product', @{ product_id = $productId; quantity = '1'; reference = 'ROLE-M' }, 'restock_product')
    )
    foreach ($entry in $managerPosts) {
        $r = Invoke-Api -Method POST -Action $entry[0] -Session $manager.Session -Csrf $managerCsrf -Payload $entry[1]
        Assert-Status "manager POST $($entry[2]) is allowed" $r 200
    }

    $managerBackup = Invoke-Api -Method POST -Action 'backup' -Session $manager.Session -Csrf $managerCsrf -Payload @{}
    $managerBackupJson = Get-Json $managerBackup
    Assert-Status 'manager can create a manual backup' $managerBackup 200
    if ($managerBackupJson -and $managerBackupJson.file) { $backupFile = [string]$managerBackupJson.file }

    $managerQuote = Invoke-Api -Method POST -Action 'create_quotation' -Session $manager.Session -Csrf $managerCsrf -Payload @{
        customer_name = 'Role Manager Quote'; discount = '0'; cart = @(@{ id = $productId; qty = 1 })
    }
    $managerQuoteJson = Get-Json $managerQuote
    Assert-Status 'manager can create a quotation' $managerQuote 200
    if ($managerQuoteJson -and $managerQuoteJson.id) {
        $quoteIds += [int]$managerQuoteJson.id
        $acceptManagerQuote = Invoke-Api -Method POST -Action 'accept_quotation' -Session $manager.Session -Csrf $managerCsrf -Payload @{ id = [int]$managerQuoteJson.id }
        Assert-Status 'manager can accept a quotation' $acceptManagerQuote 200
    }

    # Manager denied endpoints.
    $managerDeniedGets = @(
        @('admin_settings', '', 'admin_settings'),
        @('system_health', '', 'system_health'),
        @('audit_list', '', 'audit_list'),
        @('list', '&table=users', 'list users'),
        @('list', '&table=audit_logs', 'list audit_logs')
    )
    foreach ($entry in $managerDeniedGets) {
        $r = Invoke-Api -Action $entry[0] -Session $manager.Session -Csrf $managerCsrf -Query $entry[1]
        Assert-Status "manager GET $($entry[2]) is denied" $r 403
    }
    $managerDeniedPosts = @(
        @('save_settings', @{}, 'save_settings'),
        @('save_role_settings', @{}, 'save_role_settings'),
        @('backup_delete', @{ file = 'missing.sqlite3' }, 'backup_delete'),
        @('backup_restore', @{ file = 'missing.sqlite3'; confirm = 'RESTORE' }, 'backup_restore'),
        @('license_activate', @{ key = 'not-a-license' }, 'license_activate'),
        @('license_deactivate', @{}, 'license_deactivate'),
        @('reset_business_data', @{ confirmation = 'RESET BUSINESS DATA' }, 'reset_business_data'),
        @('delete_staff', @{ table = 'employees'; id = 1 }, 'delete_staff'),
        @('delete_user', @{ id = $employeeId }, 'delete_user'),
        @('create_user', @{ username = 'x'; full_name = 'x'; password = 'Password123!'; role = 'EMPLOYEE' }, 'create_user'),
        @('set_user_active', @{ id = $employeeId; active = 0 }, 'set_user_active'),
        @('reset_user_password', @{ id = $employeeId }, 'reset_user_password'),
        @('update_cash_entry', @{}, 'update_cash_entry'),
        @('admin_product_detail', @{}, 'admin_product_detail')
    )
    foreach ($entry in $managerDeniedPosts) {
        $r = Invoke-Api -Method POST -Action $entry[0] -Session $manager.Session -Csrf $managerCsrf -Payload $entry[1]
        Assert-Status "manager POST $($entry[2]) is denied" $r 403
    }

    # Manager product list hides cost (default MANAGER cost.view=false).
    $managerProducts = Invoke-Api -Action 'list' -Session $manager.Session -Csrf $managerCsrf -Query '&table=products'
    $managerProductJson = Get-Json $managerProducts
    $managerProductRow = $null
    if ($managerProductJson -and $managerProductJson.rows) {
        $managerProductRow = $managerProductJson.rows | Where-Object { $_.sku -eq $sku } | Select-Object -First 1
    }
    $managerHasCost = $false
    if ($managerProductRow) { $managerHasCost = $managerProductRow.PSObject.Properties.Name -contains 'buying_price' }
    Assert "manager product list cost visibility follows role setting (cost.view=$managerCostView)" (($managerCostView -and $managerHasCost) -or (-not $managerCostView -and -not $managerHasCost))

    # Employee allowed page-loader endpoints.
    $employeeGets = @(
        @('license_status', '', 'license_status'),
        @('customer_options', '', 'customer_options'),
        @('shift_current', '', 'shift_current'),
        @('list', '&table=products', 'list products'),
        @('list', '&table=held_sales', 'list held_sales'),
        @('list', '&table=quotations', 'list quotations'),
        @('list', '&table=sales', 'list sales')
    )
    foreach ($entry in $employeeGets) {
        $r = Invoke-Api -Action $entry[0] -Session $employee.Session -Csrf $employeeCsrf -Query $entry[1]
        Assert-Status "employee GET $($entry[2]) is allowed" $r 200
    }
    $employeeProducts = Get-Json (Invoke-Api -Action 'list' -Session $employee.Session -Csrf $employeeCsrf -Query '&table=products')
    $employeeProductRow = $null
    if ($employeeProducts -and $employeeProducts.rows) {
        $employeeProductRow = $employeeProducts.rows | Where-Object { $_.sku -eq $sku } | Select-Object -First 1
    }
    $employeeHasCost = $false
    if ($employeeProductRow) { $employeeHasCost = $employeeProductRow.PSObject.Properties.Name -contains 'buying_price' }
    Assert "employee product list returns the product and follows cost.view=$employeeCostView" ($null -ne $employeeProductRow -and (($employeeCostView -and $employeeHasCost) -or (-not $employeeCostView -and -not $employeeHasCost)))

    $employeeShiftOpen = Invoke-Api -Method POST -Action 'shift_open' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ opening_float = '0' }
    Assert-Status 'employee can open a cash shift' $employeeShiftOpen 200
    $employeeShiftClose = Invoke-Api -Method POST -Action 'shift_close' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ cash_declared = '0' }
    Assert-Status 'employee can close their cash shift' $employeeShiftClose 200

    $employeeQuote = Invoke-Api -Method POST -Action 'create_quotation' -Session $employee.Session -Csrf $employeeCsrf -Payload @{
        customer_name = 'Role Employee Quote'; discount = '0'; cart = @(@{ id = $productId; qty = 1 })
    }
    $employeeQuoteJson = Get-Json $employeeQuote
    Assert-Status 'employee can create a quotation' $employeeQuote 200
    if ($employeeQuoteJson -and $employeeQuoteJson.id) {
        $employeeQuoteId = [int]$employeeQuoteJson.id
        $quoteIds += $employeeQuoteId
        $employeeQuoteDetail = Invoke-Api -Action 'quotation_detail' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$employeeQuoteId"
        Assert-Status 'employee can read a quotation detail' $employeeQuoteDetail 200
        $employeeAccept = Invoke-Api -Method POST -Action 'accept_quotation' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ id = $employeeQuoteId }
        Assert-Status 'employee can accept a quotation' $employeeAccept 200
        $employeeUpdateQuote = Invoke-Api -Method POST -Action 'update_quotation' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ id = $employeeQuoteId; customer_name = 'Changed' }
        Assert-Status 'employee cannot edit a quotation' $employeeUpdateQuote 403
    }

    # Employee denied endpoints.
    $employeeDeniedGets = @(
        @('list', '&table=returns', 'list returns'),
        @('list', '&table=customers', 'list customers'),
        @('list', '&table=suppliers', 'list suppliers'),
        @('list', '&table=employees', 'list employees'),
        @('list', '&table=branches', 'list branches'),
        @('list', '&table=expenses', 'list expenses'),
        @('list', '&table=cash_transactions', 'list cash_transactions'),
        @('list', '&table=sync_queue', 'list sync_queue'),
        @('list', '&table=purchase_orders', 'list purchase_orders'),
        @('list', '&table=sale_items', 'list sale_items'),
        @('list', '&table=users', 'list users'),
        @('list', '&table=audit_logs', 'list audit_logs'),
        @('admin_settings', '', 'admin_settings'),
        @('system_health', '', 'system_health'),
        @('audit_list', '', 'audit_list'),
        @('stock_analytics', '', 'stock_analytics'),
        @('receivables', '', 'receivables'),
        @('sale_lookup', '&receipt=NOPE', 'sale_lookup'),
        @('shift_history', '', 'shift_history'),
        @('backup_list', '', 'backup_list'),
        @('backup_download', '&file=missing.sqlite3', 'backup_download'),
        @('import_template', '&type=products', 'import_template'),
        @('export_csv', '&type=products', 'export_csv'),
        @('po_detail', '&id=1', 'po_detail'),
        @('admin_product_detail', '&id=1', 'admin_product_detail'),
        @('stock_movements', '', 'stock_movements')
    )
    foreach ($entry in $employeeDeniedGets) {
        $r = Invoke-Api -Action $entry[0] -Session $employee.Session -Csrf $employeeCsrf -Query $entry[1]
        Assert-Status "employee GET $($entry[2]) is denied" $r 403
    }
    $employeeDeniedPosts = @(
        @('analytics', @{ period = 'mtd' }, 'analytics'),
        @('cash_flow', @{ period = 'mtd'; date = $today }, 'cash_flow'),
        @('create_return', @{}, 'create_return'),
        @('create_customer_payment', @{}, 'create_customer_payment'),
        @('create_supplier_payment', @{}, 'create_supplier_payment'),
        @('create_purchase_order', @{}, 'create_purchase_order'),
        @('receive_purchase_order', @{}, 'receive_purchase_order'),
        @('cancel_purchase_order', @{}, 'cancel_purchase_order'),
        @('update_person', @{}, 'update_person'),
        @('update_staff', @{}, 'update_staff'),
        @('delete_staff', @{}, 'delete_staff'),
        @('update_cash_entry', @{}, 'update_cash_entry'),
        @('save_settings', @{}, 'save_settings'),
        @('save_role_settings', @{}, 'save_role_settings'),
        @('backup', @{}, 'backup'),
        @('backup_delete', @{}, 'backup_delete'),
        @('backup_restore', @{}, 'backup_restore'),
        @('upload_image', @{}, 'upload_image'),
        @('import_preview', @{}, 'import_preview'),
        @('import_commit', @{}, 'import_commit'),
        @('save_product', @{}, 'save_product'),
        @('update_product', @{}, 'update_product'),
        @('delete_product', @{}, 'delete_product'),
        @('restock_product', @{}, 'restock_product'),
        @('create_supplier', @{}, 'create_supplier'),
        @('save_simple', @{ name = 'x' }, 'save_simple'),
        @('create_user', @{}, 'create_user'),
        @('set_user_active', @{}, 'set_user_active'),
        @('delete_user', @{}, 'delete_user'),
        @('reset_user_password', @{}, 'reset_user_password'),
        @('license_activate', @{}, 'license_activate'),
        @('license_deactivate', @{}, 'license_deactivate'),
        @('reset_business_data', @{}, 'reset_business_data'),
        @('retry_sync', @{}, 'retry_sync'),
        @('admin_update_product', @{}, 'admin_update_product')
    )
    foreach ($entry in $employeeDeniedPosts) {
        $query = ''
        if ($entry[0] -eq 'save_simple') { $query = '&table=customers' }
        $r = Invoke-Api -Method POST -Action $entry[0] -Session $employee.Session -Csrf $employeeCsrf -Payload $entry[1] -Query $query
        Assert-Status "employee POST $($entry[2]) is denied" $r 403
    }
}
finally {
    # Clean up only the records created by this test.
    try {
        if (Test-Path function:Get-Json) {
            $adminCleanup = New-LoginSession 'admin' 'admin123'
            if ($adminCleanup.Result.Status -eq 200) {
                $csrf = $adminCleanup.Csrf
                foreach ($quoteId in $quoteIds) {
                    Invoke-Api -Method POST -Action 'delete_quotation' -Session $adminCleanup.Session -Csrf $csrf -Payload @{ id = $quoteId } | Out-Null
                }
                if ($productId) {
                    Invoke-Api -Method POST -Action 'delete_product' -Session $adminCleanup.Session -Csrf $csrf -Payload @{ id = $productId } | Out-Null
                }
                if ($backupFile) {
                    Invoke-Api -Method POST -Action 'backup_delete' -Session $adminCleanup.Session -Csrf $csrf -Payload @{ file = $backupFile } | Out-Null
                }
                $testUserIds = @($employeeId, $managerId) | Where-Object { $_ }
                if ($testUserIds) {
                    # Closed test shifts still reference the user row; remove only the
                    # shifts belonging to the freshly created test accounts.
                    $idList = ($testUserIds | ForEach-Object { [int]$_ }) -join ','
                    $cleanupPhp = "require '" + ($root -replace '\\', '/') + "/lib.php'; init_db(); db()->exec('DELETE FROM cash_shifts WHERE opened_by IN ($idList)');"
                    & php -c $ini -r $cleanupPhp | Out-Null
                }
                foreach ($uid in $testUserIds) {
                    Invoke-Api -Method POST -Action 'delete_user' -Session $adminCleanup.Session -Csrf $csrf -Payload @{ id = $uid } | Out-Null
                }
            }
        }
    } catch { }
    & php -c $ini $resetScript | Out-Null
}

Write-Output ''
Write-Output "$failures failure(s)"
exit $failures
