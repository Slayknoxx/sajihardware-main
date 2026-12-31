<?php
declare(strict_types=1);

/**
 * Product editing smoke test.
 *
 * Covers price and detail edits, partial updates, stock and sale snapshots
 * staying intact, manager cost restrictions, validation, and API role gates.
 *
 * Run: php -c .\php-runtime.ini tests\product_edit_smoke.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_product_edit_' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
putenv('DUKANI_DATA_PATH=' . $tmp);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../lib/products.php';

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
    echo "FAIL  {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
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

    $admin = $pdo->query("SELECT id, username, role FROM users WHERE role = 'ADMIN' ORDER BY id LIMIT 1")->fetch();
    check('an admin account exists', is_array($admin));

    $pdo->prepare('INSERT INTO suppliers(name, phone, email, kra_pin) VALUES(?,?,?,?)')
        ->execute(['Price Supplier', '', '', '']);
    $supplierId = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO products(sku, barcode, name, category, brand, image_path, barcode_image_path, warehouse, branch, buying_price, selling_price, quantity, reorder_level, supplier_id, supplied_quantity, vat_rate)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute(['SKU-EDIT-1', '6001001', 'Old Drill', 'Power tools', 'Acme', 'img/old.png', 'img/old-code.png', 'Main', 'Main', 8000, 12000, 12, 4, $supplierId, 12, 0.16]);
    $productId = (int)$pdo->lastInsertId();

    // A completed sale keeps its own price snapshot.
    $pdo->prepare("INSERT INTO sales(receipt_no, payment_method, subtotal, tax, total, created_by, status) VALUES(?,?,?,?,?,?,?)")
        ->execute(['RCPT-EDIT-1', 'Cash', 12000, 1920, 13920, (int)$admin['id'], 'COMPLETED']);
    $saleId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sale_items(sale_id, product_id, product_name, quantity, unit_price, total) VALUES(?,?,?,?,?,?)')
        ->execute([$saleId, $productId, 'Old Drill', 1, 12000, 12000]);

    $movementsBefore = (int)$pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();

    // --- Price and detail edit -------------------------------------------
    $result = product_update($admin, [
        'id' => $productId,
        'sku' => '  SKU-EDIT-1  ',
        'barcode' => '6001002',
        'name' => '  Cordless Drill  ',
        'category' => 'Power tools',
        'brand' => 'Acme',
        'warehouse' => 'Main',
        'branch' => 'Kanduyi',
        'supplier_id' => $supplierId,
        'buying_price' => '9500.50',
        'selling_price' => '15500',
        'vat_rate' => '0.16',
        'reorder_level' => '6',
        'note' => 'Supplier price increase',
    ]);
    check('edit reports success', ($result['ok'] ?? false) === true);
    check('edit reports a change', ($result['changed'] ?? false) === true);
    check('selling price is returned in minor units inside the summary', (int)($result['selling_price'] ?? 0) === 1550000, (string)($result['selling_price'] ?? 0));
    check('old selling price is returned', (int)($result['old_selling_price'] ?? 0) === 12000);
    check('edit keeps stock quantity', (int)($result['quantity'] ?? 0) === 12);

    $row = $pdo->prepare('SELECT * FROM products WHERE id = ?');
    $row->execute([$productId]);
    $product = $row->fetch();
    check('selling price is updated', (int)$product['selling_price'] === 1550000, (string)$product['selling_price']);
    check('buying price is updated', (int)$product['buying_price'] === 950050, (string)$product['buying_price']);
    check('product name is trimmed', $product['name'] === 'Cordless Drill');
    check('barcode is updated', $product['barcode'] === '6001002');
    check('branch is updated', $product['branch'] === 'Kanduyi');
    check('reorder level is updated', (int)$product['reorder_level'] === 6);
    check('stock quantity is untouched', (int)$product['quantity'] === 12);
    check('supplied quantity is untouched', (int)$product['supplied_quantity'] === 12);
    check('foreign key supplier is untouched', (int)$product['supplier_id'] === $supplierId);

    $movementsAfter = (int)$pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
    check('editing a price writes no stock movement', $movementsAfter === $movementsBefore);

    $saleItem = $pdo->prepare('SELECT unit_price, product_name FROM sale_items WHERE sale_id = ?');
    $saleItem->execute([$saleId]);
    $snapshot = $saleItem->fetch();
    check('completed sale keeps its item price snapshot', (int)$snapshot['unit_price'] === 12000, (string)$snapshot['unit_price']);
    check('completed sale keeps its product name snapshot', $snapshot['product_name'] === 'Old Drill');

    $audit = $pdo->query('SELECT action, details FROM audit_logs ORDER BY id DESC LIMIT 1')->fetch();
    check('edit writes an audit entry', ($audit['action'] ?? '') === 'UPDATE_PRODUCT');
    check('audit details include the old and new selling price', str_contains((string)($audit['details'] ?? ''), 'selling price 120.00 to 15500.00'));
    check('audit details include the note', str_contains((string)($audit['details'] ?? ''), 'Supplier price increase'));

    // --- A price-only edit leaves everything else alone -------------------
    product_update($admin, [
        'id' => $productId,
        'sku' => 'SKU-EDIT-1',
        'name' => 'Cordless Drill',
        'category' => 'Power tools',
        'selling_price' => '16000',
    ]);
    $row->execute([$productId]);
    $afterPriceOnly = $row->fetch();
    check('price-only edit updates the selling price', (int)$afterPriceOnly['selling_price'] === 1600000);
    check('price-only edit keeps the buying price', (int)$afterPriceOnly['buying_price'] === 950050);
    check('price-only edit keeps the barcode', $afterPriceOnly['barcode'] === '6001002');
    check('price-only edit keeps the branch', $afterPriceOnly['branch'] === 'Kanduyi');
    check('price-only edit keeps the reorder level', (int)$afterPriceOnly['reorder_level'] === 6);
    check('price-only edit keeps the supplier', (int)$afterPriceOnly['supplier_id'] === $supplierId);
    check('price-only edit keeps the VAT rate', abs((float)$afterPriceOnly['vat_rate'] - 0.16) < 0.0001);

    // --- No-op edit -------------------------------------------------------
    $auditBeforeNoop = (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
    $noop = product_update($admin, [
        'id' => $productId,
        'sku' => 'SKU-EDIT-1',
        'name' => 'Cordless Drill',
        'category' => 'Power tools',
        'selling_price' => '16000',
    ]);
    check('no-op edit reports no change', ($noop['changed'] ?? true) === false);
    check('no-op edit writes no audit entry', (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn() === $auditBeforeNoop);

    // --- Clearing the supplier -------------------------------------------
    $cleared = product_update($admin, [
        'id' => $productId,
        'sku' => 'SKU-EDIT-1',
        'name' => 'Cordless Drill',
        'category' => 'Power tools',
        'selling_price' => '16000',
        'supplier_id' => '',
    ]);
    check('supplier can be cleared', array_key_exists('supplier_id', $cleared) && $cleared['supplier_id'] === null);
    check('clearing the supplier is reported as a change', ($cleared['changed'] ?? false) === true);

    // --- Manager cost restriction ----------------------------------------
    $manager = ['id' => 99, 'username' => 'manager_test', 'role' => 'MANAGER'];
    $managerResult = product_update($manager, [
        'id' => $productId,
        'sku' => 'SKU-EDIT-1',
        'name' => 'Cordless Drill',
        'category' => 'Power tools',
        'buying_price' => '1',
        'selling_price' => '17000',
    ]);
    $row->execute([$productId]);
    $afterManager = $row->fetch();
    check('manager can change the selling price', (int)$afterManager['selling_price'] === 1700000);
    check('manager cannot change the buying price', (int)$afterManager['buying_price'] === 950050);
    check('manager response hides the buying price', !array_key_exists('buying_price', $managerResult));
    $managerAudit = $pdo->query('SELECT details FROM audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
    check('manager audit entry has no buying price line', !str_contains((string)$managerAudit, 'buying price'));

    // --- SKU uniqueness ---------------------------------------------------
    $pdo->prepare('INSERT INTO products(sku, name, category, selling_price, buying_price) VALUES(?,?,?,?,?)')
        ->execute(['SKU-EDIT-2', 'Other Product', 'Hand tools', 500, 300]);
    $duplicateRejected = false;
    try {
        product_update($admin, [
            'id' => $productId,
            'sku' => 'SKU-EDIT-2',
            'name' => 'Cordless Drill',
            'category' => 'Power tools',
            'selling_price' => '17000',
        ]);
    } catch (InvalidArgumentException $e) {
        $duplicateRejected = str_contains($e->getMessage(), 'SKU');
    }
    check('duplicate SKUs are rejected', $duplicateRejected);
    $row->execute([$productId]);
    check('rejected SKU edit leaves the product unchanged', $row->fetch()['sku'] === 'SKU-EDIT-1');

    // --- Validation -------------------------------------------------------
    $base = [
        'id' => $productId,
        'sku' => 'SKU-EDIT-1',
        'name' => 'Cordless Drill',
        'category' => 'Power tools',
        'selling_price' => '17000',
    ];
    $invalidCases = [
        'missing id' => array_diff_key($base, ['id' => true]),
        'zero id' => ['id' => 0] + $base,
        'non-numeric id' => ['id' => 'abc'] + $base,
        'missing product' => ['id' => 999999] + $base,
        'empty sku' => ['sku' => '  '] + $base,
        'overlong sku' => ['sku' => str_repeat('s', 81)] + $base,
        'empty name' => ['name' => '  '] + $base,
        'overlong name' => ['name' => str_repeat('n', 121)] + $base,
        'empty category' => ['category' => ''] + $base,
        'overlong brand' => ['brand' => str_repeat('b', 81)] + $base,
        'overlong barcode' => ['barcode' => str_repeat('9', 81)] + $base,
        'overlong note' => ['note' => str_repeat('x', 201)] + $base,
        'missing selling price' => array_diff_key($base, ['selling_price' => true]),
        'empty selling price' => ['selling_price' => ''] + $base,
        'invalid selling price' => ['selling_price' => '12.3.4'] + $base,
        'negative selling price' => ['selling_price' => '-1'] + $base,
        'negative buying price' => ['buying_price' => '-5'] + $base,
        'non-numeric vat' => ['vat_rate' => 'abc'] + $base,
        'vat below zero' => ['vat_rate' => '-0.1'] + $base,
        'vat above one' => ['vat_rate' => '1.5'] + $base,
        'negative reorder level' => ['reorder_level' => '-1'] + $base,
        'reorder level too large' => ['reorder_level' => '1000001'] + $base,
        'unknown supplier' => ['supplier_id' => '999999'] + $base,
        'invalid supplier' => ['supplier_id' => 'abc'] + $base,
        'overlong warehouse' => ['warehouse' => str_repeat('w', 81)] + $base,
        'overlong branch' => ['branch' => str_repeat('b', 81)] + $base,
    ];
    foreach ($invalidCases as $name => $payload) {
        $rejected = false;
        try {
            product_update($admin, $payload);
        } catch (InvalidArgumentException $e) {
            $rejected = true;
        } catch (Throwable $e) {
            $rejected = false;
        }
        check('rejects ' . $name, $rejected);
    }

    $row->execute([$productId]);
    $afterInvalid = $row->fetch();
    check('invalid edits leave the price unchanged', (int)$afterInvalid['selling_price'] === 1700000, (string)$afterInvalid['selling_price']);
    check('invalid edits leave the product name unchanged', $afterInvalid['name'] === 'Cordless Drill');

    // --- Zero price is allowed -------------------------------------------
    $zero = product_update($admin, [
        'id' => $productId,
        'sku' => 'SKU-EDIT-1',
        'name' => 'Cordless Drill',
        'category' => 'Power tools',
        'selling_price' => '0',
    ]);
    check('a zero selling price is accepted', ($zero['ok'] ?? false) === true && (int)$zero['selling_price'] === 0);

    // --- Deleting products ------------------------------------------------
    $deleteBlocked = static function (array $user, int $id): string {
        try {
            product_delete($user, ['id' => $id]);
            return '';
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    };

    $saleBlock = $deleteBlocked($manager, $productId);
    check('a product with sale history cannot be deleted',
        str_contains($saleBlock, 'sale line') && str_contains($saleBlock, 'cannot be deleted'), $saleBlock);
    $stillThere = $pdo->prepare('SELECT COUNT(*) FROM products WHERE id = ?');
    $stillThere->execute([$productId]);
    check('a blocked delete leaves the product in place', (int)$stillThere->fetchColumn() === 1);

    // A voided sale line does not count as active sale history, but a product
    // that also has a completed sale line must still be blocked.
    $pdo->prepare("INSERT INTO sales(receipt_no, payment_method, subtotal, tax, total, created_by, status) VALUES(?,?,?,?,?,?,?)")
        ->execute(['RCPT-VOID-MIX', 'Cash', 12000, 0, 12000, (int)$admin['id'], 'VOID']);
    $mixedVoidSaleId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sale_items(sale_id, product_id, product_name, quantity, unit_price, total) VALUES(?,?,?,?,?,?)')
        ->execute([$mixedVoidSaleId, $productId, 'Old Drill', 1, 12000, 12000]);
    $mixedBlock = $deleteBlocked($admin, $productId);
    check('a voided sale line does not hide a completed sale line',
        str_contains($mixedBlock, '1 sale line') && str_contains($mixedBlock, 'cannot be deleted'), $mixedBlock);

    // A product only used on a voided sale can be deleted; the voided sale
    // header stays for void reporting while its cleared sale lines go away.
    $pdo->prepare('INSERT INTO products(sku, name, category, buying_price, selling_price, quantity) VALUES(?,?,?,?,?,?)')
        ->execute(['SKU-VOID-DEL-1', 'Voided only product', 'Consumables', 2000, 4000, 2]);
    $voidOnlyId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO sales(receipt_no, payment_method, subtotal, tax, total, created_by, status) VALUES(?,?,?,?,?,?,?)")
        ->execute(['RCPT-VOID-DEL-1', 'Cash', 4000, 0, 4000, (int)$admin['id'], 'VOID']);
    $voidOnlySaleId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sale_items(sale_id, product_id, product_name, quantity, unit_price, total) VALUES(?,?,?,?,?,?)')
        ->execute([$voidOnlySaleId, $voidOnlyId, 'Voided only product', 1, 4000, 4000]);
    $pdo->prepare('INSERT INTO stock_movements(product_id, quantity_delta, reason, reference, created_by) VALUES(?,?,?,?,?)')
        ->execute([$voidOnlyId, 1, 'VOID_SALE', 'RCPT-VOID-DEL-1', (int)$admin['id']]);

    $voidDeleted = product_delete($manager, ['id' => $voidOnlyId]);
    check('a product used only on a voided sale can be deleted', ($voidDeleted['ok'] ?? false) === true, json_encode($voidDeleted));
    $voidProductGone = $pdo->prepare('SELECT COUNT(*) FROM products WHERE id = ?');
    $voidProductGone->execute([$voidOnlyId]);
    check('the voided-only product leaves the catalogue', (int)$voidProductGone->fetchColumn() === 0);
    $voidSaleStays = $pdo->prepare('SELECT status FROM sales WHERE id = ?');
    $voidSaleStays->execute([$voidOnlySaleId]);
    check('the voided sale header is preserved', (string)$voidSaleStays->fetchColumn() === 'VOID');
    $voidLinesGone = $pdo->prepare('SELECT COUNT(*) FROM sale_items WHERE product_id = ?');
    $voidLinesGone->execute([$voidOnlyId]);
    check('the deleted product\'s voided sale lines are cleared', (int)$voidLinesGone->fetchColumn() === 0);
    $voidMovementsGone = $pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE product_id = ?');
    $voidMovementsGone->execute([$voidOnlyId]);
    check('the deleted product\'s void stock movements are cleared', (int)$voidMovementsGone->fetchColumn() === 0);

    $pdo->prepare('INSERT INTO quotations(quote_no, created_by) VALUES(?,?)')
        ->execute(['QT-DEL-1', (int)$admin['id']]);
    $quoteId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO quotation_items(quotation_id, product_id, product_name, quantity, unit_price, total) VALUES(?,?,?,?,?,?)')
        ->execute([$quoteId, $productId, 'Cordless Drill', 1, 12000, 12000]);
    $quoteBlock = $deleteBlocked($admin, $productId);
    check('a quotation line also blocks deletion',
        str_contains($quoteBlock, 'quotation line') && str_contains($quoteBlock, 'cannot be deleted'), $quoteBlock);

    // A product with no documents can go, stock and stock movements included.
    $pdo->prepare('INSERT INTO products(sku, name, category, buying_price, selling_price, quantity) VALUES(?,?,?,?,?,?)')
        ->execute(['SKU-DEL-1', 'Spare blade', 'Consumables', 2000, 4000, 3]);
    $spareId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO stock_movements(product_id, quantity_delta, reason, reference, created_by) VALUES(?,?,?,?,?)')
        ->execute([$spareId, 3, 'RESTOCK', 'GRN-DEL-1', (int)$admin['id']]);

    $deleted = product_delete($manager, ['id' => $spareId]);
    check('a manager can delete a product with no documents',
        ($deleted['ok'] ?? false) === true && (int)($deleted['quantity'] ?? 0) === 3, json_encode($deleted));
    $gone = $pdo->prepare('SELECT COUNT(*) FROM products WHERE id = ?');
    $gone->execute([$spareId]);
    check('the deleted product leaves the catalogue', (int)$gone->fetchColumn() === 0);
    $movementCount = $pdo->prepare('SELECT COUNT(*) FROM stock_movements WHERE product_id = ?');
    $movementCount->execute([$spareId]);
    check('the deleted product\'s stock movements are removed', (int)$movementCount->fetchColumn() === 0);
    $deleteAudit = $pdo->query("SELECT action, details FROM audit_logs WHERE action = 'DELETE_PRODUCT' ORDER BY id DESC LIMIT 1")->fetch();
    check('deleting a product writes an audit entry', ($deleteAudit['action'] ?? '') === 'DELETE_PRODUCT'
        && str_contains((string)($deleteAudit['details'] ?? ''), 'SKU-DEL-1')
        && str_contains((string)($deleteAudit['details'] ?? ''), '3 unit(s) in stock discarded'),
        json_encode($deleteAudit));

    $unknownDelete = $deleteBlocked($admin, 999999);
    check('deleting an unknown product is rejected', str_contains($unknownDelete, 'not found'), $unknownDelete);

    // --- Sequential default SKUs -----------------------------------------
    check('next default SKU starts at sku-0000001', next_product_sku() === 'sku-0000001', next_product_sku());
    $autoCreate = static fn (array $extra = []): array => product_create($admin, $extra + [
        'name' => 'Auto SKU Product',
        'category' => 'General',
        'buying_price' => '100',
        'selling_price' => '150',
        'vat_rate' => '0.16',
        'quantity' => '2',
    ]);
    $autoOne = $autoCreate(['sku' => '', 'name' => 'Auto SKU One']);
    check('creating without an SKU assigns sku-0000001',
        ($autoOne['sku'] ?? '') === 'sku-0000001' && (int)($autoOne['id'] ?? 0) > 0, json_encode($autoOne));
    $autoTwo = $autoCreate(['name' => 'Auto SKU Two']);
    check('the next new product gets sku-0000002', ($autoTwo['sku'] ?? '') === 'sku-0000002', json_encode($autoTwo));
    $customSku = $autoCreate(['sku' => 'CUSTOM-1', 'name' => 'Custom SKU Product']);
    check('a custom SKU is kept when supplied', ($customSku['sku'] ?? '') === 'CUSTOM-1', json_encode($customSku));
    $autoThree = $autoCreate(['name' => 'Auto SKU Three']);
    check('the sequence continues after a custom SKU', ($autoThree['sku'] ?? '') === 'sku-0000003', json_encode($autoThree));
    $pdo->prepare('INSERT INTO products(sku, name, category, buying_price, selling_price) VALUES(?,?,?,?,?)')
        ->execute(['sku-0000009', 'Higher Sequential SKU', 'General', 0, 0]);
    $autoFour = $autoCreate(['name' => 'Auto SKU Four']);
    check('the sequence advances past the highest existing SKU', ($autoFour['sku'] ?? '') === 'sku-0000010', json_encode($autoFour));

    // --- Wiring -----------------------------------------------------------
    $apiSource = (string)file_get_contents(__DIR__ . '/../api.php');
    $appSource = (string)file_get_contents(__DIR__ . '/../public/assets/app.js');
    $indexSource = (string)file_get_contents(__DIR__ . '/../public/index.php');
    check('product editing is limited to admins and managers', preg_match("/update_product'\\s*\\)\\s*\\{\\s*\\\$user\\s*=\\s*require_role\\(\\['ADMIN','MANAGER'\\]\\)/", $apiSource) === 1);
    check('product deletion is limited to admins and managers', preg_match("/delete_product'\\s*\\)\\s*\\{\\s*\\\$user\\s*=\\s*require_role\\(\\['ADMIN','MANAGER'\\]\\)/", $apiSource) === 1);
    check('the product edit helper is loaded by the API', str_contains($apiSource, "lib/products.php"));
    check('save_product uses the shared product creation helper', str_contains($apiSource, 'product_create($user, input_json())'));
    check('product list returns the next default SKU', str_contains($apiSource, "\$payload['next_sku'] = next_product_sku()"));
    check('add product form has an auto-default SKU field', str_contains($indexSource, 'id="productSku"'));
    check('add product form fills the next sequential SKU',
        str_contains($appSource, 'function nextProductSku')
        && str_contains($appSource, "padStart(7, '0')")
        && str_contains($appSource, 'syncProductSkuDefault(result.next_sku)'));
} finally {
    $cleanup();
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
