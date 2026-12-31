# Isolated HTTP smoke test for employee sales controls:
# - employees only see completed sales from the current business day
# - employee receipt reprints require an ADMIN/MANAGER username+password
# - voiding any sale requires an ADMIN/MANAGER username+password
# - employees cannot void or reprint previous-day sales even with credentials
# Usage: powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\employee_sales_http_smoke.ps1

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$ini = Join-Path $root 'php-runtime.ini'
$port = 8014
$base = "http://127.0.0.1:$port/api.php"
$tmp = Join-Path $env:TEMP ('dukani-employee-sales-' + [guid]::NewGuid().ToString('N'))
$logDir = Join-Path $env:TEMP 'dukani-employee-sales-logs'
New-Item -ItemType Directory -Force -Path $tmp, $logDir | Out-Null
$stdout = Join-Path $logDir 'server.out.log'
$stderr = Join-Path $logDir 'server.err.log'
$seedScript = Join-Path $logDir 'seed-employee-sales.php'
$seedResult = Join-Path $logDir 'seed-result.json'
$failures = 0
$server = $null
$oldDataPath = $env:DUKANI_DATA_PATH

$seedTemplate = @'
<?php
require '__ROOT__/lib.php';
require_once '__ROOT__/lib/security.php';
init_db();
$pdo = db();
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0, active = 1 WHERE username = 'admin'")
    ->execute([hash_password_local('AdminFinal123!')]);
