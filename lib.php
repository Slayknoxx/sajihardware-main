<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

final class SqliteResult
{
    private array $rows;
    private int $index = 0;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function fetch(): array|false
    {
        if (!isset($this->rows[$this->index])) {
            return false;
        }
        return $this->rows[$this->index++];
    }

    public function fetchAll(): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        if ($row === false) {
            return false;
        }
        $values = array_values($row);
        return $values[$column] ?? false;
    }
}

final class SqliteStatement
{
    private SQLite3 $db;
    private string $sql;
    private ?SqliteResult $lastResult = null;

    public function __construct(SQLite3 $db, string $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function execute(array $params = []): bool
    {
        $stmt = $this->db->prepare($this->sql);
        if (!$stmt) {
            throw new RuntimeException($this->db->lastErrorMsg());
        }
        foreach (array_values($params) as $index => $value) {
            $type = SQLITE3_TEXT;
            if (is_int($value)) {
                $type = SQLITE3_INTEGER;
            } elseif (is_float($value)) {
                $type = SQLITE3_FLOAT;
            } elseif ($value === null) {
                $type = SQLITE3_NULL;
            }
            $stmt->bindValue($index + 1, $value, $type);
        }
        $result = $stmt->execute();
        if ($result instanceof SQLite3Result) {
            $rows = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            $this->lastResult = new SqliteResult($rows);
            $result->finalize();
        }
        $stmt->close();
        return true;
    }

    public function fetch(): array|false
    {
        return $this->lastResult?->fetch() ?? false;
    }

    public function fetchAll(): array
    {
        return $this->lastResult?->fetchAll() ?? [];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->lastResult?->fetchColumn($column) ?? false;
    }

    public function rowCount(): int
    {
        return $this->lastResult !== null ? count($this->lastResult->fetchAll()) : 0;
    }
}

final class SqliteDb
{
    private SQLite3 $db;
    private bool $transactionOpen = false;

    public function __construct(string $path)
    {
        $this->db = new SQLite3($path);
        $this->db->enableExceptions(true);
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec('PRAGMA journal_mode = WAL');
        $this->exec('PRAGMA busy_timeout = 5000');
    }

    public function exec(string $sql): bool
    {
        return $this->db->exec($sql);
    }

    public function query(string $sql): SqliteResult
    {
        $result = $this->db->query($sql);
        if (!$result) {
            throw new RuntimeException($this->db->lastErrorMsg());
        }
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        $result->finalize();
        return new SqliteResult($rows);
    }

    public function prepare(string $sql): SqliteStatement
    {
        return new SqliteStatement($this->db, $sql);
    }

    public function beginTransaction(): bool
    {
        $this->transactionOpen = true;
        return $this->exec('BEGIN IMMEDIATE TRANSACTION');
    }

    public function commit(): bool
    {
        $this->transactionOpen = false;
        return $this->exec('COMMIT');
    }

    public function rollBack(): bool
    {
        $this->transactionOpen = false;
        return $this->exec('ROLLBACK');
    }

    public function inTransaction(): bool
    {
        return $this->transactionOpen;
    }

    public function lastInsertId(): string
    {
        return (string)$this->db->lastInsertRowID();
    }

    public function raw(): SQLite3
    {
        return $this->db;
    }
}

function db_begin_immediate(): void
{
    $connection = db();
    if ($connection instanceof PDO) {
        $connection->exec('BEGIN IMMEDIATE TRANSACTION');
        DbHolder::$immediateTransactionOpen = true;
        return;
    }
    $connection->beginTransaction();
}

function db_commit(): void
{
    $connection = db();
    if ($connection instanceof PDO) {
        $connection->exec('COMMIT');
        DbHolder::$immediateTransactionOpen = false;
        return;
    }
    $connection->commit();
}

function db_rollback(): void
{
    $connection = db();
    if ($connection instanceof PDO) {
        $connection->exec('ROLLBACK');
        DbHolder::$immediateTransactionOpen = false;
        return;
    }
    $connection->rollBack();
}

function db_in_transaction(): bool
{
    $connection = db();
    return DbHolder::$immediateTransactionOpen || ($connection instanceof PDO ? $connection->inTransaction() : $connection->inTransaction());
}

final class DbHolder
{
    public static PDO|SqliteDb|null $connection = null;
    public static bool $immediateTransactionOpen = false;
}

function db(): PDO|SqliteDb
{
    if (DbHolder::$connection instanceof PDO || DbHolder::$connection instanceof SqliteDb) {
        return DbHolder::$connection;
    }
    if (!is_dir(DATA_PATH)) {
        mkdir(DATA_PATH, 0775, true);
    }
    if (!is_dir(BACKUP_PATH)) {
        mkdir(BACKUP_PATH, 0775, true);
    }
    if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        DbHolder::$connection = new PDO('sqlite:' . DB_PATH);
        DbHolder::$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        DbHolder::$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        DbHolder::$connection->exec('PRAGMA foreign_keys = ON');
        DbHolder::$connection->exec('PRAGMA journal_mode = WAL');
        DbHolder::$connection->exec('PRAGMA busy_timeout = 5000');
        return DbHolder::$connection;
    }
    if (class_exists('SQLite3')) {
        DbHolder::$connection = new SqliteDb(DB_PATH);
        return DbHolder::$connection;
    }
    throw new RuntimeException('SQLite is not enabled in PHP. Enable pdo_sqlite or sqlite3 in php.ini, then restart the PHP server.');
}

/**
 * Release the current connection so the database file can be replaced (used by restore).
 */
function db_close(): void
{
    DbHolder::$connection = null;
    DbHolder::$immediateTransactionOpen = false;
}

/**
 * Read every application setting as a key => value map.
 */
function settings_all(): array
{
    $rows = db()->query('SELECT key, value FROM app_settings')->fetchAll();
    $settings = [];
    foreach ($rows as $row) {
        $settings[(string)$row['key']] = (string)$row['value'];
    }
    return $settings;
}

