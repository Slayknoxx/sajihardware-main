<?php
declare(strict_types=1);

/**
 * Product catalogue creation, editing, and deletion.
 *
 * Prices and catalogue details can be changed without touching stock. Units
 * still move through restocking, and completed sales keep their own price
 * snapshots, so historical receipts and stock movements are never rewritten.
 */

/**
 * Return the next sequential default SKU, formatted sku-0000001 onwards.
 *
 * Only SKUs in the default pattern count towards the sequence, so existing
 * custom SKUs (for example SH-001) never block or shift the numbering. The
 * candidate is checked against the catalogue as well, so an unusual existing
 * value cannot collide with the generated one.
 */
function next_product_sku(): string
{
    $pdo = db();
    $highest = 0;
    foreach ($pdo->query('SELECT sku FROM products')->fetchAll() as $row) {
        if (preg_match('/^sku-(\d+)$/i', trim((string)$row['sku']), $matches)) {
            $highest = max($highest, (int)$matches[1]);
        }
    }

    $check = $pdo->prepare('SELECT 1 FROM products WHERE sku = ?');
    for ($number = $highest + 1; ; $number++) {
        $candidate = 'sku-' . str_pad((string)$number, 7, '0', STR_PAD_LEFT);
        $check->execute([$candidate]);
        if ($check->fetchColumn() === false) {
            return $candidate;
        }
    }
}

/**
 * Create a product, generating the next sequential SKU when none is supplied.
 *
 * @param array $user  Authenticated user (for the audit trail).
 * @param array $input Product fields from the add-product form.
 * @return array Summary of the new product.
 */
