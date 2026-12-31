<?php
declare(strict_types=1);

/**
 * Inspection smoke test.
 *
 * Covers the payment-method cleanup (Mobile Money/Voucher removed, Bank
 * replaced by Cheque) and the compact image picker layout in the forms.
 *
 * Run: php -c .\php-runtime.ini tests\inspection_smoke.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_inspection_' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
putenv('DUKANI_DATA_PATH=' . $tmp);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../lib/credit.php';
require_once __DIR__ . '/../lib/purchases.php';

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

$cleanup = static function () use ($tmp): void {
    db_close();
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($tmp);
};

try {
    init_db();

    // Payment method lists.
    check('checkout payment methods drop Mobile Money/Voucher and use Cheque',
        PAYMENT_METHODS === ['Cash', 'M-Pesa', 'Card', 'Cheque', 'Credit'], json_encode(PAYMENT_METHODS));
    check('refund methods drop Mobile Money/Voucher and use Cheque',
        REFUND_METHODS === ['Cash', 'M-Pesa', 'Card', 'Cheque', 'None'], json_encode(REFUND_METHODS));
    check('customer/supplier payment channels use Cheque',
        PAYMENT_CHANNELS === ['Cash', 'M-Pesa', 'Card', 'Cheque'], json_encode(PAYMENT_CHANNELS));

    $index = (string)file_get_contents(__DIR__ . '/../public/index.php');
    $app = (string)file_get_contents(__DIR__ . '/../public/assets/app.js');
    $css = (string)file_get_contents(__DIR__ . '/../public/assets/styles.css');
    $credit = (string)file_get_contents(__DIR__ . '/../lib/credit.php');
    $purchases = (string)file_get_contents(__DIR__ . '/../lib/purchases.php');
    $returns = (string)file_get_contents(__DIR__ . '/../lib/returns.php');

    check('payment method selects use the shared lists',
        substr_count($index, 'foreach (PAYMENT_METHODS as $method)') === 1
        && substr_count($index, 'foreach (REFUND_METHODS as $refundMethod)') === 1
        && substr_count($index, 'foreach (PAYMENT_CHANNELS as $channel)') === 2);
    check('no hardcoded legacy payment options remain in the forms',
        !str_contains($index, '<option>Bank</option>')
        && !str_contains($index, '<option>Mobile Money</option>')
        && !str_contains($index, '<option>Voucher</option>'));
    check('browser payment method list matches the server',
        str_contains($app, "const PAYMENT_METHODS = ['Cash', 'M-Pesa', 'Card', 'Cheque', 'Credit'];"));
    check('customer and supplier payment validators use the shared channels',
        str_contains($credit, 'in_array($method, PAYMENT_CHANNELS, true)')
        && str_contains($purchases, 'in_array($method, PAYMENT_CHANNELS, true)'));
    check('returns map legacy Bank and Mobile Money defaults',
        str_contains($returns, "['Bank' => 'Cheque', 'Mobile Money' => 'M-Pesa']"));

    // Cheque payments are accepted, legacy methods are rejected.
    $admin = ['id' => 1, 'username' => 'admin', 'role' => 'ADMIN'];
    $pdo = db();
    $pdo->prepare('INSERT INTO customers(name, balance) VALUES(?,?)')->execute(['Cheque Customer', 10000]);
    $customerId = (int)$pdo->lastInsertId();
    $chequeCustomer = customer_payment_record($admin, [
        'customer_id' => $customerId,
        'amount' => '50',
        'method' => 'Cheque',
        'reference' => 'CHQ-100',
    ]);
    check('customer payment accepts Cheque',
        ($chequeCustomer['ok'] ?? false) === true
        && ($chequeCustomer['method'] ?? '') === 'Cheque'
        && (int)($chequeCustomer['balance'] ?? -1) === 5000, json_encode($chequeCustomer));
    $legacyCustomerRejected = false;
    try {
        customer_payment_record($admin, ['customer_id' => $customerId, 'amount' => '10', 'method' => 'Mobile Money']);
    } catch (InvalidArgumentException $e) {
        $legacyCustomerRejected = str_contains($e->getMessage(), 'supported payment method');
    }
    check('customer payment rejects removed methods', $legacyCustomerRejected);

    $pdo->prepare('INSERT INTO suppliers(name, balance) VALUES(?,?)')->execute(['Cheque Supplier', 10000]);
    $supplierId = (int)$pdo->lastInsertId();
    $chequeSupplier = supplier_payment_record($admin, [
        'supplier_id' => $supplierId,
        'amount' => '50',
        'method' => 'Cheque',
        'reference' => 'CHQ-200',
    ]);
    check('supplier payment accepts Cheque',
        ($chequeSupplier['ok'] ?? false) === true
        && ($chequeSupplier['method'] ?? '') === 'Cheque'
        && (int)($chequeSupplier['balance'] ?? -1) === 5000, json_encode($chequeSupplier));
    $legacySupplierRejected = false;
    try {
        supplier_payment_record($admin, ['supplier_id' => $supplierId, 'amount' => '10', 'method' => 'Voucher']);
    } catch (InvalidArgumentException $e) {
        $legacySupplierRejected = str_contains($e->getMessage(), 'supported payment method');
    }
    check('supplier payment rejects removed methods', $legacySupplierRejected);

    // Compact image fields keep the path input, upload trigger and preview.
    check('image fields use the compact inline grid',
        str_contains($css, '.image-field{display:grid;grid-template-columns:minmax(0,1fr) auto auto')
        && str_contains($css, '.image-preview{display:block;width:46px;height:46px')
        && str_contains($css, '.image-file{position:absolute;inset:0;')
        && !str_contains($css, '.image-field{display:grid;gap:7px'));
    check('image upload labels are compact buttons',
        substr_count($index, 'class="image-file-label" title="Upload') === 7
        && substr_count($index, '>Upload<input class="image-file"') === 7
        && substr_count($index, 'class="image-file-label setup-upload-label" title="Upload logo image">Upload image<input class="image-file"') === 1);
    check('image pickers still wire every existing form control',
        substr_count($index, 'data-image-target=') === 8
        && substr_count($index, 'data-image-preview=') === 8);
    check('product form keeps all of its fields',
        str_contains($index, 'id="productForm"')
        && str_contains($index, 'id="productSku"')
        && substr_count($index, 'name="category"') >= 3);
} finally {
    $cleanup();
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