function settings_get(string $key, ?string $default = null): ?string
{
    $stmt = db()->prepare('SELECT value FROM app_settings WHERE key = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false || $value === null ? $default : (string)$value;
}

function settings_set(string $key, string $value): void
{
    $stmt = db()->prepare('INSERT INTO app_settings(key, value, updated_at) VALUES(?,?,CURRENT_TIMESTAMP)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP');
    $stmt->execute([$key, $value]);
}

function settings_forget(string $key): void
{
    db()->prepare('DELETE FROM app_settings WHERE key = ?')->execute([$key]);
}

function role_permissions_config(): array
{
    $defaults = [
        'ADMIN' => ['sale.void' => true, 'cost.view' => true, 'records.delete' => true, 'discount_max_percent' => 100],
        'MANAGER' => ['sale.void' => true, 'cost.view' => false, 'records.delete' => false, 'discount_max_percent' => 10],
        'EMPLOYEE' => ['sale.void' => false, 'cost.view' => false, 'records.delete' => false, 'discount_max_percent' => 5],
    ];
    $decoded = json_decode((string)settings_get('role_permissions', ''), true);
    if (!is_array($decoded)) {
        return $defaults;
    }

    foreach ($defaults as $role => $base) {
        $roleValues = is_array($decoded[$role] ?? null) ? $decoded[$role] : [];
        foreach (['sale.void', 'cost.view', 'records.delete'] as $permission) {
            $defaults[$role][$permission] = $role === 'ADMIN'
                ? true
                : (isset($roleValues[$permission]) ? (bool)$roleValues[$permission] : $base[$permission]);
        }
        $limit = $roleValues['discount_max_percent'] ?? $base['discount_max_percent'];
        $defaults[$role]['discount_max_percent'] = $role === 'ADMIN' ? 100 : max(0, min(100, (int)$limit));
    }
    return $defaults;
}

/**
 * Navigation pages each role may open. The employee workspace is deliberately
 * narrow: sales, the product catalogue, quotations, and personal settings.
 * Dashboard and Customers & Suppliers stay with ADMIN and MANAGER.
 */
function role_pages_config(): array
{
    return [
        'ADMIN' => ['dashboard', 'sales', 'products', 'people', 'quotations', 'analytics', 'cashflow', 'stockanalytics', 'admin', 'reports', 'settings'],
        'MANAGER' => ['dashboard', 'sales', 'products', 'people', 'quotations', 'analytics', 'cashflow', 'stockanalytics', 'admin', 'reports', 'settings'],
        'EMPLOYEE' => ['sales', 'products', 'quotations', 'settings'],
    ];
}

/**
 * Page ids a role may open, in the app's navigation order.
 *
 * @return array<int, string>
 */
function role_pages(string $role): array
{
    return role_pages_config()[$role] ?? [];
}

function role_has_permission(string $role, string $permission): bool
{
    $permissions = role_permissions_config();
    return (bool)($permissions[$role][$permission] ?? false);
}

function require_permission(string $permission): array
{
    $user = require_login();
    if (!role_has_permission((string)$user['role'], $permission)) {
        json_response(['error' => 'You do not have permission for this action'], 403);
    }
    return $user;
}

/**
 * Seed defaults once so licensing, branding and backups have stable values.
 */
function settings_seed(): void
{
    $defaults = [
        'company_name' => COMPANY_NAME,
        'company_email' => COMPANY_EMAIL,
        'company_location' => COMPANY_LOCATION,
        'company_phone' => '',
        'company_tagline' => 'Point of sale for growing shops',
        'receipt_footer' => 'Thank you for shopping with ' . COMPANY_NAME . '.',
        'brand_color' => '#a70437',
        'logo_path' => LOGO_WEB_PATH,
        'setup_completed' => '0',
        'vat_rate' => (string)VAT_RATE,
        'license_key' => '',
        'license_revoked' => '0',
        'license_last_checkin' => '',
        'license_last_seen_at' => '',
        'license_clock_tampered' => '0',
        'backup_auto_enabled' => '1',
        'backup_keep' => '30',
        'backup_last_at' => '',
        'integrity_last_run_date' => '',
        'session_timeout_minutes' => '30',
        'role_permissions' => json_encode([
            'ADMIN' => ['sale.void' => true, 'cost.view' => true, 'records.delete' => true, 'discount_max_percent' => 100],
            'MANAGER' => ['sale.void' => true, 'cost.view' => false, 'records.delete' => false, 'discount_max_percent' => 10],
            'EMPLOYEE' => ['sale.void' => false, 'cost.view' => false, 'records.delete' => false, 'discount_max_percent' => 5],
        ], JSON_THROW_ON_ERROR),
    ];
    foreach ($defaults as $key => $value) {
        if (settings_get($key) === null) {
            settings_set($key, $value);
        }
    }
    if (settings_get('install_id') === null || settings_get('install_id') === '') {
        settings_set('install_id', bin2hex(random_bytes(16)));
    }
    if (settings_get('trial_started_at') === null || settings_get('trial_started_at') === '') {
        settings_set('trial_started_at', gmdate('c'));
    }
    // Databases created while licensing was removed (1.3.0) can still carry
    // an old trial_started_at that would immediately lock the restored trial.
    // Start a fresh trial once on upgrade when no license key is stored.
    if (settings_get('license_restore_migrated') !== '1') {
        if (trim((string)(settings_get('license_key', '') ?? '')) === '') {
            settings_set('trial_started_at', gmdate('c'));
        }
        settings_set('license_last_seen_at', gmdate('c'));
        settings_set('license_clock_tampered', '0');
        settings_set('license_restore_migrated', '1');
    }
}

/**
 * Branding and company details used by the app shell and printed receipts.
 */
function company_profile(): array
{
    $name = (string)(settings_get('company_name', COMPANY_NAME) ?? COMPANY_NAME);
    return [
        'name' => $name,
        'email' => (string)(settings_get('company_email', COMPANY_EMAIL) ?? ''),
        'location' => (string)(settings_get('company_location', COMPANY_LOCATION) ?? ''),
        'phone' => (string)(settings_get('company_phone', '') ?? ''),
        'tagline' => (string)(settings_get('company_tagline', '') ?? ''),
        'footer' => (string)(settings_get('receipt_footer', 'Thank you for shopping with ' . $name . '.') ?? ''),
        'logo' => (string)(settings_get('logo_path', LOGO_WEB_PATH) ?? LOGO_WEB_PATH),
        'color' => (string)(settings_get('brand_color', '#a70437') ?? '#a70437'),
    ];
}


/**
 * Append a line to data/logs/app.log without ever throwing.
 */
function app_log(string $message, bool $sensitive = false, string $level = 'error'): void
{
    try {
        $dir = DATA_PATH . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . DIRECTORY_SEPARATOR . 'app.log';
        $maxBytes = 2 * 1024 * 1024;
        if (is_file($path) && (int)filesize($path) >= $maxBytes) {
            $keep = 4;
            for ($index = $keep; $index >= 1; $index--) {
                $from = $path . '.' . $index;
                $to = $path . '.' . ($index + 1);
                if ($index === $keep && is_file($from)) {
                    unlink($from);
                }
                if (is_file($from)) {
                    rename($from, $to);
                }
            }
            if (is_file($path)) {
                rename($path, $path . '.1');
            }
        }
        $record = [
            'timestamp' => gmdate(DATE_ATOM),
            'level' => in_array($level, ['debug', 'info', 'warning', 'error', 'critical'], true) ? $level : 'error',
            'message' => $sensitive ? '[REDACTED]' : $message,
        ];
        file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL, FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        if (!$sensitive) {
            error_log($message);
        }
    }
}

function run_integrity_checks(): array
{
    $findings = [];
    $integrity = strtolower((string)db()->query('PRAGMA integrity_check')->fetchColumn());
    if ($integrity !== 'ok') {
        $findings[] = ['check' => 'database_integrity', 'details' => $integrity];
    }

    foreach (db()->query('PRAGMA foreign_key_check')->fetchAll() as $row) {
        $findings[] = [
            'check' => 'foreign_key',
            'details' => ['table' => $row['table'] ?? '', 'rowid' => $row['rowid'] ?? null, 'parent' => $row['parent'] ?? ''],
        ];
    }

    foreach (db()->query("SELECT p.id, p.sku, p.quantity, COALESCE(SUM(m.quantity_delta), 0) AS ledger_quantity
        FROM products p
        LEFT JOIN stock_movements m ON m.product_id = p.id
        GROUP BY p.id
        HAVING p.quantity <> COALESCE(SUM(m.quantity_delta), 0)")->fetchAll() as $row) {
        $findings[] = [
            'check' => 'stock_ledger',
            'details' => ['product_id' => (int)$row['id'], 'sku' => (string)$row['sku'], 'stock' => (int)$row['quantity'], 'ledger' => (int)$row['ledger_quantity']],
        ];
    }

    foreach (db()->query("SELECT id, sku, quantity FROM products WHERE quantity < 0")->fetchAll() as $row) {
        $findings[] = [
            'check' => 'negative_stock',
            'details' => ['product_id' => (int)$row['id'], 'sku' => (string)$row['sku'], 'stock' => (int)$row['quantity']],
        ];
    }

    $status = $findings === [] ? 'OK' : 'FAILED';
    db()->prepare('INSERT INTO integrity_runs(status, findings_json, completed_at) VALUES(?,?,CURRENT_TIMESTAMP)')
        ->execute([$status, json_encode($findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
    if ($findings !== []) {
        app_log('Database integrity check found ' . count($findings) . ' issue(s).', false, 'warning');
    }
    return ['status' => $status, 'findings' => $findings];
}

function integrity_check_if_due(): void
{
    $today = gmdate('Y-m-d');
    if ((string)(settings_get('integrity_last_run_date', '') ?? '') === $today) {
        return;
    }
    try {
        $result = run_integrity_checks();
        settings_set('integrity_last_run_date', $today);
        if ($result['status'] !== 'OK') {
            app_log('Daily database integrity check failed: ' . json_encode($result['findings'], JSON_UNESCAPED_SLASHES), false, 'warning');
        }
    } catch (Throwable $e) {
        app_log('Daily database integrity check could not complete: ' . $e->getMessage(), false, 'critical');
        try {
            settings_set('integrity_last_run_date', $today);
        } catch (Throwable $settingsError) {
            app_log('Could not record daily integrity-check date: ' . $settingsError->getMessage(), false, 'critical');
        }
    }
}

function money_to_minor(mixed $value): int
{
    $text = trim((string)$value);
    if ($text === '' || !preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $text, $matches)) {
        throw new InvalidArgumentException('Enter a valid monetary amount.');
    }
    $wholeText = ltrim($matches[2], '0');
    $wholeText = $wholeText === '' ? '0' : $wholeText;
    $maxWholeText = (string)intdiv(PHP_INT_MAX, 100);
    if (strlen($wholeText) > strlen($maxWholeText)
        || (strlen($wholeText) === strlen($maxWholeText) && strcmp($wholeText, $maxWholeText) > 0)) {
        throw new InvalidArgumentException('Monetary amount is too large.');
    }
    $fraction = $matches[3] ?? '';
    $wholeMinor = (int)$wholeText * 100;
    $fractionMinor = (int)str_pad(substr($fraction, 0, 2), 2, '0');
    if ($fractionMinor > PHP_INT_MAX - $wholeMinor) {
        throw new InvalidArgumentException('Monetary amount is too large.');
    }
    $minor = $wholeMinor + $fractionMinor;
    if (isset($fraction[2]) && $fraction[2] >= '5') {
        if ($minor === PHP_INT_MAX) {
            throw new InvalidArgumentException('Monetary amount is too large.');
        }
        $minor++;
    }
    return ($matches[1] ?? '') === '-' ? -$minor : $minor;
}

function money_minor_to_major(int|float|string|null $minor): float
{
    return round((float)$minor / 100, 2);
}

function money_json_format(mixed $value, ?string $key = null): mixed
{
    static $moneyFields = [
        'buying_price' => true, 'selling_price' => true, 'balance' => true,
        'salary' => true, 'opening_float' => true, 'cash_declared' => true,
        'subtotal' => true, 'tax' => true, 'discount' => true, 'total' => true,
        'amount_paid' => true, 'change_due' => true, 'unit_price' => true,
        'amount' => true, 'vat_amount' => true, 'cash_sales' => true,
        'total_sales' => true, 'total_expenses' => true, 'other_income' => true,
        'other_expenses' => true, 'net_cash' => true, 'income' => true,
        'expenses' => true, 'stock_value' => true,
        'revenue' => true, 'gross_subtotal' => true, 'gross_profit' => true,
        'avg_basket' => true, 'discounts' => true, 'vat' => true,
        'cash_revenue' => true, 'mpesa_revenue' => true, 'pending_amount' => true,
        'void_value' => true, 'at_cost' => true,
        'at_retail' => true, 'potential_margin' => true, 'profit' => true,
        'cost_price' => true, 'unit_cost' => true, 'cash_expected' => true,
        'variance' => true, 'outstanding' => true, 'returns_amount' => true,
        'cash_in' => true, 'cash_out' => true, 'cash_refunds' => true,
        'net_revenue' => true, 'other_revenue' => true, 'cost' => true,
        'line_revenue' => true, 'costed_revenue' => true,
        'current' => true, '31_60' => true, '61_90' => true, 'over_90' => true,
        'supplier_balance' => true,
        'taxable_sales' => true, 'output_vat' => true, 'input_vat' => true,
        'vat_payable' => true, 'vat_credit' => true, 'purchases_total' => true,
        'purchase_orders_total' => true, 'stock_purchase_expenses' => true,
    ];
    if ($key !== null && isset($moneyFields[$key]) && is_numeric($value)) {
        return money_minor_to_major($value);
    }
    if (!is_array($value)) {
        return $value;
    }
    $formatted = [];
    foreach ($value as $itemKey => $item) {
        $formatted[$itemKey] = money_json_format($item, is_string($itemKey) ? $itemKey : null);
    }
    return $formatted;
}

function run_schema_migrations(): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 1')->fetchColumn();
    if ($applied > 0) {
        return;
    }

    $moneyColumns = [
        'products' => ['buying_price', 'selling_price'],
        'customers' => ['balance'],
        'suppliers' => ['balance'],
        'employees' => ['salary'],
        'cash_shifts' => ['opening_float', 'cash_declared'],
        'sales' => ['subtotal', 'tax', 'discount', 'total', 'amount_paid', 'change_due', 'vat_amount'],
        'sale_items' => ['unit_price', 'total'],
        'returns' => ['amount'],
        'expenses' => ['amount'],
        'cash_transactions' => ['amount'],
        'quotations' => ['subtotal', 'tax', 'discount', 'total'],
        'quotation_items' => ['unit_price', 'total'],
        'purchase_orders' => ['total'],
    ];

    db_begin_immediate();
    try {
        foreach ($moneyColumns as $table => $columns) {
            $knownColumns = array_column(db()->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
            foreach ($columns as $column) {
                if (in_array($column, $knownColumns, true)) {
                    db()->exec('UPDATE ' . $table . ' SET ' . $column . ' = CAST(ROUND(COALESCE(' . $column . ', 0) * 100.0) AS INTEGER)');
                }
            }
        }
        db()->exec("INSERT INTO stock_movements(product_id, quantity_delta, reason, reference)
            SELECT p.id, p.quantity, 'OPENING', 'migration-v1'
            FROM products p
            WHERE NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.product_id = p.id)");
        db()->exec('INSERT INTO schema_migrations(version) VALUES(1)');
        db_commit();
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}

function record_admin_password_migration_once(): void
{
    $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 2')->fetchColumn();
    if ($applied > 0) {
        return;
    }

    db_begin_immediate();
    try {
        $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 2')->fetchColumn();
        if ($applied > 0) {
            db_commit();
            return;
        }
        db()->prepare('INSERT INTO schema_migrations(version) VALUES(2)')->execute();
        db_commit();
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}

function restore_default_admin_password_once(): void
{
    $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 4')->fetchColumn();
    if ($applied > 0) {
        return;
    }

    db_begin_immediate();
    try {
        $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 4')->fetchColumn();
        if ($applied > 0) {
            db_commit();
            return;
        }

        $admin = db()->prepare('SELECT id FROM users WHERE username = ?');
        $admin->execute(['admin']);
        $adminId = $admin->fetchColumn();
        if ($adminId !== false) {
            db()->prepare("UPDATE users SET password_hash = ?, role = 'ADMIN', active = 1, must_change_password = 1, session_version = session_version + 1 WHERE id = ?")
                ->execute([hash_password_local('admin123'), (int)$adminId]);
            db()->prepare('DELETE FROM login_attempts WHERE username = ?')->execute(['admin']);
        }
        db()->exec('INSERT OR IGNORE INTO schema_migrations(version) VALUES(3)');
        db()->prepare('INSERT INTO schema_migrations(version) VALUES(4)')->execute();
        db_commit();
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}

/**
 * Existing installations that still use the documented default admin password
 * must change it on next sign-in. Accounts that already chose their own
 * password are left untouched.
 */
function flag_default_admin_password_if_needed(): void
{
    $admin = db()->prepare('SELECT id, password_hash, must_change_password FROM users WHERE username = ?');
    $admin->execute(['admin']);
    $row = $admin->fetch();
    if ($row && verify_password_local('admin123', (string)$row['password_hash']) && (int)$row['must_change_password'] === 0) {
        db()->prepare('UPDATE users SET must_change_password = 1, active = 1 WHERE id = ?')
            ->execute([(int)$row['id']]);
    }
}

function mark_default_admin_password_once(): void
{
    $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 5')->fetchColumn();
    if ($applied > 0) {
        return;
    }

    db_begin_immediate();
    try {
        $applied = (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version = 5')->fetchColumn();
        if ($applied > 0) {
            db_commit();
            return;
        }
        flag_default_admin_password_if_needed();
        db()->prepare('INSERT INTO schema_migrations(version) VALUES(5)')->execute();
        db_commit();
    } catch (Throwable $e) {
        if (db_in_transaction()) {
            db_rollback();
        }
        throw $e;
    }
}

function hash_password_local(string $password): string
{
    return password_hash($password, PASSWORD_DEFAULT);
}

function verify_password_local(string $password, string $hash): bool
{
    return password_verify($password, $hash);
}

/**
 * Generate a strong temporary password for an administrator-issued reset.
 */
function generate_temp_password(): string
{
    return 'Dukani-' . bin2hex(random_bytes(5)) . '!';
}

function ensure_table_columns(string $table, array $columns): void
{
    $db = db();
    $existing = $db->query('PRAGMA table_info(' . $table . ')')->fetchAll();
    $names = [];
    foreach ($existing as $column) {
        $names[] = $column['name'];
    }

    foreach ($columns as $name => $definition) {
        if (!in_array($name, $names, true)) {
            $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $name . ' ' . $definition);
        }
    }
}

function init_db(): void
{
    $pdo = db();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            full_name TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK(role IN ('ADMIN','MANAGER','EMPLOYEE')),
            branch TEXT NOT NULL DEFAULT 'Main',
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT NOT NULL UNIQUE,
            barcode TEXT NOT NULL DEFAULT '',
            name TEXT NOT NULL,
            category TEXT NOT NULL,
            brand TEXT NOT NULL DEFAULT '',
            image_path TEXT NOT NULL DEFAULT '',
            barcode_image_path TEXT NOT NULL DEFAULT '',
            warehouse TEXT NOT NULL DEFAULT 'Main',
            branch TEXT NOT NULL DEFAULT 'Main',
            buying_price INTEGER NOT NULL DEFAULT 0,
            selling_price INTEGER NOT NULL DEFAULT 0,
            quantity INTEGER NOT NULL DEFAULT 0,
            reorder_level INTEGER NOT NULL DEFAULT 5,
            supplier_id INTEGER,
            supplied_quantity INTEGER NOT NULL DEFAULT 0,
            vat_rate REAL NOT NULL DEFAULT 0.16,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '',
            kra_pin TEXT NOT NULL DEFAULT '',
            balance INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS suppliers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '',
            kra_pin TEXT NOT NULL DEFAULT '',
            balance INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS employees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            role TEXT NOT NULL,
            salary INTEGER NOT NULL DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS branches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            location TEXT NOT NULL DEFAULT '',
            phone TEXT NOT NULL DEFAULT '',
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS cash_shifts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            opened_by INTEGER NOT NULL,
            opening_float INTEGER NOT NULL,
            cash_declared INTEGER,
            status TEXT NOT NULL DEFAULT 'OPEN',
            opened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            closed_at TEXT,
            FOREIGN KEY(opened_by) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS receipt_sequence (
            id INTEGER PRIMARY KEY AUTOINCREMENT
        );
        CREATE TABLE IF NOT EXISTS sales (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            receipt_no TEXT NOT NULL UNIQUE,
            customer_id INTEGER,
            customer_name TEXT NOT NULL DEFAULT 'Walk-in Customer',
            payment_method TEXT NOT NULL,
            subtotal INTEGER NOT NULL,
            tax INTEGER NOT NULL,
            discount INTEGER NOT NULL DEFAULT 0,
            total INTEGER NOT NULL,
            amount_paid INTEGER NOT NULL DEFAULT 0,
            change_due INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'COMPLETED',
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(customer_id) REFERENCES customers(id),
            FOREIGN KEY(created_by) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS sale_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL,
            product_id INTEGER NOT NULL,
            product_name TEXT NOT NULL,
            quantity INTEGER NOT NULL,
            unit_price INTEGER NOT NULL,
            total INTEGER NOT NULL,
            FOREIGN KEY(sale_id) REFERENCES sales(id),
            FOREIGN KEY(product_id) REFERENCES products(id)
        );
        CREATE TABLE IF NOT EXISTS held_sales (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            hold_no TEXT NOT NULL UNIQUE,
            customer_name TEXT NOT NULL DEFAULT '',
            cart_json TEXT NOT NULL,
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS returns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            receipt_no TEXT NOT NULL,
            amount INTEGER NOT NULL,
            reason TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'PENDING',
            created_by INTEGER NOT NULL,
            refund_method TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS expenses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            category TEXT NOT NULL,
            amount INTEGER NOT NULL,
            paid_by TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS cash_transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL CHECK(type IN ('INCOME','EXPENSE')),
            category TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            amount INTEGER NOT NULL,
            reference TEXT NOT NULL DEFAULT '',
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(created_by) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS quotations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_no TEXT NOT NULL UNIQUE,
            customer_id INTEGER,
            customer_name TEXT NOT NULL DEFAULT 'Walk-in Customer',
            customer_kra_pin TEXT NOT NULL DEFAULT '',
            subtotal INTEGER NOT NULL DEFAULT 0,
            tax INTEGER NOT NULL DEFAULT 0,
            discount INTEGER NOT NULL DEFAULT 0,
            total INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'DRAFT',
            valid_until TEXT,
            converted_sale_id INTEGER,
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(customer_id) REFERENCES customers(id),
            FOREIGN KEY(created_by) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS quotation_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quotation_id INTEGER NOT NULL,
            product_id INTEGER NOT NULL,
            product_name TEXT NOT NULL,
            quantity INTEGER NOT NULL,
            unit_price INTEGER NOT NULL,
            total INTEGER NOT NULL,
            FOREIGN KEY(quotation_id) REFERENCES quotations(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES products(id)
        );
        CREATE TABLE IF NOT EXISTS purchase_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            supplier_id INTEGER NOT NULL,
            po_number TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT 'DRAFT',
            total INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(supplier_id) REFERENCES suppliers(id)
        );
        CREATE TABLE IF NOT EXISTS sync_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity TEXT NOT NULL,
            entity_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'PENDING',
            retry_count INTEGER NOT NULL DEFAULT 0,
            error_message TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            synced_at TEXT
        );
        CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor TEXT NOT NULL,
            action TEXT NOT NULL,
            details TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS checkout_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            idempotency_key TEXT NOT NULL,
            request_hash TEXT NOT NULL,
            response_json TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(user_id, idempotency_key),
            FOREIGN KEY(user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS stock_movements (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL,
            quantity_delta INTEGER NOT NULL,
            reason TEXT NOT NULL,
            reference TEXT NOT NULL DEFAULT '',
            created_by INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(product_id) REFERENCES products(id),
            FOREIGN KEY(created_by) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS integrity_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status TEXT NOT NULL,
            findings_json TEXT NOT NULL DEFAULT '[]',
            started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at TEXT
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL DEFAULT '',
            ip TEXT NOT NULL DEFAULT '',
            success INTEGER NOT NULL DEFAULT 0,
            attempted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_login_attempts_lookup ON login_attempts(username, ip, attempted_at);
    ");

    ensure_table_columns('users', [
        'must_change_password' => 'INTEGER NOT NULL DEFAULT 0',
        'session_version' => 'INTEGER NOT NULL DEFAULT 0',
    ]);
    ensure_table_columns('sales', [
        'cashier_name' => 'TEXT NOT NULL DEFAULT ""',
        'paid_at' => 'TEXT',
        'vat_amount' => 'INTEGER NOT NULL DEFAULT 0',
        'vat_rate' => 'REAL NOT NULL DEFAULT 0.16',
        'quotation_id' => 'INTEGER',
        'branch_id' => 'INTEGER',
    ]);
    ensure_table_columns('products', [
        'supplier_id' => 'INTEGER',
        'supplied_quantity' => 'INTEGER NOT NULL DEFAULT 0',
        'vat_rate' => 'REAL NOT NULL DEFAULT 0.16',
    ]);
    ensure_table_columns('quotations', [
        'converted_sale_id' => 'INTEGER',
        'customer_kra_pin' => 'TEXT NOT NULL DEFAULT ""',
    ]);
    ensure_table_columns('sale_items', [
        'cost_price' => 'INTEGER',
    ]);
    ensure_table_columns('returns', [
        'sale_id' => 'INTEGER',
        'sale_item_id' => 'INTEGER',
        'product_id' => 'INTEGER',
        'quantity' => 'INTEGER NOT NULL DEFAULT 0',
        'unit_price' => 'INTEGER NOT NULL DEFAULT 0',
        'refund_method' => 'TEXT NOT NULL DEFAULT ""',
    ]);
    ensure_table_columns('purchase_orders', [
        'created_by' => 'INTEGER',
        'expected_at' => 'TEXT',
        'received_at' => 'TEXT',
        'notes' => 'TEXT NOT NULL DEFAULT ""',
    ]);
    ensure_table_columns('cash_shifts', [
        'closed_by' => 'INTEGER',
        'cash_expected' => 'INTEGER',
        'variance' => 'INTEGER',
    ]);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS purchase_order_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_order_id INTEGER NOT NULL,
            product_id INTEGER NOT NULL,
            product_name TEXT NOT NULL DEFAULT '',
            quantity INTEGER NOT NULL,
            received_quantity INTEGER NOT NULL DEFAULT 0,
            unit_cost INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES products(id)
        );
        CREATE TABLE IF NOT EXISTS customer_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL,
            amount INTEGER NOT NULL,
            method TEXT NOT NULL DEFAULT 'Cash',
            reference TEXT NOT NULL DEFAULT '',
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(customer_id) REFERENCES customers(id),
            FOREIGN KEY(created_by) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS supplier_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            supplier_id INTEGER NOT NULL,
            amount INTEGER NOT NULL,
            method TEXT NOT NULL DEFAULT 'Cash',
            reference TEXT NOT NULL DEFAULT '',
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(supplier_id) REFERENCES suppliers(id),
            FOREIGN KEY(created_by) REFERENCES users(id)
        );
    ");

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sales_created_at ON sales(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sales_status_created_at ON sales(status, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_expenses_created_at ON expenses(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stock_movements_product_id ON stock_movements(product_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stock_movements_created_at ON stock_movements(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sale_items_sale_id ON sale_items(sale_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_returns_created_at ON returns(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sales_branch_id ON sales(branch_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_purchase_order_items_po ON purchase_order_items(purchase_order_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_payments_customer ON customer_payments(customer_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_customer_payments_created_at ON customer_payments(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_supplier_payments_supplier ON supplier_payments(supplier_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_supplier_payments_created_at ON supplier_payments(created_at)');
    $pdo->exec('UPDATE products SET supplied_quantity = quantity + COALESCE((SELECT SUM(quantity) FROM sale_items WHERE sale_items.product_id = products.id), 0) WHERE supplied_quantity = 0');

    run_schema_migrations();
    settings_seed();

    $adminExists = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE username = "admin"')->fetchColumn();
    if ($adminExists === 0) {
        $stmt = $pdo->prepare('INSERT INTO users(username, full_name, password_hash, role, branch, must_change_password) VALUES(?,?,?,?,?,1)');
        $stmt->execute(['admin', 'System Administrator', hash_password_local('admin123'), 'ADMIN', 'Main']);
    }
    record_admin_password_migration_once();
    restore_default_admin_password_once();
    mark_default_admin_password_once();
    if ((int)$pdo->query('SELECT COUNT(*) FROM branches')->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO branches(name, location, phone) VALUES(?,?,?)')->execute(['Main', COMPANY_LOCATION, '']);
    }
    $pdo->exec("INSERT INTO stock_movements(product_id, quantity_delta, reason, reference)
        SELECT p.id, p.quantity, 'OPENING', 'initial-stock'
        FROM products p
        WHERE NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.product_id = p.id)");
}

/**
 * Return the logged-in user, refreshed against the database.
 *
 * The session only stores an id; the account is re-read on every request so a
 * deleted/deactivated user, a changed role, or a database restored from a
 * different snapshot cannot keep using an old session cookie. Returns null when
 * the session is missing or no longer maps to an active account.
 */
function session_current_user(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $sessionUser = $_SESSION['user'] ?? null;
    if (!is_array($sessionUser) || empty($sessionUser['id'])) {
        return null;
    }

    $stmt = db()->prepare('SELECT id, username, full_name, role, branch, session_version, must_change_password FROM users WHERE id = ? AND active = 1');
    $stmt->execute([(int)$sessionUser['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        $_SESSION = [];
        return null;
    }

    // Guard against id reuse after a restore: the stored username must still
    // identify the same account.
    if ((string)($sessionUser['username'] ?? '') !== (string)$row['username']) {
        $_SESSION = [];
        return null;
    }

    // A password reset (admin or CLI) bumps session_version and signs out
    // every existing session for that account.
    if ((int)($sessionUser['session_version'] ?? 0) !== (int)$row['session_version']) {
        $_SESSION = [];
        return null;
    }

    $user = [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
        'full_name' => (string)$row['full_name'],
        'role' => (string)$row['role'],
        'branch' => (string)$row['branch'],
        'session_version' => (int)$row['session_version'],
        'must_change_password' => !empty($row['must_change_password']),
    ];
    $_SESSION['user'] = $user;
    return $user;
}

function require_login(): array
{
    $user = session_current_user();
    if ($user === null) {
        json_response(['error' => 'Authentication required'], 401);
    }
    return $user;
}

function require_role(array $roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        json_response(['error' => 'You do not have permission for this action'], 403);
    }
    return $user;
}

function input_json(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $form = [];
        parse_str($raw, $form);
        if (!empty($form)) {
            return $form;
        }
    }

    if (!empty($_POST)) {
        return $_POST;
    }

    return [];
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(money_json_format($data), JSON_PRETTY_PRINT);
    exit;
}

function audit(string $actor, string $action, string $details = ''): void
{
    db()->prepare('INSERT INTO audit_logs(actor, action, details) VALUES(?,?,?)')->execute([$actor, $action, $details]);
}

/**
 * Receipt payload for a sale (header, lines and company branding). Returned by
 * checkout so a cashier can print the sale they just created without calling
 * the supervisor-protected reprint endpoint.
 */
function sale_receipt_payload(int $saleId): ?array
{
    $stmt = db()->prepare('SELECT * FROM sales WHERE id = ?');
    $stmt->execute([$saleId]);
    $sale = $stmt->fetch();
    if (!$sale) {
        return null;
    }
    $items = db()->prepare('SELECT * FROM sale_items WHERE sale_id = ?');
    $items->execute([$saleId]);
    return [
        'sale' => $sale,
        'items' => $items->fetchAll(),
        'company' => company_profile(),
    ];
}

function backup_unlink_file(string $path): bool
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        if (!file_exists($path)) {
            return true;
        }
        if (@unlink($path)) {
            return true;
        }
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return true;
        }
        if ($attempt < 4) {
            usleep(100000);
        }
    }
    return !file_exists($path);
}

function backup_rename_file(string $from, string $to): bool
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        if (@rename($from, $to)) {
            return true;
        }
        clearstatcache(true, $from);
        clearstatcache(true, $to);
        if (!file_exists($from) && file_exists($to)) {
            return true;
        }
        if ($attempt < 4) {
            usleep(100000);
        }
    }
    return false;
}

/**
 * Copy a database file (plus any non-empty WAL sidecar) to a working path so
 * validation and restore never create SQLite sidecars inside data/backups.
 */
function backup_copy_database(string $source, string $destination): void
{
    if (!is_file($source) || !is_readable($source)) {
        throw new RuntimeException('That file is not a readable Dukani POS backup.');
    }
    foreach ([$destination, $destination . '-wal', $destination . '-shm'] as $path) {
        backup_unlink_file($path);
    }
    if (!@copy($source, $destination)) {
        throw new RuntimeException('That file could not be read from the backup folder.');
    }
    $wal = $source . '-wal';
    if (is_file($wal) && (int)filesize($wal) > 0) {
        if (!@copy($wal, $destination . '-wal')) {
            throw new RuntimeException('That file could not be read from the backup folder.');
        }
    }
}

/**
 * Turn a copied snapshot into a self-contained rollback-journal database and
 * remove any WAL sidecars left by opening it.
 */
function backup_convert_to_delete_journal(string $path): void
{
    $handle = null;
    try {
        $handle = new SQLite3($path);
        $handle->enableExceptions(true);
        $handle->exec('PRAGMA journal_mode = DELETE');
    } finally {
        if ($handle instanceof SQLite3) {
            $handle->close();
        }
        foreach ([$path . '-wal', $path . '-shm'] as $sidecar) {
            if (is_file($sidecar)) {
                backup_unlink_file($sidecar);
            }
        }
    }
}

function create_backup(string $label = 'manual'): string
{
    if (!class_exists('SQLite3')) {
        throw new RuntimeException('The SQLite3 PHP extension is required for database backup.');
    }
    if (!is_dir(BACKUP_PATH)) {
        mkdir(BACKUP_PATH, 0775, true);
    }
    db_close();
    gc_collect_cycles();
    $live = new SQLite3(DB_PATH);
    $live->exec('PRAGMA wal_checkpoint(FULL)');
    $live->close();
    $file = BACKUP_PATH . DIRECTORY_SEPARATOR . 'backup_' . preg_replace('/[^a-z0-9_-]/i', '-', $label) . '_' . date('Ymd_His') . '.sqlite3';
    $source = new SQLite3(DB_PATH);
    $backup = new SQLite3($file);
    $source->backup($backup);
    $backup->close();
    $source->close();
    backup_convert_to_delete_journal($file);
    return $file;
}

function backup_path_for(string $name): string
{
    $name = basename(trim($name));
    if (!preg_match('/^backup_[A-Za-z0-9_-]+\.sqlite3$/', $name)) {
        throw new InvalidArgumentException('Invalid backup file name');
    }
    $path = BACKUP_PATH . DIRECTORY_SEPARATOR . $name;
    $realPath = realpath($path);
    $realDir = realpath(BACKUP_PATH);
    if ($realPath === false || $realDir === false) {
        throw new InvalidArgumentException('Backup file not found');
    }
    $normalizedPath = strtolower(str_replace('/', '\\', $realPath));
    $normalizedDir = strtolower(rtrim(str_replace('/', '\\', $realDir), '\\')) . '\\';
    if (!str_starts_with($normalizedPath, $normalizedDir)) {
        throw new InvalidArgumentException('Backup file is outside the backup folder');
    }
    return $realPath;
}

function backup_list(): array
{
    if (!is_dir(BACKUP_PATH)) {
        return [];
    }
    $files = glob(BACKUP_PATH . DIRECTORY_SEPARATOR . 'backup_*.sqlite3') ?: [];
    $rows = [];
    foreach ($files as $file) {
        $name = basename($file);
        $label = 'manual';
        if (preg_match('/^backup_([A-Za-z0-9_-]+?)_\d{8}_\d{6}\.sqlite3$/', $name, $m)) {
            $label = $m[1];
        }
        $rows[] = [
            'file' => $name,
            'label' => $label,
            'size' => is_file($file) ? (int)filesize($file) : 0,
            'created_at' => is_file($file) ? date(DATE_ATOM, (int)filemtime($file)) : '',
            'modified' => is_file($file) ? (int)filemtime($file) : 0,
        ];
    }
    usort($rows, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);
    return $rows;
}

function backup_prune(int $keep = 30): int
{
    $keep = max(1, $keep);
    $auto = array_values(array_filter(backup_list(), static fn(array $row): bool => $row['label'] === 'auto'));
    $deleted = 0;
    foreach (array_slice($auto, $keep) as $row) {
        $path = BACKUP_PATH . DIRECTORY_SEPARATOR . $row['file'];
        if (is_file($path) && unlink($path)) {
            $deleted++;
        }
    }
    return $deleted;
}

/**
 * Create at most one automatic backup every 24 hours, then prune old ones.
 */
function backup_auto_maybe(): void
{
    try {
        if ((string)(settings_get('backup_auto_enabled', '1') ?? '1') !== '1') {
            return;
        }
        $lastRaw = (string)(settings_get('backup_last_at', '') ?? '');
        $last = $lastRaw !== '' ? (int)strtotime($lastRaw) : 0;
        if ($last > 0 && (time() - $last) < 86400) {
            return;
        }
        create_backup('auto');
        settings_set('backup_last_at', gmdate('c'));
        backup_prune((int)(settings_get('backup_keep', '30') ?? 30));
    } catch (Throwable $e) {
        app_log('Automatic backup failed: ' . $e->getMessage());
    }
}

/**
 * Reject files that are not intact Dukani POS databases before live data is
 * replaced. Runs before the pre-restore safety copy so a bad upload cannot
 * consume a backup slot or leave a half-restored database.
 */
function backup_validate_open(string $path): void
{
    $required = ['users', 'products', 'sales', 'sale_items', 'app_settings'];
    try {
        $probe = new SQLite3($path);
        $probe->enableExceptions(true);
        try {
            $integrity = $probe->querySingle('PRAGMA integrity_check');
            if (strtolower((string)$integrity) !== 'ok') {
                throw new RuntimeException('That backup failed its integrity check and was not restored.');
            }
            $stmt = $probe->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name");
            foreach ($required as $table) {
                $stmt->reset();
                $stmt->bindValue(':name', $table, SQLITE3_TEXT);
                $result = $stmt->execute();
                $found = $result instanceof SQLite3Result ? $result->fetchArray(SQLITE3_ASSOC) : false;
                if (!$found) {
                    throw new RuntimeException('That file is not a complete Dukani POS backup (missing ' . $table . ').');
                }
            }
            if ($stmt instanceof SQLite3Stmt) {
                $stmt->close();
            }
        } finally {
            $probe->close();
        }
    } catch (RuntimeException $e) {
        throw $e;
    } catch (Throwable $e) {
        throw new RuntimeException('That file is not a readable Dukani POS backup.');
    }
}

function backup_validate_file(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('That file is not a readable Dukani POS backup.');
    }
    $probePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_backup_probe_' . bin2hex(random_bytes(8)) . '.sqlite3';
    try {
        backup_copy_database($path, $probePath);
        try {
            backup_convert_to_delete_journal($probePath);
        } catch (Throwable $e) {
            throw new RuntimeException('That file is not a readable Dukani POS backup.');
        }
        backup_validate_open($probePath);
    } finally {
        foreach ([$probePath, $probePath . '-wal', $probePath . '-shm'] as $sidecar) {
            backup_unlink_file($sidecar);
        }
    }
}

/**
 * Keep the restoring admin's credentials and session valid after a snapshot
 * from another time (or another installation) is put in place.
 *
 * @param array<string, mixed> $admin
 */
function backup_reconcile_admin(array $admin): void
{
    $username = (string)($admin['username'] ?? '');
    if ($username === '') {
        return;
    }
    $stmt = db()->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $existingId = $stmt->fetchColumn();
    $fullName = (string)($admin['full_name'] ?? 'System Administrator');
    $passwordHash = (string)($admin['password_hash'] ?? '');
    $role = (string)($admin['role'] ?? 'ADMIN');
    $branch = (string)($admin['branch'] ?? 'Main');
    $mustChange = !empty($admin['must_change_password']) ? 1 : 0;
    $sessionVersion = (int)($admin['session_version'] ?? 0);
    if ($existingId !== false) {
        db()->prepare('UPDATE users SET full_name = ?, password_hash = ?, role = ?, branch = ?, active = 1, must_change_password = ?, session_version = ? WHERE id = ?')
            ->execute([$fullName, $passwordHash, $role, $branch, $mustChange, $sessionVersion, (int)$existingId]);
        $userId = (int)$existingId;
    } else {
        $preservedId = (int)($admin['id'] ?? 0);
        $idFree = $preservedId > 0 && (int)db()->query('SELECT COUNT(*) FROM users WHERE id = ' . $preservedId)->fetchColumn() === 0;
        if ($idFree) {
            db()->prepare('INSERT INTO users(id, username, full_name, password_hash, role, branch, active, must_change_password, session_version) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$preservedId, $username, $fullName, $passwordHash, $role, $branch, 1, $mustChange, $sessionVersion]);
            $userId = $preservedId;
        } else {
            db()->prepare('INSERT INTO users(username, full_name, password_hash, role, branch, active, must_change_password, session_version) VALUES(?,?,?,?,?,?,?,?)')
                ->execute([$username, $fullName, $passwordHash, $role, $branch, 1, $mustChange, $sessionVersion]);
            $userId = (int)db()->lastInsertId();
        }
    }

    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        $_SESSION['user'] = [
            'id' => $userId,
            'username' => $username,
            'full_name' => (string)($admin['full_name'] ?? 'System Administrator'),
            'role' => (string)($admin['role'] ?? 'ADMIN'),
            'branch' => (string)($admin['branch'] ?? 'Main'),
            'session_version' => (int)($admin['session_version'] ?? 0),
            'must_change_password' => !empty($admin['must_change_password']),
        ];
    }
}

/**
 * Restore a backup over the live database, keeping a safety copy first.
 *
 * The restored snapshot supplies business data, while installation-level state
 * (licensing, setup/branding, security config) and the current admin's
 * credentials/session are carried over so a restore cannot lock the operator
 * out or revert an activated license. The replacement is staged and rolled
 * back automatically if anything fails.
 */
function backup_restore(string $name, ?array $preserveUser = null): string
{
    if (!class_exists('SQLite3')) {
        throw new RuntimeException('The SQLite3 PHP extension is required to restore backups.');
    }
    $path = backup_path_for($name);
    backup_validate_file($path);

    $preserveKeys = [
        'install_id',
        'license_key', 'license_revoked', 'license_last_checkin',
        'license_last_seen_at', 'license_clock_tampered', 'license_restore_migrated',
        'trial_started_at',
        'setup_completed',
        'company_name', 'company_email', 'company_location', 'company_phone',
        'company_tagline', 'receipt_footer', 'brand_color', 'logo_path',
        'backup_auto_enabled', 'backup_keep',
        'session_timeout_minutes', 'role_permissions',
    ];
    $preservedSettings = [];
    foreach ($preserveKeys as $key) {
        $value = settings_get($key, null);
        if ($value !== null) {
            $preservedSettings[$key] = $value;
        }
    }

    $preservedAdmin = null;
    if (is_array($preserveUser) && !empty($preserveUser['id'])) {
        $adminStmt = db()->prepare('SELECT id, username, full_name, password_hash, role, branch, active, must_change_password, session_version FROM users WHERE id = ? LIMIT 1');
        $adminStmt->execute([(int)$preserveUser['id']]);
        $adminRow = $adminStmt->fetch();
        if ($adminRow) {
            $preservedAdmin = $adminRow;
        }
        // Release the statement handle so it cannot keep the PDO connection open.
        unset($adminStmt, $adminRow);
    }

    $staging = DB_PATH . '.restore_' . bin2hex(random_bytes(6)) . '.tmp';
    $rollback = DB_PATH . '.rollback_' . bin2hex(random_bytes(6)) . '.tmp';
    $swapped = false;
    $liveMoved = false;
    $keepRollback = false;
    try {
        backup_copy_database($path, $staging);
        backup_convert_to_delete_journal($staging);
        backup_validate_open($staging);

        $safety = create_backup('pre_restore');
        db_close();
        gc_collect_cycles();

        foreach ([DB_PATH . '-wal', DB_PATH . '-shm'] as $sidecar) {
            if (is_file($sidecar) && !backup_unlink_file($sidecar)) {
                throw new RuntimeException('Could not replace the live database. Close any other copy of the app and try again.');
            }
        }
        foreach ([$rollback, $rollback . '-wal', $rollback . '-shm'] as $sidecar) {
            backup_unlink_file($sidecar);
        }

        $hadLive = is_file(DB_PATH);
        if ($hadLive) {
            if (!backup_rename_file(DB_PATH, $rollback)) {
                throw new RuntimeException('Could not replace the live database. Close any other copy of the app and try again.');
            }
            $liveMoved = true;
        }
        if (!backup_rename_file($staging, DB_PATH)) {
            $restored = true;
            if ($liveMoved) {
                $restored = backup_rename_file($rollback, DB_PATH);
                if ($restored) {
                    $liveMoved = false;
                } else {
                    $keepRollback = true;
                    app_log('Restore could not put the original database back; preserved rollback file at ' . $rollback);
                }
            }
            throw new RuntimeException($restored
                ? 'Could not install the backup database. The live data was left unchanged.'
                : 'Could not install the backup database. The original database was preserved for recovery.');
        }
        $swapped = true;
        $liveMoved = false;
        foreach ([$staging . '-wal', $staging . '-shm'] as $sidecar) {
            backup_unlink_file($sidecar);
        }

        // A restored snapshot predates the credential migrations. Mark them
        // applied so old snapshots do not reset the admin password again.
        db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        db()->exec('INSERT OR IGNORE INTO schema_migrations(version) VALUES(3),(4),(5)');
        init_db();

        foreach ($preservedSettings as $key => $value) {
            settings_set($key, $value);
        }
        if ($preservedAdmin !== null) {
            backup_reconcile_admin($preservedAdmin);
        } else {
            flag_default_admin_password_if_needed();
        }
        settings_set('backup_last_at', gmdate('c'));
        if (is_file($rollback)) {
            backup_unlink_file($rollback);
        }
        return $safety;
    } catch (Throwable $e) {
        if ($swapped) {
            try {
                db_close();
                gc_collect_cycles();
                foreach ([DB_PATH . '-wal', DB_PATH . '-shm'] as $sidecar) {
                    if (is_file($sidecar)) {
                        backup_unlink_file($sidecar);
                    }
                }
                if (!backup_unlink_file(DB_PATH)) {
                    $keepRollback = is_file($rollback);
                    app_log('Restore rollback could not remove the staged live database.');
                } elseif (is_file($rollback)) {
                    if (backup_rename_file($rollback, DB_PATH)) {
                        $swapped = false;
                        $liveMoved = false;
                    } else {
                        $keepRollback = true;
                        app_log('Restore rollback could not be moved back into place: ' . $e->getMessage());
                    }
                }
            } catch (Throwable $rollbackError) {
                $keepRollback = is_file($rollback);
                app_log('Restore rollback failed: ' . $rollbackError->getMessage());
            }
        }
        throw $e;
    } finally {
        foreach ([$staging, $staging . '-wal', $staging . '-shm'] as $stagedPath) {
            backup_unlink_file($stagedPath);
        }
        if (!$keepRollback) {
            foreach ([$rollback, $rollback . '-wal', $rollback . '-shm'] as $rollbackPath) {
                backup_unlink_file($rollbackPath);
            }
        }
    }
}

function receipt_prefix(string $shopName): string
{
    preg_match_all('/[\p{L}\p{N}]+/u', str_replace(["'", '’'], '', $shopName), $found);
    // Company suffixes are not part of how people shorten a shop's name.
    $words = array_values(array_filter($found[0], static fn (string $w): bool => !in_array(strtolower($w), ['ltd', 'limited', 'co', 'company', 'and'], true)));
    $take = static fn (string $w, int $n): string => preg_match('/^.{1,' . $n . '}/u', $w, $m) ? $m[0] : '';
    $initials = count($words) === 1
        ? $take($words[0], 2)
        : implode('', array_map(static fn (string $w): string => $take($w, 1), array_slice($words, 0, 4)));
    return $initials !== '' ? strtoupper($initials) : 'RC';
}

function receipt_no(): string
{
    // Call inside the sale's transaction: a rolled-back sale releases its number.
    db()->exec('INSERT INTO receipt_sequence DEFAULT VALUES');
    return receipt_prefix((string)company_profile()['name']) . '-' . date('Ymd') . '-' . sprintf('%06d', (int)db()->lastInsertId());
}