function product_create(array $user, array $input): array
{
    $quantity = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT);
    $buyingPrice = money_to_minor($input['buying_price'] ?? null);
    $sellingPrice = money_to_minor($input['selling_price'] ?? null);
    $vatRate = (float)($input['vat_rate'] ?? VAT_RATE);
    if ($quantity === false || $quantity < 0 || $buyingPrice < 0 || $sellingPrice < 0 || $vatRate < 0 || $vatRate > 1) {
        throw new InvalidArgumentException('Product quantity, prices, or VAT rate are invalid.');
    }

    $name = trim((string)($input['name'] ?? ''));
    $category = trim((string)($input['category'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('Product name is required.');
    }
    if ($category === '') {
        throw new InvalidArgumentException('Category is required.');
    }
    $sku = trim((string)($input['sku'] ?? ''));
    if (mb_strlen($sku) > 80) {
        throw new InvalidArgumentException('SKU must be 80 characters or fewer.');
    }

    $pdo = db();
    db_begin_immediate();
    try {
        if ($sku === '') {
            $sku = next_product_sku();
        }
        $duplicate = $pdo->prepare('SELECT id FROM products WHERE sku = ?');
        $duplicate->execute([$sku]);
        if ($duplicate->fetchColumn() !== false) {
            throw new InvalidArgumentException('Another product already uses that SKU.');
        }

        $stmt = $pdo->prepare('INSERT INTO products(sku, barcode, name, category, brand, image_path, barcode_image_path, warehouse, branch, buying_price, selling_price, quantity, reorder_level, supplier_id, supplied_quantity, vat_rate) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            $sku,
            $input['barcode'] ?? '',
            $name,
            $category,
            $input['brand'] ?? '',
            $input['image_path'] ?? '',
            $input['barcode_image_path'] ?? '',
            $input['warehouse'] ?? 'Main',
            $input['branch'] ?? 'Main',
            $buyingPrice,
            $sellingPrice,
            $quantity,
            (int)($input['reorder_level'] ?? 5),
            !empty($input['supplier_id']) ? (int)$input['supplier_id'] : null,
            $quantity,
            $vatRate,
        ]);
        $productId = (int)$pdo->lastInsertId();
        if ($quantity > 0) {
            $pdo->prepare('INSERT INTO stock_movements(product_id, quantity_delta, reason, reference, created_by) VALUES(?,?,?,?,?)')
                ->execute([$productId, $quantity, 'OPENING', 'product-create', (int)$user['id']]);
        }
        audit((string)($user['username'] ?? 'system'), 'CREATE_PRODUCT', $sku);

        db_commit();
        return ['ok' => true, 'id' => $productId, 'sku' => $sku];
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}

/**
 * Update a product's details and prices.
 *
 * Fields the caller leaves out keep their stored value, so a price-only edit
 * cannot blank the barcode, media paths, or supplier by accident. Buying price
 * is only changed for roles with the cost.view permission.
 *
 * @param array $user  Authenticated user (for the audit trail).
 * @param array $input id, sku, name, category, plus optional brand, barcode,
 *                     image_path, barcode_image_path, warehouse, branch,
 *                     buying_price, selling_price, vat_rate, reorder_level,
 *                     supplier_id, note.
 * @return array Summary of the update.
 */
function product_update(array $user, array $input): array
{
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) {
        throw new InvalidArgumentException('Choose a valid product to edit.');
    }

    $clean = static function (string $key, string $label, int $max, bool $required = false) use ($input): string {
        $value = trim((string)($input[$key] ?? ''));
        if ($required && $value === '') {
            throw new InvalidArgumentException($label . ' is required.');
        }
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException($label . ' must be ' . $max . ' characters or fewer.');
        }
        return $value;
    };
    $optional = static fn (string $key, string $label, int $max): ?string
        => array_key_exists($key, $input) ? $clean($key, $label, $max) : null;

    $sku = $clean('sku', 'SKU', 80, true);
    $name = $clean('name', 'Product name', 120, true);
    $category = $clean('category', 'Category', 80, true);
    $barcode = $optional('barcode', 'Barcode', 80);
    $brand = $optional('brand', 'Brand', 80);
    $imagePath = $optional('image_path', 'Product image path', 255);
    $barcodeImagePath = $optional('barcode_image_path', 'Barcode image path', 255);
    $warehouse = $optional('warehouse', 'Warehouse', 80);
    $branch = $optional('branch', 'Branch', 80);
    if ($warehouse === '') {
        $warehouse = 'Main';
    }
    if ($branch === '') {
        $branch = 'Main';
    }
    $note = $clean('note', 'Note', 200);

    $sellingRaw = $input['selling_price'] ?? null;
    if ($sellingRaw === null || trim((string)$sellingRaw) === '') {
        throw new InvalidArgumentException('Selling price is required.');
    }
    $sellingPrice = money_to_minor($sellingRaw);
    if ($sellingPrice < 0) {
        throw new InvalidArgumentException('Selling price cannot be negative.');
    }

    $canViewCost = role_has_permission((string)($user['role'] ?? ''), 'cost.view');
    $buyingPrice = null;
    $buyingRaw = $input['buying_price'] ?? null;
    if ($canViewCost && $buyingRaw !== null && trim((string)$buyingRaw) !== '') {
        $buyingPrice = money_to_minor($buyingRaw);
        if ($buyingPrice < 0) {
            throw new InvalidArgumentException('Buying price cannot be negative.');
        }
    }

    $vatRate = null;
    $vatRaw = $input['vat_rate'] ?? null;
    if ($vatRaw !== null && trim((string)$vatRaw) !== '') {
        if (!is_numeric($vatRaw)) {
            throw new InvalidArgumentException('VAT rate must be a number between 0 and 1.');
        }
        $vatRate = (float)$vatRaw;
        if ($vatRate < 0 || $vatRate > 1) {
            throw new InvalidArgumentException('VAT rate must be between 0 and 1 (0.16 = 16%).');
        }
    }

    $reorderLevel = null;
    if (($input['reorder_level'] ?? '') !== '' && $input['reorder_level'] !== null) {
        $reorderLevel = filter_var($input['reorder_level'], FILTER_VALIDATE_INT);
        if ($reorderLevel === false || $reorderLevel < 0 || $reorderLevel > 1000000) {
            throw new InvalidArgumentException('Reorder level must be a whole number between 0 and 1000000.');
        }
    }

    $supplierId = null;
    $supplierProvided = array_key_exists('supplier_id', $input);
    if ($supplierProvided && $input['supplier_id'] !== '' && $input['supplier_id'] !== null) {
        $supplierId = filter_var($input['supplier_id'], FILTER_VALIDATE_INT);
        if ($supplierId === false || $supplierId < 1) {
            throw new InvalidArgumentException('Choose a valid supplier.');
        }
    }

    $pdo = db();
    db_begin_immediate();
    try {
        $lookup = $pdo->prepare('SELECT * FROM products WHERE id = ?');
        $lookup->execute([$id]);
        $current = $lookup->fetch();
        if (!$current) {
            throw new InvalidArgumentException('Product not found.');
        }

        $duplicate = $pdo->prepare('SELECT id FROM products WHERE sku = ? AND id <> ?');
        $duplicate->execute([$sku, $id]);
        if ($duplicate->fetchColumn() !== false) {
            throw new InvalidArgumentException('Another product already uses that SKU.');
        }

        if ($supplierId !== null) {
            $supplier = $pdo->prepare('SELECT id FROM suppliers WHERE id = ?');
            $supplier->execute([$supplierId]);
            if ($supplier->fetchColumn() === false) {
                throw new InvalidArgumentException('Supplier not found.');
            }
        }

        $changes = [];
        $moneyChange = static fn (string $label, int $old, int $new): string
            => $label . ' ' . number_format(money_minor_to_major($old), 2, '.', '')
                . ' to ' . number_format(money_minor_to_major($new), 2, '.', '');
        $textChange = static fn (string $label, string $old, string $new): string
            => $label . ' "' . $old . '" to "' . $new . '"';

        if ($sku !== (string)$current['sku']) {
            $changes[] = $textChange('sku', (string)$current['sku'], $sku);
        }
        if ($name !== (string)$current['name']) {
            $changes[] = $textChange('name', (string)$current['name'], $name);
        }
        if ($category !== (string)$current['category']) {
            $changes[] = $textChange('category', (string)$current['category'], $category);
        }
        if ($barcode !== null && $barcode !== (string)$current['barcode']) {
            $changes[] = $textChange('barcode', (string)$current['barcode'], $barcode);
        }
        if ($brand !== null && $brand !== (string)$current['brand']) {
            $changes[] = $textChange('brand', (string)$current['brand'], $brand);
        }
        if ($imagePath !== null && $imagePath !== (string)$current['image_path']) {
            $changes[] = 'image path updated';
        }
        if ($barcodeImagePath !== null && $barcodeImagePath !== (string)$current['barcode_image_path']) {
            $changes[] = 'barcode image path updated';
        }
        if ($warehouse !== null && $warehouse !== (string)$current['warehouse']) {
            $changes[] = $textChange('warehouse', (string)$current['warehouse'], $warehouse);
        }
        if ($branch !== null && $branch !== (string)$current['branch']) {
            $changes[] = $textChange('branch', (string)$current['branch'], $branch);
        }
        if ($sellingPrice !== (int)$current['selling_price']) {
            $changes[] = $moneyChange('selling price', (int)$current['selling_price'], $sellingPrice);
        }
        $effectiveBuyingPrice = (int)$current['buying_price'];
        if ($buyingPrice !== null) {
            $effectiveBuyingPrice = $buyingPrice;
            if ($buyingPrice !== (int)$current['buying_price']) {
                $changes[] = $moneyChange('buying price', (int)$current['buying_price'], $buyingPrice);
            }
        }
        $effectiveVatRate = $vatRate ?? (float)$current['vat_rate'];
        if ($vatRate !== null && abs($vatRate - (float)$current['vat_rate']) > 0.000001) {
            $changes[] = 'vat rate ' . $current['vat_rate'] . ' to ' . $vatRate;
        }
        $effectiveReorderLevel = $reorderLevel ?? (int)$current['reorder_level'];
        if ($reorderLevel !== null && $reorderLevel !== (int)$current['reorder_level']) {
            $changes[] = 'reorder level ' . $current['reorder_level'] . ' to ' . $reorderLevel;
        }

        $currentSupplier = $current['supplier_id'] === null ? null : (int)$current['supplier_id'];
        $effectiveSupplierId = $supplierProvided ? $supplierId : $currentSupplier;
        if ($supplierProvided && $effectiveSupplierId !== $currentSupplier) {
            $changes[] = 'supplier ' . ($currentSupplier ?? 'none') . ' to ' . ($effectiveSupplierId ?? 'none');
        }

        $pdo->prepare(
            'UPDATE products SET sku = ?, barcode = ?, name = ?, category = ?, brand = ?,
                    image_path = ?, barcode_image_path = ?, warehouse = ?, branch = ?,
                    buying_price = ?, selling_price = ?, reorder_level = ?, supplier_id = ?, vat_rate = ?
             WHERE id = ?'
        )->execute([
            $sku,
            $barcode ?? (string)$current['barcode'],
            $name,
            $category,
            $brand ?? (string)$current['brand'],
            $imagePath ?? (string)$current['image_path'],
            $barcodeImagePath ?? (string)$current['barcode_image_path'],
            $warehouse ?? (string)$current['warehouse'],
            $branch ?? (string)$current['branch'],
            $effectiveBuyingPrice,
            $sellingPrice,
            $effectiveReorderLevel,
            $effectiveSupplierId,
            $effectiveVatRate,
            $id,
        ]);

        if ($changes !== []) {
            $details = $sku . ': ' . implode('; ', $changes);
            if ($note !== '') {
                $details .= ' | ' . $note;
            }
            audit((string)($user['username'] ?? 'system'), 'UPDATE_PRODUCT', $details);
        }

        db_commit();

        $result = [
            'ok' => true,
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'category' => $category,
            'brand' => $brand ?? (string)$current['brand'],
            'barcode' => $barcode ?? (string)$current['barcode'],
            'image_path' => $imagePath ?? (string)$current['image_path'],
            'barcode_image_path' => $barcodeImagePath ?? (string)$current['barcode_image_path'],
            'warehouse' => $warehouse ?? (string)$current['warehouse'],
            'branch' => $branch ?? (string)$current['branch'],
            'selling_price' => $sellingPrice,
            'vat_rate' => $effectiveVatRate,
            'reorder_level' => $effectiveReorderLevel,
            'supplier_id' => $effectiveSupplierId,
            'quantity' => (int)$current['quantity'],
            'changed' => $changes !== [],
            'changes' => $changes,
        ];
        if ($canViewCost) {
            $result['buying_price'] = $effectiveBuyingPrice;
            $result['old_buying_price'] = (int)$current['buying_price'];
        }
        $result['old_selling_price'] = (int)$current['selling_price'];

        return $result;
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}

