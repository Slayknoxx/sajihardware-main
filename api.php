<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/license.php';
require_once __DIR__ . '/lib/import.php';
require_once __DIR__ . '/lib/analytics.php';
require_once __DIR__ . '/lib/stock.php';
require_once __DIR__ . '/lib/products.php';
require_once __DIR__ . '/lib/people.php';
require_once __DIR__ . '/lib/quotations.php';
require_once __DIR__ . '/lib/cashflow.php';
require_once __DIR__ . '/lib/staff.php';
require_once __DIR__ . '/lib/exports.php';
require_once __DIR__ . '/lib/admin.php';
require_once __DIR__ . '/lib/credit.php';
require_once __DIR__ . '/lib/returns.php';
require_once __DIR__ . '/lib/purchases.php';
require_once __DIR__ . '/lib/shifts.php';
require_once __DIR__ . '/lib/reset.php';
require_once __DIR__ . '/lib/uploads.php';

$action = $_GET['action'] ?? '';

// Lightweight runtime signals used by the desktop launcher to keep the local
// server alive while the POS page is open and stop it when the app is closed.
// They deliberately skip the database/session so they stay fast and work on
// the login screen too. Only record signals when the supervisor has created
// its flag file, so hosted deployments do not get pointless disk writes.
$runtimeDir = DATA_PATH . DIRECTORY_SEPARATOR . 'logs';
$superviseFlag = $runtimeDir . DIRECTORY_SEPARATOR . 'runtime.supervise';
if ($action === 'heartbeat' || $action === 'goodbye') {
    if (is_file($superviseFlag)) {
        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0775, true);
        }
        $runtimeFile = $runtimeDir . DIRECTORY_SEPARATOR . ($action === 'heartbeat' ? 'runtime.heartbeat' : 'runtime.goodbye');
        @file_put_contents($runtimeFile, sprintf('%.6f', microtime(true)), LOCK_EX);
    }
    security_send_headers();
    json_response(['ok' => true]);
}

