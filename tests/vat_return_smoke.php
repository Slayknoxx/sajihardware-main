<?php
declare(strict_types=1);

/**
 * VAT Return smoke test.
 *
 * Covers the VAT Return card figures, period filtering, input VAT from
 * purchases and stock expenses, the 20th-of-next-month filing date, CSV
 * export for ADMIN/MANAGER, and the UI wiring for categories and pickers.
 *
 * Run: php -c .\php-runtime.ini tests\vat_return_smoke.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_vat_return_' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
putenv('DUKANI_DATA_PATH=' . $tmp);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../lib/security.php';
require_once __DIR__ . '/../lib/analytics.php';
require_once __DIR__ . '/../lib/exports.php';

$failures = 0;
$checks = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "PASS  {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$name}" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n";
}

function parse_vat_csv(string $csv): array
{
    $stream = fopen('php://temp', 'r+');
    fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);
    return $rows;
}

$cleanup = static function () use ($tmp): void {
    db_close();
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    @unlink($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3');
    @unlink($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3-wal');
    @unlink($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3-shm');
    @rmdir($tmp . DIRECTORY_SEPARATOR . 'logs');
    @rmdir($tmp);
};

try {
    init_db();
    $pdo = db();

    // Categories offered by the product forms.
    check('product categories match the requested list', PRODUCT_CATEGORIES === [
        'General', 'Food & Beverages', 'Electronics', 'Clothing', 'Pharmacy',
        'Hardware', 'Stationery', 'Agriculture', 'Beauty', 'Other',
    ], json_encode(PRODUCT_CATEGORIES));

    // December 2026 period, shop-local times converted to UTC storage.
    $tz = new DateTimeZone(date_default_timezone_get() ?: 'UTC');
    $utc = new DateTimeZone('UTC');
    $utcAt = static fn (string $local): string => (new DateTimeImmutable($local, $tz))->setTimezone($utc)->format('Y-m-d H:i:s');

    // KES 120 gross sale; VAT extracted at 16% is KES 16.55 (1655 minor units).
    $pdo->prepare("INSERT INTO sales(receipt_no, payment_method, subtotal, tax, total, created_by, status, created_at, vat_amount, vat_rate, paid_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?)")
        ->execute(['VAT-001', 'Cash', 12000, 1655, 12000, 1, 'COMPLETED', $utcAt('2026-12-10 12:00:00'), 1655, 0.16, $utcAt('2026-12-10 12:00:00')]);
    // Voided sale and January sale must not change the December return.
    $pdo->prepare("INSERT INTO sales(receipt_no, payment_method, subtotal, tax, total, created_by, status, created_at, vat_amount, vat_rate)
        VALUES(?,?,?,?,?,?,?,?,?,?)")
        ->execute(['VAT-002', 'Cash', 5000, 690, 5000, 1, 'VOID', $utcAt('2026-12-11 12:00:00'), 690, 0.16]);
    $pdo->prepare("INSERT INTO sales(receipt_no, payment_method, subtotal, tax, total, created_by, status, created_at, vat_amount, vat_rate)
        VALUES(?,?,?,?,?,?,?,?,?,?)")
        ->execute(['VAT-003', 'Cash', 9000, 1241, 9000, 1, 'COMPLETED', $utcAt('2027-01-05 12:00:00'), 1241, 0.16]);

    $admin = ['id' => 1, 'username' => 'admin', 'role' => 'ADMIN'];
    $manager = ['id' => 2, 'username' => 'manager', 'role' => 'MANAGER'];

    $report = analytics_report($admin, [
        'period' => 'custom',
        'start' => '2026-12-01',
        'end' => '2026-12-31',
    ]);
    $vat = $report['vat_return'] ?? [];
    check('taxable sales is the gross period sales total', (int)($vat['taxable_sales'] ?? -1) === 12000, json_encode($vat));
    check('output VAT is the period sales VAT', (int)($vat['output_vat'] ?? -1) === 1655, json_encode($vat));
    check('voided and out-of-period sales are excluded', (int)($vat['taxable_sales'] ?? -1) === 12000);
    check('filing date is the 20th of the following month', ($vat['due_date'] ?? '') === '2027-01-20', (string)($vat['due_date'] ?? ''));
    check('filing label matches the card mock', ($vat['file_by'] ?? '') === 'File by: 20 Jan 2027', (string)($vat['file_by'] ?? ''));

    // Stock purchase expense is VAT-inclusive: KES 116 gives KES 16 input VAT.
    $pdo->prepare('INSERT INTO expenses(title, category, amount, paid_by, created_at) VALUES(?,?,?,?,?)')
        ->execute(['Stock purchase', 'Stock Purchase', 11600, 'admin', $utcAt('2026-12-05 10:00:00')]);
    // Non-purchase expense must not create input VAT.
    $pdo->prepare('INSERT INTO expenses(title, category, amount, paid_by, created_at) VALUES(?,?,?,?,?)')
        ->execute(['Rent', 'Rent & Rates', 50000, 'admin', $utcAt('2026-12-05 11:00:00')]);
    // Manual cash movement under Stock Purchase also contributes.
    $pdo->prepare("INSERT INTO cash_transactions(type, category, description, amount, reference, created_by, created_at) VALUES('EXPENSE',?,?,?,?,?,?)")
        ->execute(['Stock Purchase', 'Cash stock buy', 0, '', 1, $utcAt('2026-12-06 10:00:00')]);

    $report = analytics_report($admin, ['period' => 'custom', 'start' => '2026-12-01', 'end' => '2026-12-31']);
    $vat = $report['vat_return'];
    check('input VAT is extracted from stock purchase expenses', (int)$vat['input_vat'] === 1600, json_encode($vat));
    check('VAT payable is output minus input', (int)$vat['vat_payable'] === 55 && (int)$vat['vat_credit'] === 0, json_encode($vat));

    // Purchase orders in the period are included as purchases too.
    $pdo->prepare('INSERT INTO suppliers(name) VALUES(?)')->execute(['VAT Supplier']);
    $supplierId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO purchase_orders(supplier_id, po_number, status, total, created_at) VALUES(?,?,?,?,?)")
        ->execute([$supplierId, 'PO-VAT-1', 'RECEIVED', 23200, $utcAt('2026-12-07 09:00:00')]);
    // Cancelled and draft orders are ignored.
    $pdo->prepare("INSERT INTO purchase_orders(supplier_id, po_number, status, total, created_at) VALUES(?,?,?,?,?)")
        ->execute([$supplierId, 'PO-VAT-2', 'CANCELLED', 116000, $utcAt('2026-12-08 09:00:00')]);
    $pdo->prepare("INSERT INTO purchase_orders(supplier_id, po_number, status, total, created_at) VALUES(?,?,?,?,?)")
        ->execute([$supplierId, 'PO-VAT-3', 'DRAFT', 116000, $utcAt('2026-12-08 10:00:00')]);
    $report = analytics_report($admin, ['period' => 'custom', 'start' => '2026-12-01', 'end' => '2026-12-31']);
    $vat = $report['vat_return'];
    check('input VAT includes active purchase orders', (int)$vat['input_vat'] === 4800, json_encode($vat));
    check('input VAT above output becomes a credit, not a negative payment', (int)$vat['vat_payable'] === 0 && (int)$vat['vat_credit'] === 3145, json_encode($vat));

    $empty = analytics_report($admin, ['period' => 'custom', 'start' => '2000-01-01', 'end' => '2000-01-31']);
    check('empty period returns zero VAT figures', (int)$empty['vat_return']['taxable_sales'] === 0
        && (int)$empty['vat_return']['output_vat'] === 0
        && (int)$empty['vat_return']['input_vat'] === 0
        && (int)$empty['vat_return']['vat_payable'] === 0);

    // CSV export for the selected period.
    $export = csv_export_file($manager, 'vat_return', ['period' => 'custom', 'start' => '2026-12-01', 'end' => '2026-12-31']);
    check('VAT Return export filename is descriptive', str_starts_with($export['filename'], 'vat_return-custom-') && str_ends_with($export['filename'], '.csv'), $export['filename']);
    $rows = parse_vat_csv($export['csv']);
    $values = [];
    foreach (array_slice($rows, 1) as $row) {
        $values[$row[0] ?? ''] = $row[1] ?? '';
    }
    check('VAT Return export has the card labels', isset($values['Taxable Sales (16%)'], $values['Output VAT'], $values['Input VAT (Purchases)'], $values['VAT Payable to KRA']), json_encode($values));
    check('VAT Return export uses major units', (float)($values['Taxable Sales (16%)'] ?? 0) === 120.0
        && (float)($values['Output VAT'] ?? 0) === 16.55
        && (float)($values['Input VAT (Purchases)'] ?? 0) === 48.0
        && (float)($values['VAT Payable to KRA'] ?? -1) === 0.0, json_encode($values));
    check('VAT Return export carries the due date', ($values['File by'] ?? '') === '20 Jan 2027' && ($values['Due Date'] ?? '') === '2027-01-20', json_encode($values));

    $employeeBlocked = false;
    try {
        csv_export_file(['role' => 'EMPLOYEE'], 'vat_return', ['period' => 'custom', 'start' => '2026-12-01', 'end' => '2026-12-31']);
    } catch (InvalidArgumentException $e) {
        $employeeBlocked = str_contains($e->getMessage(), 'admins and managers');
    }
    check('VAT Return export rejects employees', $employeeBlocked);

    // UI and endpoint wiring.
    $api = (string)file_get_contents(__DIR__ . '/../api.php');
    $index = (string)file_get_contents(__DIR__ . '/../public/index.php');
    $app = (string)file_get_contents(__DIR__ . '/../public/assets/app.js');
    $css = (string)file_get_contents(__DIR__ . '/../public/assets/styles.css');
    check('VAT Return export endpoint is limited to admins and managers', preg_match("/if \\(\\\$action === 'export_csv'\\) \\{\\s+\\\$user = require_role\\(\\['ADMIN','MANAGER'\\]\\);/", $api) === 1);
    check('upload endpoint is limited to admins and managers', preg_match("/if \\(\\\$action === 'upload_image'\\) \\{\\s+\\\$user = require_role\\(\\['ADMIN','MANAGER'\\]\\);/", $api) === 1);
    check('upload helper is wired into the API', str_contains($api, 'lib/uploads.php'));
    check('VAT Return card appears on the analytics view', str_contains($index, 'id="vatReturnCard"')
        && str_contains($index, '<h2>VAT Return</h2>')
        && str_contains($index, 'Taxable Sales (16%)')
        && str_contains($index, 'Output VAT')
        && str_contains($index, 'Input VAT (Purchases)')
        && str_contains($index, 'VAT Payable to KRA'));
    check('VAT Return card has a CSV export button', substr_count($index, 'data-export-csv="vat_return"') >= 2);
    check('analytics script fills the VAT Return card', str_contains($app, "qs('#vatPayable')") && str_contains($app, "vat.file_by"));
    check('product forms use category selects', substr_count($index, 'name="category"') >= 3
        && str_contains($index, 'id="productEditCategory"')
        && str_contains($index, 'id="adminProductCategory"'));
    check('image fields have file pickers and previews', substr_count($index, 'data-image-target=') >= 8
        && str_contains($index, 'data-image-target="productImagePath"')
        && str_contains($index, 'data-image-target="productEditImagePath"')
        && str_contains($index, 'data-image-target="adminProductImagePath"')
        && str_contains($index, 'data-image-target="brandingLogoPath"')
        && str_contains($index, 'data-image-target="setupLogoPath"'));
    check('sales cart lines render the selected product image', str_contains($app, 'image_path:p.image_path')
        && str_contains($app, 'cartProductThumb')
        && str_contains($app, 'cart-line-image')
        && str_contains($app, 'cart-line-placeholder')
        && str_contains($app, "image_path:item.image_path")
        && str_contains($css, '.cart-line-thumb')
        && str_contains($css, '.cart-line-image'));
} finally {
    $cleanup();
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