/**
 * Delete a product that is not used by active documents.
 *
 * A product can only be removed while no active sale, quotation, purchase
 * order, or return refers to it. Voided sale lines do not block deletion: they
 * are cleared with the product while the voided sale header stays for void
 * reporting and audit history. Stock on hand is allowed to go with the
 * product; the confirmation dialog names the units and the audit entry records
 * them.
 *
 * @param array $user  Authenticated user (for the audit trail).
 * @param array $input id.
 * @return array Summary of the deletion.
 */
function product_delete(array $user, array $input): array
{
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) {
        throw new InvalidArgumentException('Choose a valid product to delete.');
    }

    $pdo = db();
    db_begin_immediate();
    try {
        $lookup = $pdo->prepare('SELECT id, sku, name, quantity FROM products WHERE id = ?');
        $lookup->execute([$id]);
        $product = $lookup->fetch();
        if (!$product) {
            throw new InvalidArgumentException('Product not found.');
        }

        // Documents and history that name this product. Stock movements are
        // operational and go with the product; the documents do not. Sale
        // lines on a voided sale are excluded because that sale no longer
        // represents stock or revenue.
        $saleStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM sale_items si
             LEFT JOIN sales s ON s.id = si.sale_id
             WHERE si.product_id = ? AND COALESCE(s.status, '') <> 'VOID'"
        );
        $saleStmt->execute([$id]);
        $activeSaleLines = (int)$saleStmt->fetchColumn();
        $found = [];
        if ($activeSaleLines > 0) {
            $found[] = $activeSaleLines . ' sale line' . ($activeSaleLines === 1 ? '' : 's');
        }
        $references = [
            'quotation line' => 'quotation_items',
            'purchase order line' => 'purchase_order_items',
            'return' => 'returns',
        ];
        foreach ($references as $label => $table) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE product_id = ?");
            $stmt->execute([$id]);
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) {
                $found[] = $count . ' ' . $label . ($count === 1 ? '' : 's');
            }
        }
        if ($found !== []) {
            throw new InvalidArgumentException(
                $product['sku'] . ' is used on ' . implode(', ', $found) . ' and cannot be deleted.'
            );
        }

        // Voided sale lines keep a product_id foreign key; clear them before
        // deleting the product row. The sale header remains so void totals and
        // audit history are preserved.
        $pdo->prepare(
            "DELETE FROM sale_items
             WHERE product_id = ? AND sale_id IN (SELECT id FROM sales WHERE status = 'VOID')"
        )->execute([$id]);
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);

        $details = $product['sku'] . ': ' . $product['name'];
        $quantity = (int)$product['quantity'];
        if ($quantity > 0) {
            $details .= ' | ' . $quantity . ' unit(s) in stock discarded';
        }
        audit((string)($user['username'] ?? 'system'), 'DELETE_PRODUCT', $details);

        db_commit();

        return [
            'ok' => true,
            'id' => $id,
            'sku' => (string)$product['sku'],
            'name' => (string)$product['name'],
            'quantity' => $quantity,
        ];
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}
