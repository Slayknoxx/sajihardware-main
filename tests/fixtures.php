<?php
declare(strict_types=1);

/**
 * Shared test fixtures.
 *
 * The application ships with an empty product catalogue, so suites that need a
 * populated one create their own rows here. Ids are 1-4 on a fresh database.
 *
 * @return array<int, int> Product ids in insertion order.
 */
function seed_catalog(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        'INSERT INTO products(sku, barcode, name, category, brand, buying_price, selling_price, quantity, supplied_quantity, reorder_level)
         VALUES(?,?,?,?,?,?,?,?,?,?)'
    );

    $rows = [
        ['SH-001', '600001', 'Cement 50kg', 'Building Materials', 'Bamburi', 68000, 79000, 80, 80, 15],
        ['SH-002', '600002', 'Binding Wire 20kg', 'Steel', 'Generic', 210000, 245000, 25, 25, 5],
        ['SH-003', '600003', 'PVC Pipe 1 inch', 'Plumbing', 'Pipelife', 24000, 32000, 70, 70, 10],
        ['SH-004', '600004', 'Roofing Nails 1kg', 'Fasteners', 'Generic', 18000, 26000, 100, 100, 20],
    ];

    $ids = [];
    foreach ($rows as $row) {
        $stmt->execute($row);
        $ids[] = (int)$pdo->lastInsertId();
    }

    return $ids;
}
