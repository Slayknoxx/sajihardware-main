<?php
/**
 * Shared helpers for the Dukani POS marketing site: SQLite storage, CSRF,
 * rate limiting, order/lifecycle helpers and payment gateway calls.
 */

declare(strict_types=1);

/** Error whose message is safe to show to a buyer. */
class SiteException extends RuntimeException {}

function site_config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
    }
    if ($key === null) {
        return $config;
    }
    return $config[$key] ?? $default;
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function site_url(string $path = ''): string
{
    return rtrim((string)site_config('site_url'), '/') . '/' . ltrim($path, '/');
}

function site_path(string $path = ''): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . ltrim($path, '/');
}

function money_kes(int $minor): string
{
    return 'Ksh ' . number_format($minor / 100, 0);
}

function money_major(int $minor): string
{
    return number_format($minor / 100, 0, '.', '');
}

function site_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dir = (string)(getenv('SITE_DATA_PATH') ?: site_path('data'));
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create site data directory.');
    }

    $pdo = new PDO('sqlite:' . $dir . DIRECTORY_SEPARATOR . 'site.sqlite3', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS orders (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            reference     TEXT NOT NULL UNIQUE,
            plan_id       TEXT NOT NULL,
            plan_name     TEXT NOT NULL,
            amount        INTEGER NOT NULL,
            currency      TEXT NOT NULL DEFAULT 'KES',
            customer_name TEXT NOT NULL,
            business_name TEXT NOT NULL DEFAULT '',
            email         TEXT NOT NULL,
            phone         TEXT NOT NULL,
            location      TEXT NOT NULL DEFAULT '',
            gateway       TEXT NOT NULL,
            gateway_ref   TEXT,
            status        TEXT NOT NULL DEFAULT 'pending',
            license_key   TEXT,
            notes         TEXT NOT NULL DEFAULT '',
            created_at    TEXT NOT NULL,
            paid_at       TEXT
        )
    SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS reviews (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT NOT NULL,
            business   TEXT NOT NULL DEFAULT '',
            role       TEXT NOT NULL DEFAULT '',
            rating     INTEGER NOT NULL,
            message    TEXT NOT NULL,
            status     TEXT NOT NULL DEFAULT 'pending',
            created_at TEXT NOT NULL,
            ip_hash    TEXT NOT NULL DEFAULT ''
        )
    SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS throttles (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            bucket     TEXT NOT NULL,
            created_at INTEGER NOT NULL
        )
    SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS license_keys (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            key_value     TEXT NOT NULL UNIQUE,
            plan_id       TEXT NOT NULL,
            plan_name     TEXT NOT NULL,
            status        TEXT NOT NULL DEFAULT 'unused',
            customer_name TEXT NOT NULL DEFAULT '',
            business_name TEXT NOT NULL DEFAULT '',
            email         TEXT NOT NULL DEFAULT '',
            order_ref     TEXT NOT NULL DEFAULT '',
            notes         TEXT NOT NULL DEFAULT '',
            created_at    TEXT NOT NULL,
            assigned_at   TEXT,
            activated_at  TEXT,
            revoked_at    TEXT,
            updated_at    TEXT NOT NULL
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_throttles_bucket ON throttles (bucket, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_created ON orders (created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_license_keys_status ON license_keys (status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_license_keys_plan ON license_keys (plan_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_license_keys_created ON license_keys (created_at)');

    // Bring keys issued on existing orders into the licence manager once.
    $pdo->exec(<<<'SQL'
        INSERT OR IGNORE INTO license_keys
            (key_value, plan_id, plan_name, status, customer_name, business_name, email, order_ref, notes, created_at, assigned_at, updated_at)
        SELECT license_key, plan_id, plan_name, 'issued', customer_name, business_name, email, reference, '',
               COALESCE(paid_at, created_at), COALESCE(paid_at, created_at), COALESCE(paid_at, created_at)
        FROM orders
        WHERE license_key IS NOT NULL AND TRIM(license_key) <> ''
    SQL);

    license_keys_upgrade_unsigned($pdo);

    return $pdo;
}

function site_log(string $message): void
{
    $dir = site_path('data/logs');
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents(
        $dir . DIRECTORY_SEPARATOR . 'site.log',
        '[' . date('c') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function site_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('DUKANISITE');
    @session_start();
}

function csrf_token(): string
{
    site_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_valid(?string $token): bool
{
    site_session();
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function request_ip_hash(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return hash('sha256', $ip . '|' . site_config('secret'));
}

/**
 * Sliding-window throttle. Returns true when the caller is still under the
 * limit; false when they should be rejected.
 */
function throttle(string $bucket, int $max, int $windowSeconds): bool
{
    $db = site_db();
    $key = $bucket . '|' . request_ip_hash();
    $now = time();

    $db->prepare('DELETE FROM throttles WHERE created_at < ?')->execute([$now - 86400]);

    $stmt = $db->prepare('SELECT COUNT(*) FROM throttles WHERE bucket = ? AND created_at > ?');
    $stmt->execute([$key, $now - $windowSeconds]);
    if ((int)$stmt->fetchColumn() >= $max) {
        return false;
    }

    $db->prepare('INSERT INTO throttles (bucket, created_at) VALUES (?, ?)')->execute([$key, $now]);
    return true;
}

function site_is_local(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    if (PHP_SAPI !== 'cli-server') {
        return false;
    }

    return site_request_is_local(
        (string)($_SERVER['HTTP_HOST'] ?? ''),
        (string)($_SERVER['REMOTE_ADDR'] ?? '')
    );
}

function site_request_is_local(string $requestHost, string $remoteAddress): bool
{
    $host = strtolower($requestHost);
    $host = preg_replace('/:\d+$/', '', $host) ?? $host;
    $remoteIp = strtolower(trim($remoteAddress));
    if (str_starts_with($remoteIp, '::ffff:')) {
        $remoteIp = substr($remoteIp, 7);
    }

    return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
        && in_array($remoteIp, ['127.0.0.1', '::1'], true);
}

function site_secret_is_configured(?string $secret = null): bool
{
    $secret ??= (string)site_config('secret');
    return strlen($secret) >= 32 && $secret !== 'dev-secret-change-me';
}

function site_admin_token_is_configured(?string $token = null): bool
{
    $token ??= (string)site_config('admin_token');
    return strlen($token) >= 32 && $token !== 'change-me-before-launch';
}

/** Tiny inline icon set so pages stay dependency-free. */
function icon(string $name, string $class = 'ico'): string
{
    $paths = [
        'cart'     => '<circle cx="9" cy="20" r="1.6"/><circle cx="18" cy="20" r="1.6"/><path d="M2 3h2.5l2.2 11.2a2 2 0 0 0 2 1.6h9.1a2 2 0 0 0 2-1.6L21 7H5.2"/>',
        'box'      => '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4 7.5 8 4.5 8-4.5M12 12v9"/>',
        'truck'    => '<path d="M3 6h11v9H3zM14 9h4l3 3v3h-3"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/><path d="M9 18h6"/>',
        'users'    => '<circle cx="9" cy="8" r="3.2"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 5.2a3.2 3.2 0 0 1 0 5.6M17.5 20a6.5 6.5 0 0 0-2-4.6"/>',
        'chart'    => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'shield'   => '<path d="M12 3 5 6v6c0 4.4 3 7.6 7 9 4-1.4 7-4.6 7-9V6l-7-3Z"/><path d="m9 12 2 2 4-4"/>',
        'receipt'  => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
        'branches' => '<circle cx="6" cy="5" r="2.2"/><circle cx="18" cy="5" r="2.2"/><circle cx="12" cy="19" r="2.2"/><path d="M6 7.2v2.3a3 3 0 0 0 3 3h6a3 3 0 0 0 3-3V7.2M12 12.5v4.3"/>',
        'roles'    => '<circle cx="12" cy="8" r="3.5"/><path d="M5 21a7 7 0 0 1 14 0"/><path d="M18 3.5 20 5l-2 1.5"/>',
        'wifi-off' => '<path d="M2 3l20 18M8.5 8.7a11 11 0 0 1 11.7 1.6M5 12.5a16 16 0 0 1 2.4-1.4M2.5 16.5a19 19 0 0 1 5-2.3M12 20h.01"/>',
        'bolt'     => '<path d="M13 2 4 14h6l-1 8 9-12h-6l1-8Z"/>',
        'check'    => '<path d="m4 12.5 5 5L20 6.5"/>',
        'star'     => '<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 9.5l6.1-.9L12 3Z"/>',
        'arrow'    => '<path d="M4 12h15M13 6l6 6-6 6"/>',
        'phone'    => '<path d="M6.6 3h3l1.6 4-2 1.4a12 12 0 0 0 6.4 6.4l1.4-2 4 1.6v3a2 2 0 0 1-2.2 2A17 17 0 0 1 4.6 5.2 2 2 0 0 1 6.6 3Z"/>',
        'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
        'pin'      => '<path d="M12 21s7-6.1 7-11a7 7 0 1 0-14 0c0 4.9 7 11 7 11Z"/><circle cx="12" cy="10" r="2.5"/>',
        'download' => '<path d="M12 3v12M7 11l5 5 5-5M4 20h16"/>',
        'copy'     => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>',
        'windows'  => '<path d="M3 5.5 10.5 4v7.2H3V5.5ZM12 3.7 21 2.5v8.7h-9V3.7ZM3 12.8h7.5V20L3 18.5v-5.7ZM12 12.8h9v8.7l-9-1.2v-7.5Z"/>',
        'whatsapp' => '<path d="M20.5 11.6a8.5 8.5 0 0 1-12.6 7.5L3 20.5l1.4-4.7a8.5 8.5 0 1 1 16.1-4.2Z"/><path d="M8.4 8.2c.3-.5.6-.5.9-.5h.6c.2 0 .5.1.6.5l.7 1.6c.1.3 0 .5-.2.7l-.5.5c-.2.2-.2.4 0 .7a7 7 0 0 0 2.5 2.4c.3.2.5.2.7 0l.6-.6c.2-.2.4-.2.7-.1l1.6.7c.3.1.4.3.4.6 0 .5-.2 1.4-.7 1.8-.5.5-1.2.7-2 .6-1.5-.2-3-.9-4.4-2.3-1.3-1.3-2.1-2.9-2.2-4.4 0-.8.2-1.5.7-2.2Z"/>',
        'spark'    => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M5.6 5.6l2.8 2.8M15.6 15.6l2.8 2.8M18.4 5.6l-2.8 2.8M8.4 15.6l-2.8 2.8"/>',
        'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
        'refresh'  => '<path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/>',
        'code'     => '<path d="m8 8-4 4 4 4M16 8l4 4-4 4M13 4l-2 16"/>',
    ];
    $body = $paths[$name] ?? $paths['check'];
    return '<svg class="' . h($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
}

function plan_by_id(string $id): ?array{
    foreach (site_config('plans') as $plan) {
        if ($plan['id'] === $id) {
            return $plan;
        }
    }
    return null;
}

function new_reference(): string
{
    return 'DKP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
}

function valid_reference(string $reference): bool
{
    return (bool)preg_match('/^DKP-\d{6}-[A-F0-9]{8}$/', $reference);
}

function order_create(array $input): array
{
    $plan = plan_by_id((string)($input['plan'] ?? ''));
    if ($plan === null) {
        throw new InvalidArgumentException('Unknown plan.');
    }

    $name  = trim((string)($input['name'] ?? ''));
    $email = trim((string)($input['email'] ?? ''));
    $phone = trim((string)($input['phone'] ?? ''));

    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
        throw new InvalidArgumentException('Please enter your full name.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Please enter a valid email address.');
    }
    if (!preg_match('/^\+?[0-9()\-\s]{9,20}$/', $phone)) {
        throw new InvalidArgumentException('Please enter a valid phone number.');
    }

    $gateway = (string)site_config('payment')['mode'];
    $reference = new_reference();

    $stmt = site_db()->prepare(
        'INSERT INTO orders (reference, plan_id, plan_name, amount, currency, customer_name, business_name, email, phone, location, gateway, status, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $reference,
        $plan['id'],
        $plan['name'],
        (int)$plan['kes'],
        (string)site_config('currency'),
        mb_substr($name, 0, 80),
        mb_substr(trim((string)($input['business'] ?? '')), 0, 120),
        $email,
        $phone,
        mb_substr(trim((string)($input['location'] ?? '')), 0, 120),
        $gateway,
        'pending',
        date('c'),
    ]);

    return order_find($reference);
}

function order_find(string $reference): ?array
{
    $stmt = site_db()->prepare('SELECT * FROM orders WHERE reference = ? LIMIT 1');
    $stmt->execute([$reference]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function license_random_key(string $code = 'LIC'): string
{
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $digits = '23456789';
    $symbols = '!@#$%^&*+=?';
    $all = $letters . $digits . $symbols;
    $code = preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?: 'LIC';

    // Seed each class so every key mixes letters, digits and symbols, then
    // shuffle and group. 24 random characters gives roughly 129 bits.
    $chars = [
        $letters[random_int(0, strlen($letters) - 1)],
        $letters[random_int(0, strlen($letters) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];
    for ($i = count($chars); $i < 24; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    $groups = [];
    foreach (array_chunk($chars, 6) as $chunk) {
        $groups[] = implode('', $chunk);
    }
    return 'DKP-' . $code . '-' . implode('-', $groups);
}

const SITE_LICENSE_SIGN_PREFIX = 'dukani-site-license-v1|';

function site_license_private_key(): string
{
    static $secret = null;
    if (is_string($secret)) {
        return $secret;
    }
    $file = (string)site_config('license_private_key_file');
    if ($file === '' || !is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Licence signing key not found. Set LICENSE_PRIVATE_KEY_FILE in site/.env.');
    }
    $raw = base64_decode(trim((string)file_get_contents($file)), true);
    if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        throw new RuntimeException('The licence signing key file is invalid.');
    }
    return $secret = $raw;
}

function site_license_core_is_valid(string $core): bool
{
    return (bool)preg_match('/^DKP-(?:STR|BIZ|ENT)(?:-[A-Z0-9!@#$%^&*+=?]{6}){4}$/', $core);
}

/**
 * Sign a random DKP key with the Ed25519 private key shared with the POS app.
 * The POS app verifies "<core>.<base64url-signature>" against its embedded
 * public key, so these keys activate offline.
 */
function site_license_sign(string $core): string
{
    $core = trim($core);
    if (!site_license_core_is_valid($core)) {
        throw new InvalidArgumentException('Invalid site licence key format.');
    }
    if (!function_exists('sodium_crypto_sign_detached')) {
        throw new RuntimeException('The sodium extension is required to sign licence keys.');
    }
    $signature = sodium_crypto_sign_detached(SITE_LICENSE_SIGN_PREFIX . $core, site_license_private_key());
    return $core . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

function license_key_needs_signing(string $key): bool
{
    return site_license_core_is_valid(trim($key));
}

/**
 * Older databases hold unsigned random keys from before site signing existed.
 * Sign them in place (and update the matching order) once the private key is
 * available, so old keys activate in the POS app too.
 */
function license_keys_upgrade_unsigned(PDO $pdo): void
{
    if (!function_exists('sodium_crypto_sign_detached')) {
        return;
    }
    try {
        site_license_private_key();
    } catch (Throwable $e) {
        return;
    }
    $rows = $pdo->query("SELECT id, key_value FROM license_keys WHERE instr(key_value, '.') = 0")->fetchAll();
    if (!$rows) {
        return;
    }
    $ownedTransaction = !$pdo->inTransaction();
    if ($ownedTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $now = date('c');
        $updateKey = $pdo->prepare('UPDATE license_keys SET key_value = ?, updated_at = ? WHERE id = ?');
        $updateOrder = $pdo->prepare('UPDATE orders SET license_key = ? WHERE license_key = ?');
        foreach ($rows as $row) {
            $old = (string)$row['key_value'];
            if (!license_key_needs_signing($old)) {
                continue;
            }
            $signed = site_license_sign($old);
            $updateKey->execute([$signed, $now, (int)$row['id']]);
            $updateOrder->execute([$signed, $old]);
        }
        if ($ownedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        site_log('Could not sign legacy licence keys: ' . $e->getMessage());
    }
}

function license_unique_key(string $code = 'LIC'): string
{
    for ($attempt = 0; $attempt < 25; $attempt++) {
        $core = license_random_key($code);
        $key = site_license_sign($core);
        $stmt = site_db()->prepare(
            'SELECT 1 FROM license_keys WHERE key_value IN (?, ?)
             UNION SELECT 1 FROM orders WHERE license_key IN (?, ?) LIMIT 1'
        );
        $stmt->execute([$key, $core, $key, $core]);
        if (!$stmt->fetchColumn()) {
            return $key;
        }
    }
    throw new RuntimeException('Could not generate a unique licence key.');
}

function license_generate(array $order): string
{
    $plan = plan_by_id((string)$order['plan_id']);
    return license_unique_key((string)($plan['code'] ?? 'LIC'));
}

function license_key_find(string $key): ?array
{
    $key = trim($key);
    if ($key === '') {
        return null;
    }
    $stmt = site_db()->prepare('SELECT * FROM license_keys WHERE key_value = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function license_key_get(int $id): ?array
{
    $stmt = site_db()->prepare('SELECT * FROM license_keys WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function license_keys_list(int $limit = 200, string $status = '', string $planId = '', string $search = ''): array
{
    $limit = max(1, min(1000, $limit));
    $where = [];
    $params = [];
    if (in_array($status, ['unused', 'issued', 'active', 'revoked', 'expired'], true)) {
        $where[] = 'status = ?';
        $params[] = $status;
    }
    if ($planId !== '' && plan_by_id($planId) !== null) {
        $where[] = 'plan_id = ?';
        $params[] = $planId;
    }
    $term = trim($search);
    if ($term !== '') {
        $where[] = '(instr(lower(key_value), lower(?)) > 0
            OR instr(lower(customer_name), lower(?)) > 0
            OR instr(lower(business_name), lower(?)) > 0
            OR instr(lower(email), lower(?)) > 0
            OR instr(lower(order_ref), lower(?)) > 0
            OR instr(lower(notes), lower(?)) > 0)';
        for ($i = 0; $i < 6; $i++) {
            $params[] = $term;
        }
    }
    $sql = 'SELECT * FROM license_keys'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY id DESC LIMIT ' . $limit;
    $stmt = site_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function license_keys_stats(): array
{
    $stats = ['total' => 0, 'unused' => 0, 'issued' => 0, 'active' => 0, 'revoked' => 0, 'expired' => 0];
    foreach (site_db()->query('SELECT status, COUNT(*) AS c FROM license_keys GROUP BY status') as $row) {
        $status = (string)$row['status'];
        $count = (int)$row['c'];
        $stats['total'] += $count;
        if (isset($stats[$status])) {
            $stats[$status] = $count;
        }
    }
    return $stats;
}

function license_keys_generate(string $planId, int $quantity = 1, array $meta = []): array
{
    $plan = plan_by_id($planId);
    if ($plan === null) {
        throw new InvalidArgumentException('Unknown licence tier.');
    }
    $quantity = max(1, min(50, $quantity));
    $customer = mb_substr(trim((string)($meta['customer_name'] ?? '')), 0, 120);
    $business = mb_substr(trim((string)($meta['business_name'] ?? '')), 0, 120);
    $email = trim((string)($meta['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address, or leave it blank.');
    }
    $notes = mb_substr(trim((string)($meta['notes'] ?? '')), 0, 500);
    $assigned = $customer !== '' || $business !== '' || $email !== '';
    $status = $assigned ? 'issued' : 'unused';
    $now = date('c');

    $db = site_db();
    $rows = [];
    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'INSERT INTO license_keys
                (key_value, plan_id, plan_name, status, customer_name, business_name, email, order_ref, notes, created_at, assigned_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        for ($i = 0; $i < $quantity; $i++) {
            $key = license_unique_key((string)($plan['code'] ?? 'LIC'));
            $stmt->execute([
                $key,
                $plan['id'],
                $plan['name'],
                $status,
                $customer,
                $business,
                $email,
                '',
                $notes,
                $now,
                $assigned ? $now : null,
                $now,
            ]);
            $row = license_key_get((int)$db->lastInsertId());
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return $rows;
}

function license_key_set_status(int $id, string $action): ?array
{
    $row = license_key_get($id);
    if ($row === null) {
        return null;
    }
    $now = date('c');
    if ($action === 'active') {
        site_db()->prepare(
            "UPDATE license_keys SET status = 'active', activated_at = COALESCE(activated_at, ?), revoked_at = NULL, updated_at = ? WHERE id = ?"
        )->execute([$now, $now, $id]);
    } elseif ($action === 'revoked') {
        site_db()->prepare(
            "UPDATE license_keys SET status = 'revoked', revoked_at = ?, updated_at = ? WHERE id = ?"
        )->execute([$now, $now, $id]);
    } elseif ($action === 'restore') {
        $assigned = trim((string)$row['order_ref']) !== ''
            || trim((string)$row['customer_name']) !== ''
            || trim((string)$row['business_name']) !== ''
            || trim((string)$row['email']) !== '';
        site_db()->prepare(
            'UPDATE license_keys SET status = ?, revoked_at = NULL, updated_at = ? WHERE id = ?'
        )->execute([$assigned ? 'issued' : 'unused', $now, $id]);
    } else {
        throw new InvalidArgumentException('Unknown licence key action.');
    }
    return license_key_get($id);
}

function license_key_delete(int $id): bool
{
    $stmt = site_db()->prepare('DELETE FROM license_keys WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->rowCount() > 0;
}

function license_key_find_by_fingerprint(string $fingerprint): ?array
{
    $fingerprint = strtolower(trim($fingerprint));
    if (!preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
        return null;
    }
    foreach (site_db()->query('SELECT * FROM license_keys ORDER BY id') as $row) {
        if (hash_equals(hash('sha256', (string)$row['key_value']), $fingerprint)) {
            return $row;
        }
    }
    return null;
}

/**
 * Record a POS check-in. A key that is still unused/issued/active becomes
 * active so the dashboard reflects that it has been put into use. Revoked and
 * expired keys are left untouched so the POS app can react to that status.
 */
function license_key_checkin(string $key = '', string $fingerprint = ''): ?array
{
    $key = trim($key);
    $row = $key !== '' ? license_key_find($key) : null;
    if ($row === null && trim($fingerprint) !== '') {
        $row = license_key_find_by_fingerprint($fingerprint);
    }
    if ($row === null) {
        return null;
    }
    if (!in_array((string)$row['status'], ['revoked', 'expired'], true)) {
        $now = date('c');
        site_db()->prepare(
            "UPDATE license_keys
             SET status = 'active', activated_at = COALESCE(activated_at, ?), updated_at = ?
             WHERE id = ? AND status IN ('unused', 'issued', 'active')"
        )->execute([$now, $now, (int)$row['id']]);
        $updated = license_key_get((int)$row['id']);
        if ($updated !== null) {
            $row = $updated;
        }
    }
    return $row;
}

/** Small snapshot the admin page polls to refresh itself when a key is activated. */
function license_keys_live_snapshot(): array
{
    $rows = site_db()->query('SELECT id, status, activated_at, revoked_at FROM license_keys ORDER BY id')->fetchAll();
    $stats = license_keys_stats();
    return [
        'rows'        => $rows,
        'stats'       => $stats,
        'fingerprint' => hash('sha256', json_encode([$rows, $stats], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''),
    ];
}

function license_key_register_order(array $order, string $key): void
{
    $now = date('c');
    site_db()->prepare(
        'INSERT OR IGNORE INTO license_keys
            (key_value, plan_id, plan_name, status, customer_name, business_name, email, order_ref, notes, created_at, assigned_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $key,
        (string)$order['plan_id'],
        (string)$order['plan_name'],
        'issued',
        (string)($order['customer_name'] ?? ''),
        (string)($order['business_name'] ?? ''),
        (string)($order['email'] ?? ''),
        (string)($order['reference'] ?? ''),
        '',
        $now,
        $now,
        $now,
    ]);
}

function order_mark_paid(array $order): array
{
    if (($order['status'] ?? '') === 'paid') {
        return $order;
    }

    $license = $order['license_key'] ?: license_generate($order);
    $stmt = site_db()->prepare(
        "UPDATE orders SET status = 'paid', license_key = ?, paid_at = ?, notes = '' WHERE reference = ?"
    );
    $stmt->execute([$license, date('c'), $order['reference']]);

    $paid = order_find($order['reference']) ?? $order;
    license_key_register_order($paid, $license);
    send_order_email($paid);
    return $paid;
}

function order_set_status(string $reference, string $status, string $notes = ''): void
{
    site_db()->prepare('UPDATE orders SET status = ?, notes = ? WHERE reference = ?')
        ->execute([$status, $notes, $reference]);
}

function download_token(array $order): string
{
    return substr(hash_hmac('sha256', $order['reference'] . '|' . (string)$order['license_key'], (string)site_config('secret')), 0, 32);
}

function download_url(array $order): string
{
    return site_url('download.php?ref=' . rawurlencode((string)$order['reference']) . '&token=' . download_token($order));
}

/** Signed token that lets a buyer re-open their order receipt without a login. */
function access_token(array $order): string
{
    return substr(hash_hmac('sha256', 'order|' . $order['reference'], (string)site_config('secret')), 0, 32);
}

function order_by_access(string $reference, string $token): ?array
{
    if (!valid_reference($reference)) {
        return null;
    }
    $order = order_find($reference);
    if (!$order || !hash_equals(access_token($order), $token)) {
        return null;
    }
    return $order;
}

// --- Payment gateways --------------------------------------------------------

/**
 * Start a payment for a freshly created order.
 *
 * Returns one of:
 *   ['type' => 'paid']                     demo mode, already paid
 *   ['type' => 'redirect', 'url' => ...]   send the buyer to the gateway
 *   ['type' => 'manual', 'instructions' => [...]]  show payment steps
 */
function payment_start(array $order): array
{
    $mode = (string)site_config('payment')['mode'];

    if ($mode === 'demo') {
        if (!site_is_local() && empty(site_config('payment')['allow_demo'])) {
            throw new SiteException('Online payments are being finalised. Please contact us on WhatsApp and we will complete your order.');
        }
        order_mark_paid($order);
        return ['type' => 'paid'];
    }

    if ($mode === 'manual') {
        return ['type' => 'manual', 'instructions' => manual_payment_instructions($order)];
    }

    if ($mode === 'paystack') {
        return paystack_start($order);
    }

    if ($mode === 'flutterwave') {
        return flutterwave_start($order);
    }

    throw new SiteException('Payments are not configured yet.');
}

function manual_payment_instructions(array $order): array
{
    $manual = site_config('payment')['manual'];
    $lines = [];
    if (!empty($manual['paybill'])) {
        $lines[] = ['Paybill', (string)$manual['paybill']];
    }
    if (!empty($manual['till'])) {
        $lines[] = ['Till number', (string)$manual['till']];
    }
    $lines[] = ['Account', (string)$manual['account']];
    $lines[] = ['Amount', money_kes((int)$order['amount'])];
    $lines[] = ['Reference', (string)$order['reference']];
    return ['lines' => $lines, 'note' => (string)$manual['note'], 'whatsapp' => (string)site_config('whatsapp')];
}

function paystack_start(array $order): array
{
    $secret = (string)site_config('payment')['paystack']['secret_key'];
    if ($secret === '') {
        throw new SiteException('Paystack is selected but PAYSTACK_SECRET_KEY is empty.');
    }

    $payload = [
        'email'        => $order['email'],
        'amount'       => (int)$order['amount'],
        'currency'     => (string)$order['currency'],
        'reference'    => $order['reference'],
        'callback_url' => site_url('callback.php'),
        'metadata'     => [
            'order_reference' => $order['reference'],
            'plan'            => $order['plan_id'],
            'business'        => $order['business_name'],
            'phone'           => $order['phone'],
        ],
    ];

    [$status, $body] = http_json('POST', 'https://api.paystack.co/transaction/initialize', [
        'Authorization: Bearer ' . $secret,
    ], $payload);

    $data = json_decode($body, true);
    if ($status >= 300 || !is_array($data) || empty($data['status']) || empty($data['data']['authorization_url'])) {
        site_log('Paystack init failed: HTTP ' . $status . ' ' . substr($body, 0, 400));
        throw new SiteException('We could not reach the card/M-Pesa gateway. Please try again.');
    }

    site_db()->prepare('UPDATE orders SET gateway_ref = ? WHERE reference = ?')
        ->execute([(string)($data['data']['reference'] ?? $order['reference']), $order['reference']]);

    return ['type' => 'redirect', 'url' => (string)$data['data']['authorization_url']];
}

function paystack_verify(array $order): bool
{
    $secret = (string)site_config('payment')['paystack']['secret_key'];
    if ($secret === '') {
        return false;
    }

    [$status, $body] = http_json('GET', 'https://api.paystack.co/transaction/verify/' . rawurlencode((string)$order['reference']), [
        'Authorization: Bearer ' . $secret,
    ]);

    $data = json_decode($body, true);
    if ($status >= 300 || !is_array($data) || empty($data['status'])) {
        site_log('Paystack verify failed: HTTP ' . $status . ' ' . substr($body, 0, 300));
        return false;
    }

    $tx = $data['data'] ?? [];
    $paid = ($tx['status'] ?? '') === 'success';
    $amountOk = (int)($tx['amount'] ?? 0) >= (int)$order['amount'];
    $currencyOk = strtoupper((string)($tx['currency'] ?? '')) === strtoupper((string)$order['currency']);

    if ($paid && $amountOk && $currencyOk) {
        if (!empty($tx['reference'])) {
            site_db()->prepare('UPDATE orders SET gateway_ref = ? WHERE reference = ?')
                ->execute([(string)$tx['reference'], $order['reference']]);
        }
        return true;
    }

    if ($paid && !$amountOk) {
        site_log('Paystack underpayment for ' . $order['reference'] . ': expected ' . $order['amount'] . ', got ' . ($tx['amount'] ?? 0));
    }
    return false;
}

function flutterwave_start(array $order): array
{
    $secret = (string)site_config('payment')['flutterwave']['secret_key'];
    if ($secret === '') {
        throw new SiteException('Flutterwave is selected but FLW_SECRET_KEY is empty.');
    }

    $payload = [
        'tx_ref'       => $order['reference'],
        'amount'       => money_major((int)$order['amount']),
        'currency'     => (string)$order['currency'],
        'redirect_url' => site_url('callback.php'),
        'customer'     => [
            'email'       => $order['email'],
            'name'        => $order['customer_name'],
            'phonenumber' => $order['phone'],
        ],
        'customizations' => [
            'title'       => site_config('product') . ' — ' . $order['plan_name'] . ' licence',
            'description' => 'One-off licence for ' . $order['plan_name'],
        ],
        'meta' => ['order_reference' => $order['reference']],
    ];

    [$status, $body] = http_json('POST', 'https://api.flutterwave.com/v3/payments', [
        'Authorization: Bearer ' . $secret,
    ], $payload);

    $data = json_decode($body, true);
    if ($status >= 300 || !is_array($data) || ($data['status'] ?? '') !== 'success' || empty($data['data']['link'])) {
        site_log('Flutterwave init failed: HTTP ' . $status . ' ' . substr($body, 0, 400));
        throw new SiteException('We could not reach the card/M-Pesa gateway. Please try again.');
    }

    return ['type' => 'redirect', 'url' => (string)$data['data']['link']];
}

function flutterwave_verify(array $order): bool
{
    $secret = (string)site_config('payment')['flutterwave']['secret_key'];
    if ($secret === '') {
        return false;
    }

    [$status, $body] = http_json('GET', 'https://api.flutterwave.com/v3/transactions/verify_by_reference?tx_ref=' . rawurlencode((string)$order['reference']), [
        'Authorization: Bearer ' . $secret,
    ]);

    $data = json_decode($body, true);
    if ($status >= 300 || !is_array($data) || ($data['status'] ?? '') !== 'success') {
        site_log('Flutterwave verify failed: HTTP ' . $status . ' ' . substr($body, 0, 300));
        return false;
    }

    $tx = $data['data'] ?? [];
    $paid = ($tx['status'] ?? '') === 'successful';
    $amountOk = (float)($tx['amount'] ?? 0) + 0.01 >= (float)money_major((int)$order['amount']);
    $currencyOk = strtoupper((string)($tx['currency'] ?? '')) === strtoupper((string)$order['currency']);
    $refOk = (string)($tx['tx_ref'] ?? '') === (string)$order['reference'];

    if ($paid && $amountOk && $currencyOk && $refOk) {
        site_db()->prepare('UPDATE orders SET gateway_ref = ? WHERE reference = ?')
            ->execute([(string)($tx['id'] ?? ''), $order['reference']]);
        return true;
    }

    if ($paid && !$amountOk) {
        site_log('Flutterwave underpayment for ' . $order['reference'] . ': expected ' . money_major((int)$order['amount']) . ', got ' . ($tx['amount'] ?? 0));
    }
    return false;
}

/**
 * Re-check a pending order with whichever gateway took it. Safe to call
 * repeatedly; only a successful verification flips the order to paid.
 */
function order_refresh(array $order): array
{
    if (($order['status'] ?? '') !== 'pending') {
        return $order;
    }

    $gateway = (string)$order['gateway'];
    $paid = false;
    if ($gateway === 'paystack') {
        $paid = paystack_verify($order);
    } elseif ($gateway === 'flutterwave') {
        $paid = flutterwave_verify($order);
    }

    return $paid ? order_mark_paid($order) : $order;
}

// --- HTTP --------------------------------------------------------------------

function http_json(string $method, string $url, array $headers = [], ?array $payload = null): array
{
    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
        CURLOPT_USERAGENT      => 'Dukani-POS-Site/1.0',
    ];

    if (strtoupper($method) === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload ?? []);
    }

    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    if ($body === false) {
        site_log('HTTP ' . $method . ' ' . $url . ' failed: ' . $error);
        return [0, ''];
    }

    return [$status, (string)$body];
}

// --- Mail --------------------------------------------------------------------

function send_order_email(array $order): void
{
    $mail = site_config('mail');
    if (empty($mail['enabled']) || !filter_var($mail['from'] ?? '', FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $subject = 'Your ' . site_config('product') . ' licence — ' . $order['reference'];
    $download = download_url($order);
    $body = implode("\r\n", [
        'Hi ' . $order['customer_name'] . ',',
        '',
        'Thank you for buying ' . site_config('product') . ' (' . $order['plan_name'] . ').',
        '',
        'Licence key : ' . $order['license_key'],
        'Order       : ' . $order['reference'],
        'Amount      : ' . money_kes((int)$order['amount']),
        '',
        'Download the installer (link stays valid for this order):',
        $download,
        '',
        'Run the installer, then paste your licence key on the welcome screen.',
        'Need a hand? Reply to this email or WhatsApp ' . site_config('phone') . '.',
        '',
        '— ' . site_config('company'),
    ]);

    $headers = [
        'From: ' . site_config('product') . ' <' . $mail['from'] . '>',
        'Reply-To: ' . site_config('email'),
        'Content-Type: text/plain; charset=UTF-8',
        'MIME-Version: 1.0',
    ];
    if (!empty($mail['bcc'])) {
        $headers[] = 'Bcc: ' . $mail['bcc'];
    }

    @mail($order['email'], $subject, $body, implode("\r\n", $headers), '-f' . $mail['from']);
}

// --- Reviews -----------------------------------------------------------------

function review_approved(int $limit = 24): array
{
    $limit = max(1, min(100, $limit));
    return site_db()->query(
        "SELECT name, business, role, rating, message, created_at FROM reviews
         WHERE status = 'approved' ORDER BY id DESC LIMIT {$limit}"
    )->fetchAll();
}

function review_summary(?array $reviews = null): array
{
    $reviews ??= review_approved(500);
    $count = count($reviews);
    $total = 0;
    $dist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    foreach ($reviews as $review) {
        $rating = max(1, min(5, (int)$review['rating']));
        $total += $rating;
        $dist[$rating]++;
    }

    return [
        'count'   => $count,
        'average' => $count > 0 ? round($total / $count, 1) : 0.0,
        'dist'    => $dist,
    ];
}