$timeoutMinutes = 30;
if ($action !== 'health') {
    init_db();
    $timeoutMinutes = max(5, min(1440, (int)settings_get('session_timeout_minutes', '30')));
}
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
session_set_cookie_params([
    'lifetime' => $timeoutMinutes * 60,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
security_send_headers();

// Every mutating request needs the session CSRF token. Login is exempt because
// no authenticated token exists until the login response creates one.
if ($action !== 'login') {
    security_require_csrf();
}

if (isset($_SESSION['user'])) {
    $lastSeen = (int)($_SESSION['last_seen'] ?? 0);
    if ($lastSeen > 0 && (time() - $lastSeen) > $timeoutMinutes * 60) {
        $_SESSION = [];
        session_unset();
        session_destroy();
    } else {
        $_SESSION['last_seen'] = time();
    }
}

try {
    if ($action === 'login') {
        security_check_origin();
        $data = input_json();
        $username = trim((string)($data['username'] ?? ''));
        $ip = security_client_ip();
        $lockedSeconds = security_login_lock_seconds($username, $ip);
        if ($lockedSeconds > 0) {
            json_response([
                'error' => 'Too many failed attempts. Try again in ' . (int)ceil($lockedSeconds / 60) . ' minute(s).',
                'code' => 'LOCKED',
            ], 429);
        }
        $stmt = db()->prepare('SELECT * FROM users WHERE username = ? AND active = 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        $password = (string)($data['password'] ?? '');
        if (!$user || !verify_password_local($password, $user['password_hash'])) {
            security_record_login($username, $ip, false);
            json_response(['error' => 'Invalid username or password'], 401);
        }
        security_record_login($username, $ip, true);

        // Prevent session fixation: issue a new ID once credentials are verified.
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => $user['id'], 'username' => $user['username'], 'full_name' => $user['full_name'], 'role' => $user['role'], 'branch' => $user['branch'], 'session_version' => (int)($user['session_version'] ?? 0), 'must_change_password' => !empty($user['must_change_password'])];
        $_SESSION['last_seen'] = time();
        audit($user['username'], 'LOGIN');
        json_response([
            'user' => $_SESSION['user'],
            'csrf' => security_csrf_token(),
            'license' => license_status(),
            'company' => company_profile(),
            'setup_completed' => (string)(settings_get('setup_completed', '0') ?? '0') === '1',
            'permissions' => role_permissions_config()[$user['role']] ?? [],
            'pages' => role_pages((string)$user['role']),
            'version' => APP_VERSION,
        ]);
    }
    if ($action === 'logout') {
        session_destroy();
        json_response(['ok' => true]);
    }
    if ($action === 'me') {
        $me = session_current_user();
        if ($me) {
            try {
                license_checkin();
            } catch (Throwable $e) {
                app_log('Session check error: ' . $e->getMessage());
            }
        }
        json_response([
            'user' => $me,
            'company' => company_profile(),
            'csrf' => security_csrf_token(),
            'license' => license_status(),
            'version' => APP_VERSION,
            'setup_completed' => (string)(settings_get('setup_completed', '0') ?? '0') === '1',
            'permissions' => $me ? (role_permissions_config()[$me['role']] ?? []) : [],
            'pages' => $me ? role_pages((string)$me['role']) : [],
        ]);
    }

    if ($action === 'health') {
        json_response(['ok' => true, 'mode' => 'local', 'time' => date(DATE_ATOM)]);
    }

    $user = require_login();
    if (!empty($user['must_change_password']) && !in_array($action, ['change_password'], true)) {
        json_response([
            'error' => 'Change your password before continuing.',
            'code' => 'PASSWORD_CHANGE_REQUIRED',
        ], 403);
    }

    if ($action === 'change_password') {
        $d = input_json();
        $currentPassword = (string)($d['current_password'] ?? '');
        $newPassword = (string)($d['new_password'] ?? '');
        $confirmPassword = isset($d['confirm_password']) ? (string)$d['confirm_password'] : $newPassword;
        if ($currentPassword === '') {
            json_response(['error' => 'Enter your current password'], 400);
        }
        $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $currentHash = $stmt->fetchColumn();
        if ($currentHash === false || !verify_password_local($currentPassword, (string)$currentHash)) {
            json_response(['error' => 'Current password is incorrect'], 400);
        }
        if (strlen($newPassword) < 10) {
            json_response(['error' => 'New password must be at least 10 characters'], 400);
        }
        if ($newPassword === 'admin123') {
            json_response(['error' => 'Choose a password other than the default'], 400);
        }
        if (hash_equals($currentPassword, $newPassword)) {
            json_response(['error' => 'Choose a new password different from the current one'], 400);
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            json_response(['error' => 'The new passwords do not match'], 400);
        }
        $newVersion = (int)$user['session_version'] + 1;
        db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0, session_version = ? WHERE id = ?')
            ->execute([hash_password_local($newPassword), $newVersion, (int)$user['id']]);
        session_regenerate_id(true);
        $_SESSION['user']['session_version'] = $newVersion;
        $_SESSION['user']['must_change_password'] = false;
        audit($user['username'], 'PASSWORD_CHANGE');
        json_response(['ok' => true, 'csrf' => security_csrf_token()]);
    }

    if ($action === 'system_health') {
        require_role(['ADMIN']);
        $latestRun = db()->query('SELECT status, findings_json, started_at, completed_at FROM integrity_runs ORDER BY id DESC LIMIT 1')->fetch();
        $logPath = DATA_PATH . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log';
        $lastBackup = null;
        $backups = backup_list();
        if ($backups !== []) {
            $lastBackup = $backups[0]['created_at'];
        }
        json_response([
            'database' => strtolower((string)db()->query('PRAGMA integrity_check')->fetchColumn()) === 'ok' ? 'OK' : 'FAILED',
            'foreign_key_violations' => count(db()->query('PRAGMA foreign_key_check')->fetchAll()),
            'last_backup' => $lastBackup,
            'log_bytes' => is_file($logPath) ? (int)filesize($logPath) : 0,
            'latest_integrity_run' => $latestRun ? [
                'status' => $latestRun['status'],
                'findings' => json_decode((string)$latestRun['findings_json'], true) ?: [],
                'started_at' => $latestRun['started_at'],
                'completed_at' => $latestRun['completed_at'],
            ] : null,
        ]);
    }

    if ($action === 'save_role_settings') {
        require_role(['ADMIN']);
        $d = input_json();
        $timeout = filter_var($d['session_timeout_minutes'] ?? null, FILTER_VALIDATE_INT);
        if ($timeout === false || $timeout < 5 || $timeout > 1440) {
            json_response(['error' => 'Session timeout must be between 5 and 1440 minutes'], 400);
        }
        $current = role_permissions_config();
        $submitted = $d['permissions'] ?? null;
        if (!is_array($submitted)) {
            json_response(['error' => 'Role permissions are invalid'], 400);
        }
        foreach (['MANAGER', 'EMPLOYEE'] as $role) {
            if (!isset($submitted[$role]) || !is_array($submitted[$role])) {
                json_response(['error' => 'Role permissions are incomplete'], 400);
            }
            $limit = filter_var($submitted[$role]['discount_max_percent'] ?? null, FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 0 || $limit > 100) {
                json_response(['error' => 'Discount limits must be between 0 and 100 percent'], 400);
            }
            foreach (['sale.void', 'cost.view', 'records.delete'] as $permission) {
                if (!array_key_exists($permission, $submitted[$role]) || !is_bool($submitted[$role][$permission])) {
                    json_response(['error' => 'Role permission values must be true or false'], 400);
                }
                $current[$role][$permission] = $submitted[$role][$permission];
            }
            $current[$role]['discount_max_percent'] = $limit;
        }
        $current['ADMIN'] = ['sale.void' => true, 'cost.view' => true, 'records.delete' => true, 'discount_max_percent' => 100];
        settings_set('session_timeout_minutes', (string)$timeout);
        settings_set('role_permissions', json_encode($current, JSON_THROW_ON_ERROR));
        audit($user['username'], 'SAVE_ROLE_SETTINGS');
        json_response(['ok' => true, 'session_timeout_minutes' => $timeout, 'permissions' => $current]);
    }

    if ($action === 'admin_settings') {
        require_role(['ADMIN']);
        json_response([
            'session_timeout_minutes' => (int)(settings_get('session_timeout_minutes', '30') ?? 30),
            'permissions' => role_permissions_config(),
        ]);
    }

    if ($action === 'audit_list') {
        require_role(['ADMIN']);
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(10, min(100, (int)($_GET['limit'] ?? 25)));
        $search = trim((string)($_GET['search'] ?? ''));
        $where = '';
        $params = [];
        if ($search !== '') {
            $where = ' WHERE actor LIKE ? OR action LIKE ? OR details LIKE ?';
            $term = '%' . $search . '%';
            $params = [$term, $term, $term];
        }
        $count = db()->prepare('SELECT COUNT(*) FROM audit_logs' . $where);
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $query = db()->prepare('SELECT id, actor, action, details, created_at FROM audit_logs' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?');
        $query->execute(array_merge($params, [$limit, ($page - 1) * $limit]));
        json_response(['rows' => $query->fetchAll(), 'page' => $page, 'limit' => $limit, 'total' => $total, 'pages' => (int)ceil($total / $limit)]);
    }

    integrity_check_if_due();

    // Safety net: keep taking automatic backups.
    backup_auto_maybe();

    // Actions that must remain reachable while unlicensed so an admin can activate.
    if (!license_action_is_exempt($action)) {
        license_require();
    }

    if ($action === 'license_status') {
        json_response(['license' => license_status(), 'version' => APP_VERSION]);
    }

    if ($action === 'license_activate') {
        require_role(['ADMIN']);
        $d = input_json();
        try {
            $status = license_activate((string)($d['key'] ?? ''));
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response(['ok' => true, 'license' => $status]);
    }

    if ($action === 'license_deactivate') {
        require_role(['ADMIN']);
        license_deactivate();
        json_response(['ok' => true, 'license' => license_status()]);
    }

    if ($action === 'dashboard') {
        $pdo = db();
        $today = date('Y-m-d');
        $sales = $pdo->query("SELECT COALESCE(SUM(total),0) total, COUNT(*) count FROM sales WHERE status='COMPLETED' AND date(created_at)=date('now')")->fetch();
        $month = $pdo->query("SELECT COALESCE(SUM(total),0) total FROM sales WHERE status='COMPLETED' AND strftime('%Y-%m', created_at)=strftime('%Y-%m','now')")->fetch();
        $low = $pdo->query('SELECT COUNT(*) FROM products WHERE quantity <= reorder_level')->fetchColumn();
        $stock = $pdo->query('SELECT COALESCE(SUM(quantity * buying_price),0) value FROM products')->fetchColumn();
        $recent = $pdo->query("SELECT receipt_no, customer_name, payment_method, total, created_at FROM sales WHERE status='COMPLETED' AND date(created_at)=date('now') ORDER BY id DESC LIMIT 8")->fetchAll();
        json_response([
            'today' => $sales,
            'month_total' => $month['total'],
            'low_stock' => $low,
            'stock_value' => role_has_permission((string)$user['role'], 'cost.view') ? $stock : null,
            'recent_sales' => $recent,
        ]);
    }

    if ($action === 'analytics') {
        require_role(['ADMIN','MANAGER']);
        $d = input_json();
        json_response(analytics_report($user, is_array($d) ? $d : []));
    }

    if ($action === 'list') {
        $table = $_GET['table'] ?? '';
        $allowed = ['products','customers','suppliers','employees','branches','held_sales','returns','expenses','cash_transactions','quotations','purchase_orders','purchase_order_items','customer_payments','supplier_payments','sync_queue','audit_logs','users','sales','sale_items'];
        if (!in_array($table, $allowed, true)) {
            json_response(['error' => 'Unsupported table'], 400);
        }
        $tableRoles = [
            'users' => ['ADMIN'],
            'employees' => ['ADMIN', 'MANAGER'],
            'branches' => ['ADMIN', 'MANAGER'],
            'customers' => ['ADMIN', 'MANAGER'],
            'suppliers' => ['ADMIN', 'MANAGER'],
            'sales' => ['ADMIN', 'MANAGER', 'EMPLOYEE'],
            'sale_items' => ['ADMIN', 'MANAGER'],
            'returns' => ['ADMIN', 'MANAGER'],
            'expenses' => ['ADMIN', 'MANAGER'],
            'cash_transactions' => ['ADMIN', 'MANAGER'],
            'purchase_orders' => ['ADMIN', 'MANAGER'],
            'purchase_order_items' => ['ADMIN', 'MANAGER'],
            'customer_payments' => ['ADMIN', 'MANAGER'],
            'supplier_payments' => ['ADMIN', 'MANAGER'],
            'sync_queue' => ['ADMIN', 'MANAGER'],
            'audit_logs' => ['ADMIN'],
        ];
        if (isset($tableRoles[$table])) {
            require_role($tableRoles[$table]);
        }
        if ($table === 'users') {
            $rows = db()->query('SELECT id, username, full_name, role, branch, active, created_at FROM users ORDER BY id DESC')->fetchAll();
        } elseif ($table === 'products') {
            $rows = db()->query('SELECT p.*, COALESCE(s.name, "Unassigned") supplier_name FROM products p LEFT JOIN suppliers s ON s.id=p.supplier_id ORDER BY p.id DESC LIMIT 300')->fetchAll();
            if (!role_has_permission((string)$user['role'], 'cost.view')) {
                foreach ($rows as &$row) {
                    unset($row['buying_price']);
                }
                unset($row);
            }
        } elseif (in_array($table, ['customers', 'suppliers'], true)) {
            require_role(['ADMIN', 'MANAGER']);
            $rows = db()->query("SELECT * FROM {$table} ORDER BY id DESC LIMIT 300")->fetchAll();
        } elseif ($table === 'sales') {
            if ((string)$user['role'] === 'EMPLOYEE') {
                $stmt = db()->prepare("SELECT * FROM sales WHERE status='COMPLETED' AND date(created_at) = ? ORDER BY id DESC LIMIT 300");
                $stmt->execute([security_business_day_date()]);
                $rows = $stmt->fetchAll();
            } else {
                $rows = db()->query("SELECT * FROM sales WHERE status='COMPLETED' ORDER BY id DESC LIMIT 300")->fetchAll();
            }
        } elseif ($table === 'sale_items') {
            require_role(['ADMIN', 'MANAGER']);
            $rows = db()->query('SELECT * FROM sale_items ORDER BY id DESC LIMIT 300')->fetchAll();
        } elseif ($table === 'returns') {
            $rows = db()->query('SELECT r.*, p.name AS product_name, p.sku AS product_sku FROM returns r LEFT JOIN products p ON p.id = r.product_id ORDER BY r.id DESC LIMIT 300')->fetchAll();
        } elseif ($table === 'quotations') {
            $rows = db()->query('SELECT q.id, q.quote_no, q.customer_name, q.customer_kra_pin, q.subtotal, q.tax, q.discount, q.total, q.status, q.valid_until, q.converted_sale_id, q.created_at, s.receipt_no FROM quotations q LEFT JOIN sales s ON s.id=q.converted_sale_id ORDER BY q.id DESC LIMIT 300')->fetchAll();
        } elseif ($table === 'held_sales' && !in_array((string)$user['role'], ['ADMIN', 'MANAGER'], true)) {
            $stmt = db()->prepare('SELECT * FROM held_sales WHERE created_by = ? ORDER BY id DESC LIMIT 300');
            $stmt->execute([(int)$user['id']]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = db()->query("SELECT * FROM {$table} ORDER BY id DESC LIMIT 300")->fetchAll();
        }
        $payload = ['rows' => $rows];
        if ($table === 'products') {
            $payload['next_sku'] = next_product_sku();
        }
        json_response($payload);
    }

    if ($action === 'customer_options') {
        // Lightweight customer picker for the checkout form; every signed-in
        // role needs it, so it only exposes id/name/phone.
        $rows = db()->query('SELECT id, name, phone FROM customers ORDER BY name LIMIT 500')->fetchAll();
        json_response(['rows' => $rows]);
    }

    if ($action === 'create_customer_payment') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        try {
            $result = customer_payment_record($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'create_supplier_payment') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        try {
            $result = supplier_payment_record($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'create_return') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        try {
            $result = return_record($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'create_purchase_order') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        try {
            $result = purchase_order_create($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'receive_purchase_order') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        try {
            $result = purchase_order_receive($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'cancel_purchase_order') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        try {
            $result = purchase_order_cancel($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'po_detail') {
        require_role(['ADMIN','MANAGER']);
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            json_response(['error' => 'Choose a purchase order'], 400);
        }
        $order = purchase_order_detail($id);
        if (!$order) {
            json_response(['error' => 'Purchase order not found'], 404);
        }
        json_response(['order' => $order]);
    }

    if ($action === 'receivables') {
        require_role(['ADMIN','MANAGER']);
        json_response(receivables_summary());
    }

    if ($action === 'sale_lookup') {
        // Receipt lookup for the returns panel: sale header plus lines with
        // how many units have already been returned per line.
        require_role(['ADMIN','MANAGER']);
        $receipt = trim((string)($_GET['receipt'] ?? ''));
        if ($receipt === '') {
            json_response(['error' => 'Enter a receipt number'], 400);
        }
        $stmt = db()->prepare("SELECT * FROM sales WHERE receipt_no = ? AND status = 'COMPLETED'");
        $stmt->execute([$receipt]);
        $sale = $stmt->fetch();
        if (!$sale) {
            json_response(['error' => 'No completed sale found for that receipt'], 404);
        }
        $items = db()->prepare(
            'SELECT si.id, si.product_id, si.product_name, si.quantity, si.unit_price, si.total,
                    COALESCE((SELECT SUM(r.quantity) FROM returns r WHERE r.sale_item_id = si.id),0) AS returned_quantity
             FROM sale_items si
             WHERE si.sale_id = ?
             ORDER BY si.id'
        );
        $items->execute([(int)$sale['id']]);
        $sale['items'] = $items->fetchAll();
        json_response(['sale' => $sale]);
    }

    if ($action === 'shift_open') {
        $user = require_role(['ADMIN','MANAGER','EMPLOYEE']);
        $d = input_json();
        try {
            $result = shift_open($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'shift_close') {
        $user = require_role(['ADMIN','MANAGER','EMPLOYEE']);
        $d = input_json();
        try {
            $result = shift_close($user, is_array($d) ? $d : []);
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'shift_current') {
        $user = require_role(['ADMIN','MANAGER','EMPLOYEE']);
        json_response(['shift' => shift_current($user)]);
    }

    if ($action === 'shift_history') {
        require_role(['ADMIN','MANAGER']);
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
        json_response(['rows' => shift_history($limit)]);
    }

    if ($action === 'update_person') {
        $user = require_role(['ADMIN','MANAGER']);
        json_response(person_update($user, input_json()));
    }

    if ($action === 'update_cash_entry') {
        $user = require_role(['ADMIN']);
        json_response(cash_entry_update($user, input_json()));
    }

    if ($action === 'update_staff') {
        $user = require_role(['ADMIN','MANAGER']);
        json_response(staff_update($user, input_json()));
    }

    if ($action === 'delete_staff') {
        $user = require_role(['ADMIN']);
        json_response(staff_delete($user, input_json()));
    }

    if ($action === 'delete_person') {
        require_permission('records.delete');
        $d = input_json();
        $table = ($d['table'] ?? '') === 'suppliers' ? 'suppliers' : (($d['table'] ?? '') === 'customers' ? 'customers' : '');
        $id = (int)($d['id'] ?? 0);
        if (!$table || $id < 1) json_response(['error' => 'A valid customer or supplier is required'], 400);
        $stmt = db()->prepare("SELECT name FROM {$table} WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_response(['error' => 'Record not found'], 404);
        if ($table === 'customers') {
            $stmt = db()->prepare('SELECT COUNT(*) FROM sales WHERE customer_id=?');
            $stmt->execute([$id]);
            if ((int)$stmt->fetchColumn() > 0) json_response(['error' => 'Customer has sales and cannot be deleted'], 409);
        } else {
            $stmt = db()->prepare('SELECT COUNT(*) FROM purchase_orders WHERE supplier_id=?');
            $stmt->execute([$id]);
            if ((int)$stmt->fetchColumn() > 0) json_response(['error' => 'Supplier has purchase orders and cannot be deleted'], 409);
        }
        db()->prepare("DELETE FROM {$table} WHERE id=?")->execute([$id]);
        audit($user['username'], 'DELETE_' . strtoupper($table), $row['name']);
        json_response(['ok' => true]);
    }

    if ($action === 'cash_flow') {
        require_role(['ADMIN','MANAGER']);
        json_response(cash_flow_report(input_json()));
    }

    if ($action === 'export_csv') {
        $user = require_role(['ADMIN','MANAGER']);
        $export = csv_export_file($user, (string)($_GET['type'] ?? ''), $_GET);
        audit($user['username'], 'EXPORT_CSV', $export['type']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
        header('X-Content-Type-Options: nosniff');
        echo $export['csv'];
        exit;
    }

    if ($action === 'reset_business_data') {
        require_role(['ADMIN']);
        $d = input_json();
        if (($d['confirmation'] ?? '') !== 'RESET BUSINESS DATA') {
            json_response(['error' => 'Type RESET BUSINESS DATA to confirm'], 400);
        }
        business_data_reset($user);
        json_response(['ok' => true]);
    }

    if ($action === 'etims_summary') {
        require_role(['ADMIN','MANAGER']);
        $rows = db()->query("SELECT etims_status, COUNT(*) count, COALESCE(SUM(total),0) total FROM sales WHERE status='COMPLETED' GROUP BY etims_status")->fetchAll();
        $rates = array_map('floatval', array_column(db()->query('SELECT DISTINCT vat_rate FROM products ORDER BY vat_rate')->fetchAll(), 'vat_rate'));
        json_response(['vat_rate' => count($rates) === 1 ? $rates[0] : null, 'vat_rates' => $rates, 'rows' => $rows]);
    }

    if ($action === 'stock_analytics') {
        require_role(['ADMIN','MANAGER']);
        $rows = db()->query('SELECT COALESCE(s.name, "Unassigned") supplier_name, p.name product, p.supplied_quantity total_units_supplied, p.quantity units_available_in_stock, COALESCE(SUM(CASE WHEN sa.status="COMPLETED" THEN si.quantity ELSE 0 END),0) units_sold, p.supplied_quantity - COALESCE(SUM(CASE WHEN sa.status="COMPLETED" THEN si.quantity ELSE 0 END),0) remaining_units FROM products p LEFT JOIN suppliers s ON s.id=p.supplier_id LEFT JOIN sale_items si ON si.product_id=p.id LEFT JOIN sales sa ON sa.id=si.sale_id GROUP BY p.id, supplier_name, p.name, p.supplied_quantity, p.quantity ORDER BY supplier_name, p.name')->fetchAll();
        $summary = db()->query('SELECT COUNT(*) products, COALESCE(SUM(CASE WHEN quantity <= reorder_level THEN 1 ELSE 0 END),0) low_stock, COALESCE(SUM(CASE WHEN quantity <= 0 THEN 1 ELSE 0 END),0) out_of_stock, COALESCE(SUM(quantity * buying_price),0) at_cost, COALESCE(SUM(quantity * selling_price),0) at_retail FROM products')->fetch() ?: [];
        $canViewCost = role_has_permission((string)$user['role'], 'cost.view');
        $atCost = (float)($summary['at_cost'] ?? 0);
        $atRetail = (float)($summary['at_retail'] ?? 0);
        $summary['at_cost'] = $canViewCost ? $atCost : null;
        $summary['at_retail'] = $atRetail;
        $summary['potential_margin'] = $canViewCost ? $atRetail - $atCost : null;
        json_response(['rows' => $rows, 'summary' => $summary]);
    }

    if ($action === 'create_quotation') {
        require_role(['ADMIN','MANAGER','EMPLOYEE']);
        $d = input_json();
        $cart = is_array($d['cart'] ?? null) ? $d['cart'] : [];
        if (!$cart) json_response(['error' => 'Quotation must contain at least one product'], 400);
        $pdo = db();
        $subtotal = 0;
        $items = [];
        foreach ($cart as $item) {
            $stmt = $pdo->prepare('SELECT id, name, selling_price, vat_rate FROM products WHERE id=?');
            $stmt->execute([(int)($item['id'] ?? 0)]);
            $product = $stmt->fetch();
            $quantity = filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity < 1 || $quantity > 10000) {
                json_response(['error' => 'Quotation quantities must be positive whole numbers'], 400);
            }
            if (!$product) json_response(['error' => 'Product not found'], 404);
            $lineTotal = (int)$product['selling_price'] * $quantity;
            $subtotal += $lineTotal;
            $items[] = [$product, $quantity, $lineTotal];
        }
        $discount = money_to_minor($d['discount'] ?? 0);
        $permissions = role_permissions_config();
        $maxDiscount = (int)($permissions[$user['role']]['discount_max_percent'] ?? 0);
        if ($discount < 0 || $discount > $subtotal || $discount * 100 > $subtotal * $maxDiscount) {
            json_response(['error' => 'Quotation discount exceeds the amount allowed for your role'], 400);
        }
        $tax = 0;
        $discountAllocated = 0;
        foreach ($items as $index => [$product, $quantity, $lineTotal]) {
            $lineDiscount = $index === count($items) - 1
                ? $discount - $discountAllocated
                : intdiv($discount * $lineTotal, max(1, $subtotal));
            $discountAllocated += $lineDiscount;
            $rate = max(0.0, min(1.0, (float)$product['vat_rate']));
            $tax += (int)round(($lineTotal - $lineDiscount) * $rate / (1 + $rate), 0, PHP_ROUND_HALF_UP);
        }
        $total = $subtotal - $discount;
        $customerKraPin = trim((string)($d['customer_kra_pin'] ?? ''));
        if (mb_strlen($customerKraPin) > 40) {
            json_response(['error' => 'KRA PIN must be 40 characters or fewer'], 400);
        }
        $quoteNo = 'QT-' . date('Ymd-His') . '-' . random_int(100, 999);
        db_begin_immediate();
        $pdo->prepare('INSERT INTO quotations(quote_no, customer_id, customer_name, customer_kra_pin, subtotal, tax, discount, total, valid_until, created_by) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$quoteNo, !empty($d['customer_id']) ? (int)$d['customer_id'] : null, $d['customer_name'] ?? 'Walk-in Customer', $customerKraPin, $subtotal, $tax, $discount, $total, $d['valid_until'] ?? null, $user['id']]);
        $quoteId = (int)$pdo->lastInsertId();
        foreach ($items as [$product, $quantity, $lineTotal]) {
            $pdo->prepare('INSERT INTO quotation_items(quotation_id, product_id, product_name, quantity, unit_price, total) VALUES(?,?,?,?,?,?)')
                ->execute([$quoteId, $product['id'], $product['name'], $quantity, $product['selling_price'], $lineTotal]);
        }
        db_commit();
        audit($user['username'], 'CREATE_QUOTATION', $quoteNo);
        json_response(['ok' => true, 'id' => $quoteId, 'quote_no' => $quoteNo]);
    }

    if ($action === 'update_quotation') {
        $user = require_role(['ADMIN','MANAGER']);
        json_response(quotation_update($user, input_json()));
    }

    if ($action === 'quotation_detail') {
        require_login();
        $id = (int)($_GET['id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM quotations WHERE id=?');
        $stmt->execute([$id]);
        $quote = $stmt->fetch();
        if (!$quote) json_response(['error' => 'Quotation not found'], 404);
        $stmt = db()->prepare('SELECT * FROM quotation_items WHERE quotation_id=?');
        $stmt->execute([$id]);
        json_response(['quotation' => $quote, 'items' => $stmt->fetchAll(), 'company' => company_profile()]);
    }

    if ($action === 'delete_quotation') {
        $user = require_permission('records.delete');
        $id = (int)(input_json()['id'] ?? 0);
        $result = quotation_delete($user, $id);
        if ($result === null) json_response(['error' => 'Quotation not found'], 404);
        json_response($result);
    }

    if ($action === 'accept_quotation') {
        require_role(['ADMIN','MANAGER','EMPLOYEE']);
        $id = (int)(input_json()['id'] ?? 0);
        $stmt = db()->prepare('SELECT quote_no, status FROM quotations WHERE id=?');
        $stmt->execute([$id]);
        $quote = $stmt->fetch();
        if (!$quote) json_response(['error' => 'Quotation not found'], 404);
        if ($quote['status'] === 'CONVERTED') json_response(['error' => 'Quotation is already a sale'], 409);
        db()->prepare("UPDATE quotations SET status='ACCEPTED' WHERE id=?")->execute([$id]);
        audit($user['username'], 'ACCEPT_QUOTATION', $quote['quote_no']);
        json_response(['ok' => true]);
    }

    if ($action === 'convert_quotation') {
        require_role(['ADMIN','MANAGER','EMPLOYEE']);
        $d = input_json();
        $quotationId = (int)($d['id'] ?? 0);
        $paymentMethod = trim((string)($d['payment_method'] ?? 'Cash')) ?: 'Cash';
        if (!in_array($paymentMethod, PAYMENT_METHODS, true)) {
            json_response(['error' => 'Choose a supported payment method for the conversion'], 400);
        }
        $amountPaid = money_to_minor($d['amount_paid'] ?? 0);
        $pdo = db();
        db_begin_immediate();
        try {
            $stmt = $pdo->prepare('SELECT * FROM quotations WHERE id=?');
            $stmt->execute([$quotationId]);
            $quote = $stmt->fetch();
            if (!$quote) {
                db_rollback();
                json_response(['error' => 'Quotation not found'], 404);
            }
            if ($quote['status'] === 'CONVERTED') {
                $saleStmt = $pdo->prepare('SELECT id, receipt_no FROM sales WHERE quotation_id=?');
                $saleStmt->execute([$quotationId]);
                $sale = $saleStmt->fetch();
                db_commit();
                json_response([
                    'ok' => true,
                    'sale_id' => (int)$sale['id'],
                    'receipt_no' => $sale['receipt_no'],
                    'idempotent_replay' => true,
                    'receipt' => sale_receipt_payload((int)$sale['id']),
                ]);
            }
            if ($quote['status'] !== 'ACCEPTED') {
                db_rollback();
                json_response(['error' => 'Accept the quotation before converting it to a sale'], 409);
            }
            $itemsStmt = $pdo->prepare('SELECT * FROM quotation_items WHERE quotation_id=?');
            $itemsStmt->execute([$quotationId]);
            $items = $itemsStmt->fetchAll();
            if (!$items) {
                db_rollback();
                json_response(['error' => 'Quotation has no items'], 400);
            }
            $totalCents = (int)$quote['total'];
            if ($paymentMethod === 'Cash') {
                $amountPaid = $amountPaid > 0 ? $amountPaid : $totalCents;
                if ($amountPaid < $totalCents) {
                    db_rollback();
                    json_response(['error' => 'Amount paid cannot be less than the quotation total'], 400);
                }
            } elseif ($paymentMethod === 'Credit') {
                $amountPaid = max(0, min($amountPaid, $totalCents));
            } else {
                $amountPaid = $totalCents;
            }
            $creditCents = $paymentMethod === 'Credit' ? $totalCents - $amountPaid : 0;
            if ($creditCents > 0 && $quote['customer_id'] === null) {
                db_rollback();
                json_response(['error' => 'Credit conversions require a saved customer'], 400);
            }
            foreach ($items as $item) {
                $stock = $pdo->prepare('UPDATE products SET quantity=quantity-? WHERE id=? AND quantity>=?');
                $stock->execute([(int)$item['quantity'], (int)$item['product_id'], (int)$item['quantity']]);
                if ($stock->rowCount() !== 1) {
                    db_rollback();
                    json_response(['error' => 'Insufficient stock for ' . $item['product_name']], 409);
                }
            }
            $receipt = receipt_no();
            $changeDue = $paymentMethod === 'Cash' ? $amountPaid - $totalCents : 0;
            $effectiveVatRate = $totalCents > (int)$quote['tax'] ? (int)$quote['tax'] / ($totalCents - (int)$quote['tax']) : 0.0;
            $branchId = null;
            $branchStmt = $pdo->prepare('SELECT id FROM branches WHERE name = ?');
            $branchStmt->execute([(string)($user['branch'] ?? '')]);
            $foundBranch = $branchStmt->fetchColumn();
            if ($foundBranch !== false) {
                $branchId = (int)$foundBranch;
            }
            $pdo->prepare('INSERT INTO sales(receipt_no, customer_id, customer_name, payment_method, subtotal, tax, discount, total, amount_paid, change_due, status, etims_status, cashier_name, created_by, quotation_id, paid_at, vat_amount, vat_rate, branch_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$receipt, $quote['customer_id'], $quote['customer_name'], $paymentMethod, $quote['subtotal'], $quote['tax'], $quote['discount'], $totalCents, $amountPaid, $changeDue, 'COMPLETED', 'PENDING', $user['full_name'] ?: $user['username'], $user['id'], $quotationId, date('Y-m-d H:i:s'), $quote['tax'], $effectiveVatRate, $branchId]);
            $saleId = (int)$pdo->lastInsertId();
            if ($creditCents > 0) {
                $pdo->prepare('UPDATE customers SET balance = balance + ? WHERE id = ?')
                    ->execute([$creditCents, (int)$quote['customer_id']]);
            }
            foreach ($items as $item) {
                $productCost = $pdo->prepare('SELECT buying_price FROM products WHERE id = ?');
                $productCost->execute([(int)$item['product_id']]);
                $costPrice = $productCost->fetchColumn();
                $pdo->prepare('INSERT INTO sale_items(sale_id, product_id, product_name, quantity, unit_price, total, cost_price) VALUES(?,?,?,?,?,?,?)')->execute([$saleId, $item['product_id'], $item['product_name'], $item['quantity'], $item['unit_price'], $item['total'], $costPrice !== false ? (int)$costPrice : null]);
                $pdo->prepare('INSERT INTO stock_movements(product_id, quantity_delta, reason, reference, created_by) VALUES(?,?,?,?,?)')->execute([(int)$item['product_id'], -(int)$item['quantity'], 'SALE', $receipt, (int)$user['id']]);
            }
            $pdo->prepare('INSERT INTO sync_queue(entity, entity_id, action) VALUES(?,?,?)')->execute(['sale', $saleId, 'UPLOAD']);
            $pdo->prepare("UPDATE quotations SET status='CONVERTED', converted_sale_id=? WHERE id=?")->execute([$saleId, $quotationId]);
            db_commit();
        } catch (Throwable $e) {
            if (db_in_transaction()) {
                db_rollback();
            }
            throw $e;
        }
        audit($user['username'], 'CONVERT_QUOTATION', $quote['quote_no'] . ' -> ' . $receipt);
        json_response(['ok' => true, 'sale_id' => $saleId, 'receipt_no' => $receipt, 'receipt' => sale_receipt_payload($saleId)]);
    }

    if ($action === 'save_product') {
        require_role(['ADMIN','MANAGER']);
        $user = require_login();
        json_response(product_create($user, input_json()));
    }

    if ($action === 'update_product') {
        $user = require_role(['ADMIN','MANAGER']);
        json_response(product_update($user, input_json()));
    }

    if ($action === 'delete_product') {
        $user = require_role(['ADMIN','MANAGER']);
        try {
            $result = product_delete($user, input_json());
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'admin_product_detail') {
        require_role(['ADMIN']);
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            json_response(['error' => 'Choose a product to load'], 400);
        }
        $product = admin_product_detail($id);
        if (!$product) {
            json_response(['error' => 'Product not found'], 404);
        }
        json_response(['product' => $product]);
    }

    if ($action === 'admin_update_product') {
        $user = require_role(['ADMIN']);
        try {
            $result = admin_product_update($user, input_json());
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'admin_supplier_detail') {
        require_role(['ADMIN']);
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            json_response(['error' => 'Choose a supplier to load'], 400);
        }
        $supplier = admin_supplier_detail($id);
        if (!$supplier) {
            json_response(['error' => 'Supplier not found'], 404);
        }
        json_response(['supplier' => $supplier]);
    }

    if ($action === 'admin_update_supplier') {
        $user = require_role(['ADMIN']);
        try {
            $result = admin_supplier_update($user, input_json());
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'admin_customer_detail') {
        require_role(['ADMIN']);
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            json_response(['error' => 'Choose a customer to load'], 400);
        }
        $customer = admin_customer_detail($id);
        if (!$customer) {
            json_response(['error' => 'Customer not found'], 404);
        }
        json_response(['customer' => $customer]);
    }

    if ($action === 'admin_update_customer') {
        $user = require_role(['ADMIN']);
        try {
            $result = admin_customer_update($user, input_json());
        } catch (InvalidArgumentException $e) {
            json_response(['error' => $e->getMessage()], 400);
        }
        json_response($result);
    }

    if ($action === 'restock_product') {
        $user = require_role(['ADMIN','MANAGER']);
        $d = input_json();
        json_response(stock_restock($user, $d));
    }

    if ($action === 'stock_movements') {
        require_role(['ADMIN','MANAGER']);
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        json_response(['rows' => stock_recent_movements($limit)]);
    }

    if ($action === 'create_supplier') {
        require_role(['ADMIN','MANAGER']);
        $d = input_json();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') {
            json_response(['error' => 'Supplier name is required'], 400);
        }
        $stmt = db()->prepare('INSERT INTO suppliers(name, phone, email, kra_pin) VALUES(?,?,?,?)');
        $stmt->execute([$name, trim((string)($d['phone'] ?? '')), trim((string)($d['email'] ?? '')), trim((string)($d['kra_pin'] ?? ''))]);
        $supplierId = (int)db()->lastInsertId();
        audit($user['username'], 'CREATE_SUPPLIER', $name);
        json_response(['ok' => true, 'id' => $supplierId, 'name' => $name]);
    }

    if ($action === 'save_simple') {
        $table = $_GET['table'] ?? '';
        $d = input_json();
        $defs = [
            'customers' => ['ADMIN','MANAGER', ['name','phone','email','kra_pin']],
            'suppliers' => ['ADMIN','MANAGER', ['name','phone','email','kra_pin']],
            'employees' => ['ADMIN','MANAGER', ['name','phone','role','salary']],
            'branches' => ['ADMIN','MANAGER', ['name','location','phone']],
            'expenses' => ['ADMIN','MANAGER', ['title','category','amount','paid_by']],
            'cash_transactions' => ['ADMIN','MANAGER', ['type','category','description','amount','reference','created_by']],
        ];
        if (!isset($defs[$table])) {
            json_response(['error' => 'Unsupported save target'], 400);
        }
        $roles = array_slice($defs[$table], 0, -1);
        require_role($roles);
        $cols = end($defs[$table]);
        $values = array_map(fn($c) => $d[$c] ?? '', $cols);
        foreach (['salary', 'amount'] as $moneyColumn) {
            $position = array_search($moneyColumn, $cols, true);
            if ($position !== false) {
                $values[$position] = money_to_minor($values[$position]);
            }
        }
        if ($table === 'cash_transactions') {
            $values[array_search('created_by', $cols, true)] = $user['id'];
        }
        $sql = 'INSERT INTO ' . $table . '(' . implode(',', $cols) . ') VALUES(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        db()->prepare($sql)->execute($values);
        audit($user['username'], 'CREATE_' . strtoupper($table));
        json_response(['ok' => true]);
    }

    if ($action === 'create_user') {
        require_role(['ADMIN']);
        $d = input_json();
        if (strlen((string)($d['password'] ?? '')) < 10) {
            json_response(['error' => 'Password must be at least 10 characters'], 400);
        }
        db()->prepare('INSERT INTO users(username, full_name, password_hash, role, branch, must_change_password) VALUES(?,?,?,?,?,1)')
            ->execute([$d['username'], $d['full_name'], hash_password_local((string)$d['password']), $d['role'], $d['branch'] ?? 'Main']);
        audit($user['username'], 'CREATE_USER', $d['username']);
        json_response(['ok' => true]);
    }

    if ($action === 'set_user_active') {
        require_role(['ADMIN']);
        $d = input_json();
        $accountId = (int)($d['id'] ?? 0);
        $active = (int)($d['active'] ?? 0) === 1 ? 1 : 0;
        if ($accountId < 1) {
            json_response(['error' => 'A valid account is required'], 400);
        }
           if ($accountId === 1) {
               json_response(['error' => 'The main admin account cannot be deactivated'], 409);
           }
        if ($accountId === (int)$user['id'] && $active === 0) {
            json_response(['error' => 'You cannot deactivate your own account'], 409);
        }
        $stmt = db()->prepare('UPDATE users SET active=? WHERE id=?');
        $stmt->execute([$active, $accountId]);
        if ($stmt->rowCount() < 1) {
            json_response(['error' => 'Account not found'], 404);
        }
        audit($user['username'], $active ? 'ACTIVATE_USER' : 'DEACTIVATE_USER', (string)$accountId);
        json_response(['ok' => true, 'active' => $active]);
    }

    if ($action === 'delete_user') {
        require_role(['ADMIN']);
        $d = input_json();
        $accountId = (int)($d['id'] ?? 0);
        if ($accountId < 1) {
            json_response(['error' => 'A valid account is required'], 400);
        }
           if ($accountId === 1) {
               json_response(['error' => 'The main admin account cannot be deleted'], 409);
           }
        if ($accountId === (int)$user['id']) {
            json_response(['error' => 'You cannot delete your own account'], 409);
        }
        $stmt = db()->prepare('SELECT username, role FROM users WHERE id=?');
        $stmt->execute([$accountId]);
        $account = $stmt->fetch();
        if (!$account) {
            json_response(['error' => 'Account not found'], 404);
        }
        if ($account['role'] === 'ADMIN' && (int)db()->query("SELECT COUNT(*) FROM users WHERE role='ADMIN' AND active=1")->fetchColumn() <= 1) {
            json_response(['error' => 'At least one active admin account must remain'], 409);
        }
        db()->prepare('DELETE FROM users WHERE id=?')->execute([$accountId]);
        audit($user['username'], 'DELETE_USER', $account['username']);
        json_response(['ok' => true]);
    }

    if ($action === 'reset_user_password') {
        require_role(['ADMIN']);
        $d = input_json();
        $accountId = (int)($d['id'] ?? 0);
        if ($accountId < 1) {
            json_response(['error' => 'A valid account is required'], 400);
        }
        $stmt = db()->prepare('SELECT username, full_name FROM users WHERE id = ?');
        $stmt->execute([$accountId]);
        $account = $stmt->fetch();
        if (!$account) {
            json_response(['error' => 'Account not found'], 404);
        }
        $temporaryPassword = trim((string)($d['password'] ?? ''));
        if ($temporaryPassword === '') {
            $temporaryPassword = generate_temp_password();
        }
        if (strlen($temporaryPassword) < 10) {
            json_response(['error' => 'Temporary password must be at least 10 characters'], 400);
        }
        if ($temporaryPassword === 'admin123') {
            json_response(['error' => 'Choose a password other than the default'], 400);
        }
        db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 1, session_version = session_version + 1 WHERE id = ?')
            ->execute([hash_password_local($temporaryPassword), $accountId]);
        audit($user['username'], 'PASSWORD_RESET', $account['username']);
        json_response([
            'ok' => true,
            'username' => $account['username'],
            'full_name' => $account['full_name'],
            'temporary_password' => $temporaryPassword,
        ]);
    }

    if ($action === 'checkout') {
        $d = input_json();
        $cartInput = $d['cart'] ?? null;
        if (!is_array($cartInput) || $cartInput === [] || count($cartInput) > 200) {
            json_response(['error' => 'Cart must contain between 1 and 200 items'], 400);
        }
        $idempotencyKey = trim((string)($d['idempotency_key'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $idempotencyKey)) {
            json_response(['error' => 'A valid checkout idempotency key is required'], 400);
        }
        $paymentMethod = trim((string)($d['payment_method'] ?? ''));
        if (!in_array($paymentMethod, PAYMENT_METHODS, true)) {
            json_response(['error' => 'Select a supported payment method'], 400);
        }
        $cart = [];
        foreach ($cartInput as $item) {
            if (!is_array($item)) {
                json_response(['error' => 'Cart items are invalid'], 400);
            }
            $productId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT);
            if ($productId === false || $productId < 1 || $quantity === false || $quantity < 1 || $quantity > 10000) {
                json_response(['error' => 'Each cart item needs a valid product and quantity'], 400);
            }
            $cart[$productId] = ($cart[$productId] ?? 0) + $quantity;
            if ($cart[$productId] > 10000) {
                json_response(['error' => 'Cart quantity is too large'], 400);
            }
        }
        ksort($cart);
        $discountCents = money_to_minor($d['discount'] ?? 0);
        if ($discountCents < 0) {
            json_response(['error' => 'Discount cannot be negative'], 400);
        }
        $customerName = trim((string)($d['customer_name'] ?? 'Walk-in Customer'));
        $customerName = $customerName !== '' ? $customerName : 'Walk-in Customer';
        if (strlen($customerName) > 120) {
            json_response(['error' => 'Customer name is too long'], 400);
        }
        $customerId = ($d['customer_id'] ?? '') === '' || $d['customer_id'] === null
            ? null
            : filter_var($d['customer_id'], FILTER_VALIDATE_INT);
        if ($customerId !== null && ($customerId === false || $customerId < 1)) {
            json_response(['error' => 'Choose a valid customer'], 400);
        }
        if ($paymentMethod === 'Credit' && $customerId === null) {
            json_response(['error' => 'Credit sales require a saved customer'], 400);
        }
        $amountPaidInput = money_to_minor($d['amount_paid'] ?? 0);
        $requestHash = hash('sha256', json_encode([
            'cart' => $cart,
            'payment_method' => $paymentMethod,
            'discount' => $discountCents,
            'amount_paid' => $amountPaidInput,
            'customer_name' => $customerName,
            'customer_id' => $customerId,
        ], JSON_THROW_ON_ERROR));
        $pdo = db();
        db_begin_immediate();
        try {
            $existing = $pdo->prepare('SELECT request_hash, response_json FROM checkout_requests WHERE user_id = ? AND idempotency_key = ?');
            $existing->execute([(int)$user['id'], $idempotencyKey]);
            $previous = $existing->fetch();
            if ($previous) {
                if (!hash_equals((string)$previous['request_hash'], $requestHash)) {
                    db_rollback();
                    json_response(['error' => 'This checkout key was already used for different sale details'], 409);
                }
                $response = json_decode((string)$previous['response_json'], true);
                db_commit();
                if (!is_array($response)) {
                    throw new RuntimeException('Stored checkout response is invalid.');
                }
                if (isset($response['sale_id'])) {
                    $saleStatus = $pdo->prepare('SELECT status FROM sales WHERE id=?');
                    $saleStatus->execute([(int)$response['sale_id']]);
                    $currentStatus = $saleStatus->fetchColumn();
                    if ($currentStatus === 'COMPLETED') {
                        $response['payment_status'] = 'PAID';
                    } elseif ($currentStatus === 'VOID') {
                        $response['payment_status'] = 'VOID';
                    }
                }
                if (isset($response['sale_id'])) {
                    $replayReceipt = sale_receipt_payload((int)$response['sale_id']);
                    if ($replayReceipt !== null) {
                        $response['receipt'] = $replayReceipt;
                    }
                }
                $response['idempotent_replay'] = true;
                json_response($response);
            }

            $lines = [];
            $subtotalCents = 0;
            foreach ($cart as $productId => $quantity) {
                $stmt = $pdo->prepare('SELECT id, name, selling_price, buying_price, vat_rate FROM products WHERE id = ?');
                $stmt->execute([$productId]);
                $product = $stmt->fetch();
                if (!$product) {
                    db_rollback();
                    json_response(['error' => 'A product in the cart no longer exists'], 409);
                }
                $stock = $pdo->prepare('UPDATE products SET quantity = quantity - ? WHERE id = ? AND quantity >= ?');
                $stock->execute([$quantity, $productId, $quantity]);
                if ($stock->rowCount() !== 1) {
                    db_rollback();
                    json_response(['error' => 'Insufficient stock for ' . $product['name']], 409);
                }
                $unitCents = (int)$product['selling_price'];
                $lineCents = $unitCents * $quantity;
                $subtotalCents += $lineCents;
                $lines[] = ['product' => $product, 'quantity' => $quantity, 'unit_cents' => $unitCents, 'line_cents' => $lineCents];
            }
            if ($discountCents > $subtotalCents) {
                db_rollback();
                json_response(['error' => 'Discount cannot exceed the sale subtotal'], 400);
            }
            $rolePermissions = role_permissions_config();
            $discountLimit = (int)($rolePermissions[$user['role']]['discount_max_percent'] ?? 0);
            if ($discountCents * 100 > $subtotalCents * $discountLimit) {
                db_rollback();
                json_response(['error' => 'Discount exceeds the maximum allowed for your role'], 403);
            }

            $totalCents = $subtotalCents - $discountCents;
            $taxCents = 0;
            $allocatedDiscount = 0;
            foreach ($lines as $index => $line) {
                $lineDiscount = $index === count($lines) - 1
                    ? $discountCents - $allocatedDiscount
                    : intdiv($discountCents * $line['line_cents'], max(1, $subtotalCents));
                $allocatedDiscount += $lineDiscount;
                $rate = max(0.0, min(1.0, (float)$line['product']['vat_rate']));
                $taxCents += (int)round(($line['line_cents'] - $lineDiscount) * $rate / (1 + $rate), 0, PHP_ROUND_HALF_UP);
            }
            $effectiveVatRate = $totalCents > $taxCents ? $taxCents / ($totalCents - $taxCents) : 0.0;
            $amountPaidCents = 0;
            if ($paymentMethod === 'Cash') {
                $amountPaidCents = $amountPaidInput > 0 ? $amountPaidInput : $totalCents;
                if ($amountPaidCents < $totalCents) {
                    db_rollback();
                    json_response(['error' => 'Amount paid cannot be less than the sale total'], 400);
                }
            } elseif ($paymentMethod === 'Credit') {
                $amountPaidCents = max(0, min($amountPaidInput, $totalCents));
            } else {
                $amountPaidCents = $totalCents;
            }
            $changeCents = $paymentMethod === 'Cash' ? $amountPaidCents - $totalCents : 0;
            $creditCents = $paymentMethod === 'Credit' ? $totalCents - $amountPaidCents : 0;

            $customer = null;
            if ($customerId !== null) {
                $customerStmt = $pdo->prepare('SELECT id, name, balance FROM customers WHERE id = ?');
                $customerStmt->execute([$customerId]);
                $customer = $customerStmt->fetch();
                if (!$customer) {
                    db_rollback();
                    json_response(['error' => 'Customer not found'], 404);
                }
                $customerName = (string)$customer['name'];
            }

            $branchId = null;
            $branchStmt = $pdo->prepare('SELECT id FROM branches WHERE name = ?');
            $branchStmt->execute([(string)($user['branch'] ?? '')]);
            $foundBranch = $branchStmt->fetchColumn();
            if ($foundBranch !== false) {
                $branchId = (int)$foundBranch;
            }

            $receipt = receipt_no();

            require_once __DIR__ . '/api/VsculEtims.php';
            $vscu = new VsculEtims(KRA_PIN, VSCU_SERIAL, VSCU_VERIFICATION_KEY, VSCU_DEVICE_ID, ETIMS_SANDBOX);
            $etimsUniqueId = $vscu->generateEtimsUniqueId();
            $etimsTransactionId = $vscu->generateEtimsTransactionId();
            $etimsStatus = ETIMS_ENABLED ? 'PENDING' : 'EXEMPTED';
            $qrCodeData = $vscu->generateQRCode([
                'receipt_no' => $receipt,
                'created_at' => date('Y-m-d H:i:s'),
                'total' => money_minor_to_major($totalCents),
                'tax' => money_minor_to_major($taxCents),
            ]);

            $pdo->prepare('INSERT INTO sales(receipt_no, customer_id, customer_name, payment_method, subtotal, tax, discount, total, amount_paid, change_due, status, cashier_name, created_by, paid_at, vat_amount, vat_rate, etims_status, etims_unique_id, etims_transaction_id, kra_pin, invoice_type, etims_qr_code, branch_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$receipt, $customerId, $customerName, $paymentMethod, $subtotalCents, $taxCents, $discountCents, $totalCents, $amountPaidCents, $changeCents, 'COMPLETED', $user['full_name'] ?: $user['username'], $user['id'], date('Y-m-d H:i:s'), $taxCents, $effectiveVatRate, $etimsStatus, $etimsUniqueId, $etimsTransactionId, KRA_PIN, 'NORMAL', $qrCodeData, $branchId]);
            $saleId = (int)$pdo->lastInsertId();
            if ($creditCents > 0 && $customer !== null) {
                $pdo->prepare('UPDATE customers SET balance = balance + ? WHERE id = ?')
                    ->execute([$creditCents, $customerId]);
            }
            foreach ($lines as $line) {
                $product = $line['product'];
                $quantity = $line['quantity'];
                $pdo->prepare('INSERT INTO sale_items(sale_id, product_id, product_name, quantity, unit_price, total, cost_price) VALUES(?,?,?,?,?,?,?)')
                    ->execute([$saleId, (int)$product['id'], $product['name'], $quantity, $line['unit_cents'], $line['line_cents'], (int)$product['buying_price']]);
                $pdo->prepare('INSERT INTO stock_movements(product_id, quantity_delta, reason, reference, created_by) VALUES(?,?,?,?,?)')
                    ->execute([(int)$product['id'], -$quantity, 'SALE', $receipt, (int)$user['id']]);
            }
            $pdo->prepare('INSERT INTO sync_queue(entity, entity_id, action) VALUES(?,?,?)')->execute(['sale', $saleId, 'UPLOAD']);
            $response = [
                'ok' => true,
                'payment_status' => 'PAID',
                'sale_id' => $saleId,
                'receipt_no' => $receipt,
                'amount' => $totalCents,
            ];
            $pdo->prepare('INSERT INTO checkout_requests(user_id, idempotency_key, request_hash, response_json) VALUES(?,?,?,?)')
                ->execute([(int)$user['id'], $idempotencyKey, $requestHash, json_encode($response, JSON_THROW_ON_ERROR)]);
            db_commit();
        } catch (Throwable $e) {
            if (db_in_transaction()) {
                db_rollback();
            }
            throw $e;
        }
        audit($user['username'], 'CHECKOUT', $receipt);
        $response['receipt'] = sale_receipt_payload($saleId);
        json_response($response);
    }

    if ($action === 'void_sale') {
        $d = input_json();
        $actorRole = (string)$user['role'];
        if (in_array($actorRole, ['ADMIN', 'MANAGER'], true)) {
            if (!role_has_permission($actorRole, 'sale.void')) {
                json_response(['error' => 'You do not have permission for this action'], 403);
            }
        } elseif ($actorRole !== 'EMPLOYEE') {
            json_response(['error' => 'You do not have permission for this action'], 403);
        }
        $saleId = (int)($d['sale_id'] ?? 0);
        if ($saleId < 1) {
            json_response(['error' => 'A valid sale is required'], 400);
        }
        $saleCheck = db()->prepare('SELECT id, receipt_no, status, created_at FROM sales WHERE id=?');
        $saleCheck->execute([$saleId]);
        $salePreview = $saleCheck->fetch();
        if (!$salePreview) {
            json_response(['error' => 'Sale not found'], 404);
        }
        if ((string)$user['role'] === 'EMPLOYEE' && !security_sale_is_current_business_day($salePreview)) {
            json_response(['error' => 'Employees can only void sales from the current business day'], 403);
        }
        if ($salePreview['status'] !== 'COMPLETED') {
            json_response(['error' => 'Only completed sales can be voided'], 409);
        }
        // Every void requires an ADMIN or MANAGER username/password, even when
        // the signed-in user already has void permission.
        $supervisor = security_require_supervisor_credentials($d, 'void a sale');
        db_begin_immediate();
        try {
            $saleStmt = db()->prepare('SELECT receipt_no, status, created_at FROM sales WHERE id=?');
            $saleStmt->execute([$saleId]);
            $sale = $saleStmt->fetch();
            if (!$sale) {
                db_rollback();
                json_response(['error' => 'Sale not found'], 404);
            }
            if ((string)$user['role'] === 'EMPLOYEE' && !security_sale_is_current_business_day($sale)) {
                db_rollback();
                json_response(['error' => 'Employees can only void sales from the current business day'], 403);
            }
            if ($sale['status'] !== 'COMPLETED') {
                db_rollback();
                json_response(['error' => 'Only completed sales can be voided'], 409);
            }
            $items = db()->prepare('SELECT product_id, quantity FROM sale_items WHERE sale_id=?');
            $items->execute([$saleId]);
            $saleItems = $items->fetchAll();
            if (!$saleItems) {
                db_rollback();
                json_response(['error' => 'Sale has no items to return to stock'], 409);
            }
            db()->prepare("UPDATE sales SET status='VOID' WHERE id=? AND status='COMPLETED'")->execute([$saleId]);
            foreach ($saleItems as $item) {
                db()->prepare('UPDATE products SET quantity=quantity+? WHERE id=?')
                    ->execute([(int)$item['quantity'], (int)$item['product_id']]);
                db()->prepare('INSERT INTO stock_movements(product_id, quantity_delta, reason, reference, created_by) VALUES(?,?,?,?,?)')
                    ->execute([(int)$item['product_id'], (int)$item['quantity'], 'VOID_SALE', $sale['receipt_no'], (int)$user['id']]);
            }
            audit($user['username'], 'VOID_SALE', $sale['receipt_no'] . ' (supervisor: ' . $supervisor['username'] . ')');
            db_commit();
        } catch (Throwable $e) {
            if (db_in_transaction()) {
                db_rollback();
            }
            throw $e;
        }
        json_response(['ok' => true, 'receipt_no' => $sale['receipt_no'], 'supervisor' => $supervisor['username']]);
    }

    if ($action === 'receipt') {
        $d = input_json();
        $id = (int)($d['id'] ?? $_GET['id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM sales WHERE id = ?');
        $stmt->execute([$id]);
        $sale = $stmt->fetch();
        if ($sale) {
            if ((string)$user['role'] === 'EMPLOYEE') {
                if (!security_sale_is_current_business_day($sale)) {
                    json_response(['error' => 'Employees can only reprint receipts from the current business day'], 403);
                }
                $supervisor = security_require_supervisor_credentials($d, 'reprint a receipt');
                audit($user['username'], 'REPRINT_RECEIPT', $sale['receipt_no'] . ' (supervisor: ' . $supervisor['username'] . ')');
            } elseif (!security_user_can_access_sale($user, $sale)) {
                json_response(['error' => 'Sale not found'], 404);
            }
        }
        $items = [];
        if ($sale) {
            $i = db()->prepare('SELECT * FROM sale_items WHERE sale_id = ?');
            $i->execute([$id]);
            $items = $i->fetchAll();
        }
        
        // Generate QR code if not already present
        $qrCode = null;
        if ($sale && !$sale['etims_qr_code']) {
            require_once __DIR__ . '/api/VsculEtims.php';
            $vscu = new VsculEtims(KRA_PIN, VSCU_SERIAL, VSCU_VERIFICATION_KEY, VSCU_DEVICE_ID, ETIMS_SANDBOX);
            $qrSale = $sale;
            $qrSale['total'] = money_minor_to_major($sale['total']);
            $qrSale['tax'] = money_minor_to_major($sale['tax']);
            $qrCode = $vscu->generateQRCode($qrSale);
            // Update sale with QR code
            db()->prepare('UPDATE sales SET etims_qr_code = ? WHERE id = ?')->execute([$qrCode, $id]);
            $sale['etims_qr_code'] = $qrCode;
        }
        
        json_response(['sale' => $sale, 'items' => $items, 'company' => company_profile()]);
    }
    
    if ($action === 'generate_qr') {
        $qrUser = require_login();
        $id = (int)($_GET['sale_id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM sales WHERE id = ?');
        $stmt->execute([$id]);
        $sale = $stmt->fetch();
        if (!$sale) {
            json_response(['error' => 'Sale not found'], 404);
        }
        if (!security_user_can_access_sale($qrUser, $sale)) {
            json_response(['error' => 'Sale not found'], 404);
        }
        
        require_once __DIR__ . '/api/VsculEtims.php';
        $vscu = new VsculEtims(KRA_PIN, VSCU_SERIAL, VSCU_VERIFICATION_KEY, VSCU_DEVICE_ID, ETIMS_SANDBOX);
        
        $qrSale = $sale;
        $qrSale['total'] = money_minor_to_major($sale['total']);
        $qrSale['tax'] = money_minor_to_major($sale['tax']);
        $qrData = $vscu->generateQRCode($qrSale);
        
        // Generate QR code image using a free QR library or service
        // For now, we'll return the data and let frontend generate the QR
        $qrCodeUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . urlencode($qrData);
        
        // Update sale with QR code URL
        db()->prepare('UPDATE sales SET etims_qr_code = ?, etims_qr_url = ? WHERE id = ?')->execute([$qrData, $qrCodeUrl, $id]);
        
        json_response(['ok' => true, 'qr_data' => $qrData, 'qr_url' => $qrCodeUrl]);
    }

    if ($action === 'hold_sale') {
        $d = input_json();
        $holdNo = 'HOLD-' . date('Ymd-His');
        db()->prepare('INSERT INTO held_sales(hold_no, customer_name, cart_json, created_by) VALUES(?,?,?,?)')
            ->execute([$holdNo, $d['customer_name'] ?? '', json_encode($d['cart'] ?? []), $user['id']]);
        json_response(['ok' => true, 'hold_no' => $holdNo]);
    }

    if ($action === 'resume_hold') {
        $d = input_json();
        $id = (int)($d['id'] ?? 0);
        $stmt = db()->prepare('SELECT id, hold_no, customer_name, cart_json FROM held_sales WHERE id = ?');
        $stmt->execute([$id]);
        $held = $stmt->fetch();
        if (!$held) {
            json_response(['error' => 'Held sale not found'], 404);
        }
        $cart = json_decode($held['cart_json'], true);
        if (!is_array($cart) || !$cart) {
            json_response(['error' => 'Held sale has no items'], 400);
        }
        db()->prepare('DELETE FROM held_sales WHERE id = ?')->execute([$id]);
        json_response(['ok' => true, 'hold_no' => $held['hold_no'], 'customer_name' => $held['customer_name'], 'cart' => $cart]);
    }

    if ($action === 'backup') {
        require_role(['ADMIN','MANAGER']);
        $file = create_backup('manual');
        settings_set('backup_last_at', gmdate('c'));
        audit($user['username'], 'BACKUP', basename($file));
        json_response(['ok' => true, 'file' => basename($file)]);
    }

    if ($action === 'backup_list') {
        require_role(['ADMIN','MANAGER']);
        json_response([
            'backups' => backup_list(),
            'auto_enabled' => (string)(settings_get('backup_auto_enabled', '1') ?? '1') === '1',
            'keep' => (int)(settings_get('backup_keep', '30') ?? 30),
        ]);
    }

    if ($action === 'save_settings') {
        require_role(['ADMIN']);
        $d = input_json();
        $allowed = ['backup_auto_enabled', 'backup_keep'];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $d)) {
                $value = (string)$d[$key];
                if ($key === 'backup_auto_enabled') {
                    $value = in_array($value, ['1', 'true', 'on'], true) ? '1' : '0';
                }
                if ($key === 'backup_keep') {
                    $value = (string)max(1, min(365, (int)$value));
                }
                settings_set($key, $value);
            }
        }
        audit($user['username'], 'SAVE_SETTINGS', implode(',', $allowed));
        json_response(['ok' => true]);
    }

    if ($action === 'upload_image') {
        $user = require_role(['ADMIN','MANAGER']);
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            json_response(['error' => 'Choose an image file to upload'], 400);
        }
        $result = image_upload_store(
            $_FILES['file'],
            (string)($_POST['folder'] ?? 'general'),
            $user
        );
        json_response($result);
    }

    if ($action === 'save_setup') {
        require_role(['ADMIN']);
        $d = input_json();
        $name = trim((string)($d['company_name'] ?? ''));
        if ($name === '') {
            json_response(['error' => 'Company name is required'], 400);
        }
        if (strlen($name) > 120) {
            json_response(['error' => 'Company name is too long'], 400);
        }
        $email = trim((string)($d['company_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            json_response(['error' => 'Company email is not valid'], 400);
        }
        $logoPath = trim((string)($d['logo_path'] ?? LOGO_WEB_PATH));
        if (str_contains($logoPath, '..') || !preg_match('#^(?:assets|uploads)/[A-Za-z0-9._/-]+$#', $logoPath)) {
            json_response(['error' => 'Logo path must point inside the assets or uploads folder'], 400);
        }
        $brandColor = trim((string)($d['brand_color'] ?? '#a70437'));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $brandColor)) {
            json_response(['error' => 'Brand colour must be a six-digit hex value like #a70437'], 400);
        }
        $settings = [
            'company_name' => $name,
            'company_email' => $email,
            'company_location' => trim((string)($d['company_location'] ?? '')),
            'company_phone' => trim((string)($d['company_phone'] ?? '')),
            'company_tagline' => mb_substr(trim((string)($d['company_tagline'] ?? '')), 0, 160),
            'receipt_footer' => mb_substr(trim((string)($d['receipt_footer'] ?? '')), 0, 240),
            'brand_color' => strtolower($brandColor),
            'logo_path' => $logoPath,
        ];
        foreach ($settings as $key => $value) {
            settings_set($key, $value);
        }

        $branchName = trim((string)($d['branch_name'] ?? ''));
        if ($branchName !== '') {
            $branchLocation = trim((string)($d['branch_location'] ?? $settings['company_location']));
            $branchPhone = trim((string)($d['branch_phone'] ?? $settings['company_phone']));
            $branch = db()->query('SELECT id FROM branches ORDER BY id LIMIT 1')->fetch();
            try {
                if ($branch) {
                    db()->prepare('UPDATE branches SET name = ?, location = ?, phone = ? WHERE id = ?')
                        ->execute([$branchName, $branchLocation, $branchPhone, (int)$branch['id']]);
                } else {
                    db()->prepare('INSERT INTO branches(name, location, phone) VALUES(?,?,?)')
                        ->execute([$branchName, $branchLocation, $branchPhone]);
                }
            } catch (Throwable $e) {
                json_response(['error' => 'That branch name is already in use'], 409);
            }
        }

        $licenseKey = trim((string)($d['license_key'] ?? ''));
        if ($licenseKey !== '') {
            try {
                license_activate($licenseKey);
            } catch (InvalidArgumentException $e) {
                json_response(['error' => $e->getMessage()], 400);
            }
        }

        settings_set('setup_completed', '1');
        audit($user['username'], 'SAVE_SETUP', $name);
        json_response([
            'ok' => true,
            'company' => company_profile(),
            'license' => license_status(),
            'setup_completed' => true,
        ]);
    }

    if ($action === 'import_template') {
        require_role(['ADMIN', 'MANAGER']);
        json_response(csv_import_template((string)($_GET['type'] ?? '')));
    }

    if ($action === 'import_preview') {
        require_role(['ADMIN', 'MANAGER']);
        $d = input_json();
        $result = csv_import_validate((string)($d['type'] ?? ''), (string)($d['csv'] ?? ''), (string)($d['mode'] ?? 'skip'));
        unset($result['records']);
        $result['row_count'] = $result['total'];
        unset($result['total']);
        json_response($result);
    }

    if ($action === 'import_commit') {
        require_role(['ADMIN', 'MANAGER']);
        $d = input_json();
        json_response(csv_import_commit(
            (string)($d['type'] ?? ''),
            (string)($d['csv'] ?? ''),
            (string)($d['mode'] ?? 'skip'),
            $user['username']
        ));
    }

    if ($action === 'backup_download') {
        require_role(['ADMIN','MANAGER']);
        $path = backup_path_for((string)($_GET['file'] ?? ''));
        audit($user['username'], 'BACKUP_DOWNLOAD', basename($path));
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
        exit;
    }

    if ($action === 'backup_delete') {
        require_role(['ADMIN']);
        $d = input_json();
        $path = backup_path_for((string)($d['file'] ?? ''));
        unlink($path);
        audit($user['username'], 'BACKUP_DELETE', basename($path));
        json_response(['ok' => true]);
    }

    if ($action === 'backup_restore') {
        require_role(['ADMIN']);
        $d = input_json();
        $confirmText = strtoupper(trim((string)($d['confirm'] ?? '')));
        if ($confirmText !== 'RESTORE') {
            json_response(['error' => 'Type RESTORE to confirm this action'], 400);
        }
        $currentPassword = trim((string)($d['password'] ?? ''));
        if ($currentPassword === '') {
            json_response(['error' => 'Enter your current password to restore a backup'], 400);
        }
        $currentUser = db()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $currentUser->execute([(int)$user['id']]);
        $currentRow = $currentUser->fetch();
        if (!$currentRow || !verify_password_local($currentPassword, (string)$currentRow['password_hash'])) {
            json_response(['error' => 'Current password is incorrect'], 400);
        }
        unset($currentUser, $currentRow);
        gc_collect_cycles();
        $name = (string)($d['file'] ?? '');
        $safety = backup_restore($name, $user);
        audit($user['username'], 'BACKUP_RESTORE', basename($name));
        json_response(['ok' => true, 'safety_backup' => basename($safety)]);
    }

    if ($action === 'retry_sync') {
        require_role(['ADMIN','MANAGER']);
        db()->exec("UPDATE sync_queue SET retry_count = retry_count + 1, error_message = 'Waiting for real API credentials', status = 'PENDING' WHERE status != 'SYNCED'");
        json_response(['ok' => true]);
    }

    json_response(['error' => 'Unknown action'], 404);
} catch (Throwable $e) {
    app_log('API error [' . $action . ']: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    try {
        if (db_in_transaction()) {
            db_rollback();
        }
    } catch (Throwable $rollbackError) {
        app_log('Rollback failed: ' . $rollbackError->getMessage());
    }
    $isValidationError = $e instanceof InvalidArgumentException;
    // PDOException extends RuntimeException, but its messages can contain SQL,
    // file paths and column names. Only application-level messages are safe.
    $isSafeMessage = $isValidationError || ($e instanceof RuntimeException && !$e instanceof PDOException);
    json_response([
        'error' => $isSafeMessage ? $e->getMessage() : 'An unexpected error occurred. Check the application log.',
        'code' => $isValidationError ? 'VALIDATION_ERROR' : 'SERVER_ERROR',
    ], $isValidationError ? 400 : 500);
}