$adminId = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$insertUser = $pdo->prepare('INSERT INTO users(username, full_name, password_hash, role, branch, active, must_change_password) VALUES(?,?,?,?,?,?,0)');
$insertUser->execute(['emp_sales', 'Sales Employee', hash_password_local('EmployeeFinal123!'), 'EMPLOYEE', 'Main', 1]);
$employeeId = (int)$pdo->lastInsertId();
$insertUser->execute(['mgr_sales', 'Sales Manager', hash_password_local('ManagerFinal123!'), 'MANAGER', 'Main', 1]);
$managerId = (int)$pdo->lastInsertId();
$insertUser->execute(['mgr_inactive', 'Inactive Manager', hash_password_local('ManagerFinal123!'), 'MANAGER', 'Main', 0]);
$pdo->prepare('INSERT INTO products(sku, barcode, name, category, brand, buying_price, selling_price, quantity, supplied_quantity, reorder_level, vat_rate) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['EMP-SKU-1', '', 'Employee Test Product', 'General', '', 1000, 2000, 10, 10, 2, 0]);
$productId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO products(sku, barcode, name, category, brand, buying_price, selling_price, quantity, supplied_quantity, reorder_level, vat_rate) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['EMP-DEL-1', '', 'Deletable Sold Product', 'General', '', 500, 1000, 5, 5, 2, 0]);
$deletableProductId = (int)$pdo->lastInsertId();
$insertSale = $pdo->prepare('INSERT INTO sales(receipt_no, customer_name, payment_method, subtotal, tax, discount, total, amount_paid, change_due, status, created_by, created_at, cashier_name, vat_amount, vat_rate) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$insertItem = $pdo->prepare('INSERT INTO sale_items(sale_id, product_id, product_name, quantity, unit_price, total, cost_price) VALUES(?,?,?,?,?,?,?)');
$today = date('Y-m-d H:i:s');
$yesterday = date('Y-m-d H:i:s', strtotime('-1 day'));
$insertSale->execute(['EMP-TODAY-1', 'Walk-in Customer', 'Cash', 4000, 0, 0, 4000, 4000, 0, 'COMPLETED', $employeeId, $today, 'Sales Employee', 0, 0]);
$todaySaleId = (int)$pdo->lastInsertId();
$insertItem->execute([$todaySaleId, $productId, 'Employee Test Product', 2, 2000, 4000, 1000]);
$pdo->prepare('UPDATE products SET quantity = 8 WHERE id = ?')->execute([$productId]);
$insertSale->execute(['EMP-OLD-1', 'Walk-in Customer', 'M-Pesa', 2000, 0, 0, 2000, 2000, 0, 'COMPLETED', $employeeId, $yesterday, 'Sales Employee', 0, 0]);
$oldSaleId = (int)$pdo->lastInsertId();
$insertItem->execute([$oldSaleId, $productId, 'Employee Test Product', 1, 2000, 2000, 1000]);
$insertSale->execute(['ADM-TODAY-1', 'Walk-in Customer', 'Cash', 2000, 0, 0, 2000, 2000, 0, 'COMPLETED', $adminId, $today, 'System Administrator', 0, 0]);
$adminSaleId = (int)$pdo->lastInsertId();
$insertItem->execute([$adminSaleId, $productId, 'Employee Test Product', 1, 2000, 2000, 1000]);
file_put_contents($argv[1], json_encode([
    'product_id' => $productId,
    'deletable_product_id' => $deletableProductId,
    'today_sale_id' => $todaySaleId,
    'old_sale_id' => $oldSaleId,
    'admin_sale_id' => $adminSaleId,
    'employee_id' => $employeeId,
    'manager_id' => $managerId,
]));
'@
$seedTemplate.Replace('__ROOT__', $root.Replace('\', '/')) | Set-Content -Path $seedScript -Encoding UTF8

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

try {
    if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) {
        throw "Port $port is already in use."
    }

    $env:DUKANI_DATA_PATH = $tmp
    try {
        & php -c $ini $seedScript $seedResult | Out-Null
        if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $seedResult)) { throw "Seed script failed" }
        $seed = Get-Content -LiteralPath $seedResult -Raw | ConvertFrom-Json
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

    $admin = New-LoginSession 'admin' 'AdminFinal123!'
    Assert-Status 'admin can sign in on the isolated test database' $admin.Result 200
    $adminCsrf = $admin.Csrf
    $manager = New-LoginSession 'mgr_sales' 'ManagerFinal123!'
    Assert-Status 'manager can sign in' $manager.Result 200
    $managerCsrf = $manager.Csrf
    $employee = New-LoginSession 'emp_sales' 'EmployeeFinal123!'
    Assert-Status 'employee can sign in' $employee.Result 200
    $employeeCsrf = $employee.Csrf

    # Employee sales visibility is limited to today's completed sales.
    $empSalesResult = Invoke-Api -Action 'list' -Session $employee.Session -Csrf $employeeCsrf -Query '&table=sales'
    Assert-Status 'employee can list completed sales' $empSalesResult 200
    $empSales = Get-Json $empSalesResult
    $receipts = @()
    if ($empSales -and $empSales.rows) { $receipts = @($empSales.rows | ForEach-Object { [string]$_.receipt_no }) }
    Assert 'employee sales list includes today sales' ($receipts -contains 'EMP-TODAY-1' -and $receipts -contains 'ADM-TODAY-1') "receipts=$($receipts -join ',')"
    Assert 'employee sales list excludes previous-day sales' (-not ($receipts -contains 'EMP-OLD-1')) "receipts=$($receipts -join ',')"
    $empItems = Invoke-Api -Action 'list' -Session $employee.Session -Csrf $employeeCsrf -Query '&table=sale_items'
    Assert-Status 'employee still cannot list sale_items' $empItems 403

    # Employee reprint requires supervisor username/password and current-day sale.
    $todayId = [int]$seed.today_sale_id
    $oldId = [int]$seed.old_sale_id
    $adminSaleId = [int]$seed.admin_sale_id
    $productId = [int]$seed.product_id

    $noCreds = Invoke-Api -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$todayId"
    Assert 'employee reprint without credentials is denied' ($noCreds.Status -eq 403 -and $noCreds.Body -match 'SUPERVISOR_AUTH_REQUIRED') "status=$($noCreds.Status) body=$($noCreds.Body)"

    $badCreds = Invoke-Api -Method POST -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$todayId" -Payload @{ supervisor_username = 'mgr_sales'; supervisor_password = 'WrongPassword!' }
    Assert 'employee reprint with a wrong supervisor password is denied' ($badCreds.Status -eq 403 -and $badCreds.Body -match 'SUPERVISOR_AUTH_FAILED') "status=$($badCreds.Status) body=$($badCreds.Body)"

    $employeeAsSupervisor = Invoke-Api -Method POST -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$todayId" -Payload @{ supervisor_username = 'emp_sales'; supervisor_password = 'EmployeeFinal123!' }
    Assert 'employee credentials do not authorize a reprint' ($employeeAsSupervisor.Status -eq 403 -and $employeeAsSupervisor.Body -match 'SUPERVISOR_AUTH_FAILED') "status=$($employeeAsSupervisor.Status) body=$($employeeAsSupervisor.Body)"

    $inactiveSupervisor = Invoke-Api -Method POST -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$todayId" -Payload @{ supervisor_username = 'mgr_inactive'; supervisor_password = 'ManagerFinal123!' }
    Assert 'inactive manager credentials do not authorize a reprint' ($inactiveSupervisor.Status -eq 403 -and $inactiveSupervisor.Body -match 'SUPERVISOR_AUTH_FAILED') "status=$($inactiveSupervisor.Status) body=$($inactiveSupervisor.Body)"

    $managerReprint = Invoke-Api -Method POST -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$todayId" -Payload @{ supervisor_username = 'mgr_sales'; supervisor_password = 'ManagerFinal123!' }
    $managerReprintJson = Get-Json $managerReprint
    Assert-Status 'employee can reprint a current-day receipt with manager credentials' $managerReprint 200
    Assert 'supervisor-authorized reprint returns the sale and items' ($managerReprintJson -and $managerReprintJson.sale.receipt_no -eq 'EMP-TODAY-1' -and @($managerReprintJson.items).Count -eq 1)

    $managerQuery = "&id=$todayId&supervisor_username=mgr_sales&supervisor_password=" + [uri]::EscapeDataString('ManagerFinal123!')
    $managerReprintGet = Invoke-Api -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query $managerQuery
    Assert-Status 'employee can reprint with supervisor credentials supplied as query parameters' $managerReprintGet 200

    $oldReprint = Invoke-Api -Method POST -Action 'receipt' -Session $employee.Session -Csrf $employeeCsrf -Query "&id=$oldId" -Payload @{ supervisor_username = 'mgr_sales'; supervisor_password = 'ManagerFinal123!' }
    Assert 'employee cannot reprint a previous-day receipt even with supervisor credentials' ($oldReprint.Status -eq 403 -and $oldReprint.Body -match 'current business day') "status=$($oldReprint.Status) body=$($oldReprint.Body)"

    $adminOldReprint = Invoke-Api -Action 'receipt' -Session $admin.Session -Csrf $adminCsrf -Query "&id=$oldId"
    Assert-Status 'admin can still reprint an older receipt without extra credentials' $adminOldReprint 200
    $managerTodayReprint = Invoke-Api -Action 'receipt' -Session $manager.Session -Csrf $managerCsrf -Query "&id=$todayId"
    Assert-Status 'manager can still reprint a receipt without extra credentials' $managerTodayReprint 200

    # Voiding requires supervisor credentials for every role and today's sale for employees.
    $employeeVoidNoCreds = Invoke-Api -Method POST -Action 'void_sale' -Session $admin.Session -Csrf $adminCsrf -Payload @{ sale_id = $adminSaleId }
    Assert 'admin void without supervisor credentials is denied' ($employeeVoidNoCreds.Status -eq 403 -and $employeeVoidNoCreds.Body -match 'SUPERVISOR_AUTH_REQUIRED') "status=$($employeeVoidNoCreds.Status) body=$($employeeVoidNoCreds.Body)"

    $adminVoidBadCreds = Invoke-Api -Method POST -Action 'void_sale' -Session $admin.Session -Csrf $adminCsrf -Payload @{ sale_id = $adminSaleId; supervisor_username = 'mgr_sales'; supervisor_password = 'WrongPassword!' }
    Assert 'admin void with a wrong supervisor password is denied' ($adminVoidBadCreds.Status -eq 403 -and $adminVoidBadCreds.Body -match 'SUPERVISOR_AUTH_FAILED') "status=$($adminVoidBadCreds.Status) body=$($adminVoidBadCreds.Body)"

    $employeeVoidNoCreds2 = Invoke-Api -Method POST -Action 'void_sale' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ sale_id = $todayId }
    Assert 'employee void without credentials is denied' ($employeeVoidNoCreds2.Status -eq 403 -and $employeeVoidNoCreds2.Body -match 'SUPERVISOR_AUTH_REQUIRED') "status=$($employeeVoidNoCreds2.Status) body=$($employeeVoidNoCreds2.Body)"

    $employeeVoidOwnCreds = Invoke-Api -Method POST -Action 'void_sale' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ sale_id = $todayId; supervisor_username = 'emp_sales'; supervisor_password = 'EmployeeFinal123!' }
    Assert 'employee credentials cannot authorize a void' ($employeeVoidOwnCreds.Status -eq 403 -and $employeeVoidOwnCreds.Body -match 'SUPERVISOR_AUTH_FAILED') "status=$($employeeVoidOwnCreds.Status) body=$($employeeVoidOwnCreds.Body)"

    $employeeVoidOld = Invoke-Api -Method POST -Action 'void_sale' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ sale_id = $oldId; supervisor_username = 'mgr_sales'; supervisor_password = 'ManagerFinal123!' }
    Assert 'employee cannot void a previous-day sale even with supervisor credentials' ($employeeVoidOld.Status -eq 403 -and $employeeVoidOld.Body -match 'current business day') "status=$($employeeVoidOld.Status) body=$($employeeVoidOld.Body)"

    $employeeVoidToday = Invoke-Api -Method POST -Action 'void_sale' -Session $employee.Session -Csrf $employeeCsrf -Payload @{ sale_id = $todayId; supervisor_username = 'mgr_sales'; supervisor_password = 'ManagerFinal123!' }
    $employeeVoidJson = Get-Json $employeeVoidToday
    Assert-Status 'employee can void a current-day sale with manager credentials' $employeeVoidToday 200
    Assert 'void response records the authorizing supervisor' ($employeeVoidJson -and $employeeVoidJson.ok -eq $true -and $employeeVoidJson.receipt_no -eq 'EMP-TODAY-1' -and $employeeVoidJson.supervisor -eq 'mgr_sales')

    $empSalesAfterVoid = Get-Json (Invoke-Api -Action 'list' -Session $employee.Session -Csrf $employeeCsrf -Query '&table=sales')
    $afterReceipts = @()
    if ($empSalesAfterVoid -and $empSalesAfterVoid.rows) { $afterReceipts = @($empSalesAfterVoid.rows | ForEach-Object { [string]$_.receipt_no }) }
    Assert 'voided sale leaves the completed sales list' (-not ($afterReceipts -contains 'EMP-TODAY-1')) "receipts=$($afterReceipts -join ',')"

    $adminProducts = Get-Json (Invoke-Api -Action 'list' -Session $admin.Session -Csrf $adminCsrf -Query '&table=products')
    $productRow = $null
    if ($adminProducts -and $adminProducts.rows) { $productRow = $adminProducts.rows | Where-Object { [int]$_.id -eq $productId } | Select-Object -First 1 }
    Assert 'voiding restores stock' ($productRow -and [int]$productRow.quantity -eq 10) "quantity=$($productRow.quantity)"

    $adminVoid = Invoke-Api -Method POST -Action 'void_sale' -Session $admin.Session -Csrf $adminCsrf -Payload @{ sale_id = $adminSaleId; supervisor_username = 'admin'; supervisor_password = 'AdminFinal123!' }
    Assert-Status 'admin can void with admin credentials' $adminVoid 200

    $adminSales = Get-Json (Invoke-Api -Action 'list' -Session $admin.Session -Csrf $adminCsrf -Query '&table=sales')
    $oldRow = $null
    if ($adminSales -and $adminSales.rows) { $oldRow = $adminSales.rows | Where-Object { [int]$_.id -eq $oldId } | Select-Object -First 1 }
    Assert 'denied employee void left the previous-day sale completed' ($null -ne $oldRow)
    $adminRowsForOld = @()
    if ($adminSales -and $adminSales.rows) { $adminRowsForOld = @($adminSales.rows | ForEach-Object { [string]$_.receipt_no }) }
    Assert 'admin sales list still includes older and completed sales' (($adminRowsForOld -contains 'EMP-OLD-1') -and -not ($adminRowsForOld -contains 'EMP-TODAY-1') -and -not ($adminRowsForOld -contains 'ADM-TODAY-1')) "receipts=$($adminRowsForOld -join ',')"

    # Audit trail identifies actor and supervisor.
    $voidAudit = Get-Json (Invoke-Api -Action 'audit_list' -Session $admin.Session -Csrf $adminCsrf -Query '&search=VOID_SALE&limit=50')
    $voidRows = @()
    if ($voidAudit -and $voidAudit.rows) { $voidRows = @($voidAudit.rows) }
    $employeeVoidAudit = $voidRows | Where-Object { $_.actor -eq 'emp_sales' -and $_.details -match 'EMP-TODAY-1' -and $_.details -match 'mgr_sales' } | Select-Object -First 1
    Assert 'void audit records both employee actor and authorizing supervisor' ($null -ne $employeeVoidAudit) "rows=$($voidRows | ConvertTo-Json -Compress -Depth 4)"

    $reprintAudit = Get-Json (Invoke-Api -Action 'audit_list' -Session $admin.Session -Csrf $adminCsrf -Query '&search=REPRINT_RECEIPT&limit=50')
    $reprintRows = @()
    if ($reprintAudit -and $reprintAudit.rows) { $reprintRows = @($reprintAudit.rows) }
    $employeeReprintAudit = $reprintRows | Where-Object { $_.actor -eq 'emp_sales' -and $_.details -match 'EMP-TODAY-1' -and $_.details -match 'mgr_sales' } | Select-Object -First 1
    Assert 'reprint audit records both employee actor and authorizing supervisor' ($null -ne $employeeReprintAudit)

    # Checkout returns the receipt payload so the cashier can print the new sale
    # immediately without a supervisor reprint override.
    $idempotencyKey = 'empsmoke-' + [guid]::NewGuid().ToString('N')
    $checkout = Invoke-Api -Method POST -Action 'checkout' -Session $employee.Session -Csrf $employeeCsrf -Payload @{
        cart = @(@{ id = $productId; qty = 1 })
        payment_method = 'Cash'
        amount_paid = '20.00'
        discount = '0'
        idempotency_key = $idempotencyKey
    }
    $checkoutJson = Get-Json $checkout
    Assert-Status 'employee checkout succeeds' $checkout 200
    Assert 'checkout returns a printable receipt payload' ($checkoutJson -and $checkoutJson.receipt -and $checkoutJson.receipt.sale.receipt_no -eq $checkoutJson.receipt_no -and @($checkoutJson.receipt.items).Count -eq 1) "body=$($checkout.Body)"

    $replay = Invoke-Api -Method POST -Action 'checkout' -Session $employee.Session -Csrf $employeeCsrf -Payload @{
        cart = @(@{ id = $productId; qty = 1 })
        payment_method = 'Cash'
        amount_paid = '20.00'
        discount = '0'
        idempotency_key = $idempotencyKey
    }
    $replayJson = Get-Json $replay
    Assert-Status 'checkout idempotent replay succeeds' $replay 200
    Assert 'checkout replay still returns the printable receipt payload' ($replayJson -and $replayJson.idempotent_replay -eq $true -and $replayJson.receipt.sale.id -eq $checkoutJson.sale_id) "body=$($replay.Body)"

    $empSalesFresh = Get-Json (Invoke-Api -Action 'list' -Session $employee.Session -Csrf $employeeCsrf -Query '&table=sales')
    $freshReceipts = @()
    if ($empSalesFresh -and $empSalesFresh.rows) { $freshReceipts = @($empSalesFresh.rows | ForEach-Object { [string]$_.receipt_no }) }
    Assert 'employee sees the newly completed checkout sale' ($checkoutJson -and ($freshReceipts -contains [string]$checkoutJson.receipt_no)) "receipts=$($freshReceipts -join ',')"

    $managerVoidNoCreds = Invoke-Api -Method POST -Action 'void_sale' -Session $manager.Session -Csrf $managerCsrf -Payload @{ sale_id = [int]$checkoutJson.sale_id }
    Assert 'manager void without supervisor credentials is denied' ($managerVoidNoCreds.Status -eq 403 -and $managerVoidNoCreds.Body -match 'SUPERVISOR_AUTH_REQUIRED') "status=$($managerVoidNoCreds.Status) body=$($managerVoidNoCreds.Body)"

    # A product sold and then voided must be deletable through the API.
    $deletableProductId = [int]$seed.deletable_product_id
    $deleteCheckoutKey = 'empdelsmoke-' + [guid]::NewGuid().ToString('N')
    $deleteCheckout = Invoke-Api -Method POST -Action 'checkout' -Session $employee.Session -Csrf $employeeCsrf -Payload @{
        cart = @(@{ id = $deletableProductId; qty = 2 })
        payment_method = 'Cash'
        amount_paid = '20.00'
        discount = '0'
        idempotency_key = $deleteCheckoutKey
    }
    $deleteCheckoutJson = Get-Json $deleteCheckout
    Assert-Status 'checkout for the deletable product succeeds' $deleteCheckout 200
    $deleteSaleId = [int]$deleteCheckoutJson.sale_id
    $voidForDelete = Invoke-Api -Method POST -Action 'void_sale' -Session $admin.Session -Csrf $adminCsrf -Payload @{ sale_id = $deleteSaleId; supervisor_username = 'admin'; supervisor_password = 'AdminFinal123!' }
    Assert-Status 'admin voids the sale before deleting its product' $voidForDelete 200
    $deleteProduct = Invoke-Api -Method POST -Action 'delete_product' -Session $admin.Session -Csrf $adminCsrf -Payload @{ id = $deletableProductId }
    $deleteProductJson = Get-Json $deleteProduct
    Assert-Status 'a product whose only sale was voided can be deleted' $deleteProduct 200
    Assert 'delete_product reports success' ($deleteProductJson -and $deleteProductJson.ok -eq $true) "body=$($deleteProduct.Body)"
    $productsAfterDelete = Get-Json (Invoke-Api -Action 'list' -Session $admin.Session -Csrf $adminCsrf -Query '&table=products')
    $deletedProductStillListed = $false
    if ($productsAfterDelete -and $productsAfterDelete.rows) {
        $deletedProductStillListed = $null -ne ($productsAfterDelete.rows | Where-Object { [int]$_.id -eq $deletableProductId } | Select-Object -First 1)
    }
    Assert 'the voided-sale product leaves the catalogue' (-not $deletedProductStillListed)
} finally {
    if ($server -and -not $server.HasExited) {
        Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue
    }
    if ($null -eq $oldDataPath) { Remove-Item Env:DUKANI_DATA_PATH -ErrorAction SilentlyContinue }
    else { $env:DUKANI_DATA_PATH = $oldDataPath }
    if (Test-Path $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue }
    if (Test-Path $seedScript) { Remove-Item -LiteralPath $seedScript -Force -ErrorAction SilentlyContinue }
    if (Test-Path $seedResult) { Remove-Item -LiteralPath $seedResult -Force -ErrorAction SilentlyContinue }
}

Write-Output ''
Write-Output "$failures failure(s)"
exit $failures
