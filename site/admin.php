<?php
/**
 * Owner dashboard for the marketing site: orders, manual payment confirmation
 * and review moderation. Protected by ADMIN_TOKEN (site/.env).
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

site_session();
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

$config = site_config();
$expected = (string)$config['admin_token'];
$tokenConfigured = site_admin_token_is_configured($expected);
$provided = (string)($_POST['token'] ?? '');
$tokenSessionHash = hash('sha256', $expected);
$authorised = $tokenConfigured
    && isset($_SESSION['site_admin_token_hash'])
    && hash_equals($tokenSessionHash, (string)$_SESSION['site_admin_token_hash']);

if (!$authorised && $tokenConfigured && $provided !== '' && hash_equals($expected, $provided)) {
    session_regenerate_id(true);
    $_SESSION['site_admin_token_hash'] = $tokenSessionHash;
    header('Location: admin.php', true, 303);
    exit;
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

$db = site_db();
if ($authorised && isset($_GET['ajax']) && $_GET['ajax'] === 'key_statuses') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $snapshot = license_keys_live_snapshot();
    echo json_encode(['ok' => true, 'fingerprint' => $snapshot['fingerprint']], JSON_UNESCAPED_SLASHES);
    exit;
}
$notice = '';
if (!empty($_SESSION['site_admin_flash']) && is_string($_SESSION['site_admin_flash'])) {
    $notice = $_SESSION['site_admin_flash'];
    unset($_SESSION['site_admin_flash']);
}

if ($authorised && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_valid((string)($_POST['csrf'] ?? ''))) {
        $notice = 'Session expired — please try again.';
    } else {
        $action = (string)($_POST['do'] ?? '');
        $id = (int)($_POST['id'] ?? 0);

        if ($action === 'review_approve') {
            $db->prepare("UPDATE reviews SET status = 'approved' WHERE id = ?")->execute([$id]);
            $notice = 'Review approved.';
        } elseif ($action === 'review_reject') {
            $db->prepare("UPDATE reviews SET status = 'rejected' WHERE id = ?")->execute([$id]);
            $notice = 'Review rejected.';
        } elseif ($action === 'review_delete') {
            $db->prepare('DELETE FROM reviews WHERE id = ?')->execute([$id]);
            $notice = 'Review deleted.';
        } elseif ($action === 'order_paid') {
            $order = order_find((string)($_POST['ref'] ?? ''));
            if ($order) {
                order_mark_paid($order);
                $notice = 'Order ' . $order['reference'] . ' marked paid and licence issued.';
            }
        } elseif ($action === 'order_failed') {
            order_set_status((string)($_POST['ref'] ?? ''), 'failed', 'Marked failed in admin.');
            $notice = 'Order marked failed.';
        } elseif ($action === 'order_resend') {
            $order = order_find((string)($_POST['ref'] ?? ''));
            if ($order && $order['status'] === 'paid') {
                send_order_email($order);
                $notice = 'Licence email re-sent to ' . $order['email'] . (site_config('mail')['enabled'] ? '' : ' (email is disabled in config, so nothing was actually sent).');
            }
        } elseif ($action === 'key_generate') {
            try {
                $planId = (string)($_POST['plan'] ?? '');
                $created = license_keys_generate($planId, (int)($_POST['quantity'] ?? 1), [
                    'customer_name' => (string)($_POST['customer_name'] ?? ''),
                    'business_name' => (string)($_POST['business_name'] ?? ''),
                    'email'         => (string)($_POST['email'] ?? ''),
                    'notes'         => (string)($_POST['notes'] ?? ''),
                ]);
                $plan = plan_by_id($planId);
                $count = count($created);
                $notice = $count . ' licence key' . ($count === 1 ? '' : 's') . ' generated for ' . ($plan['name'] ?? $planId) . '.';
            } catch (Throwable $e) {
                $notice = 'Could not generate keys: ' . $e->getMessage();
            }
        } elseif ($action === 'key_activate' || $action === 'key_revoke' || $action === 'key_restore') {
            $target = ['key_activate' => 'active', 'key_revoke' => 'revoked', 'key_restore' => 'restore'][$action];
            try {
                $row = license_key_set_status($id, $target);
                $notice = $row ? 'Licence key marked ' . $row['status'] . '.' : 'Licence key not found.';
            } catch (Throwable $e) {
                $notice = 'Could not update licence key: ' . $e->getMessage();
            }
        } elseif ($action === 'key_delete') {
            $notice = license_key_delete($id) ? 'Licence key deleted.' : 'Licence key not found.';
        }
    }
    // Post/Redirect/Get: reloading or auto-refreshing the dashboard must never
    // re-submit a form (for example generating another key by accident).
    if ($notice !== '') {
        $_SESSION['site_admin_flash'] = $notice;
    }
    header('Location: admin.php', true, 303);
    exit;
}

// CSV exports
if ($authorised && isset($_GET['export'])) {
    $kind = (string)$_GET['export'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dukani-site-' . $kind . '-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    if ($kind === 'orders') {
        fputcsv($out, ['reference', 'created_at', 'paid_at', 'status', 'plan', 'amount_kes', 'currency', 'customer', 'business', 'email', 'phone', 'location', 'gateway', 'license_key']);
        foreach ($db->query('SELECT * FROM orders ORDER BY id DESC') as $row) {
            fputcsv($out, [
                $row['reference'], $row['created_at'], $row['paid_at'], $row['status'], $row['plan_name'],
                number_format((int)$row['amount'] / 100, 2, '.', ''), $row['currency'], $row['customer_name'],
                $row['business_name'], $row['email'], $row['phone'], $row['location'], $row['gateway'], $row['license_key'],
            ]);
        }
    } elseif ($kind === 'keys') {
        fputcsv($out, ['license_key', 'plan_id', 'plan_name', 'status', 'customer', 'business', 'email', 'order_ref', 'notes', 'created_at', 'assigned_at', 'activated_at', 'revoked_at', 'updated_at']);
        $exportKeys = license_keys_list(
            5000,
            (string)($_GET['status'] ?? ''),
            (string)($_GET['plan'] ?? ''),
            (string)($_GET['q'] ?? '')
        );
        foreach ($exportKeys as $row) {
            fputcsv($out, [
                $row['key_value'], $row['plan_id'], $row['plan_name'], $row['status'], $row['customer_name'],
                $row['business_name'], $row['email'], $row['order_ref'], $row['notes'], $row['created_at'],
                $row['assigned_at'], $row['activated_at'], $row['revoked_at'], $row['updated_at'],
            ]);
        }
    } else {
        fputcsv($out, ['id', 'created_at', 'status', 'rating', 'name', 'business', 'role', 'message']);
        foreach ($db->query('SELECT * FROM reviews ORDER BY id DESC') as $row) {
            fputcsv($out, [$row['id'], $row['created_at'], $row['status'], $row['rating'], $row['name'], $row['business'], $row['role'], $row['message']]);
        }
    }
    fclose($out);
    exit;
}

$keySearch = $authorised ? trim((string)($_GET['key'] ?? '')) : '';
$licenseCheck = $keySearch !== '' ? license_key_find($keySearch) : null;
$keyStatus = $authorised ? (string)($_GET['status'] ?? '') : '';
$keyPlan = $authorised ? (string)($_GET['plan'] ?? '') : '';
$keyQuery = $authorised ? trim((string)($_GET['q'] ?? '')) : '';
$licenseKeys = $authorised ? license_keys_list(200, $keyStatus, $keyPlan, $keyQuery) : [];
$licenseStats = $authorised ? license_keys_stats() : ['total' => 0, 'unused' => 0, 'issued' => 0, 'active' => 0, 'revoked' => 0, 'expired' => 0];
$keyLiveFingerprint = $authorised ? license_keys_live_snapshot()['fingerprint'] : '';
$keyExportUrl = 'admin.php?' . http_build_query([
    'export' => 'keys',
    'status' => $keyStatus,
    'plan'   => $keyPlan,
    'q'      => $keyQuery,
]);

$orders = $authorised ? $db->query('SELECT * FROM orders ORDER BY id DESC LIMIT 200')->fetchAll() : [];
$reviews = $authorised ? $db->query('SELECT * FROM reviews ORDER BY id DESC LIMIT 200')->fetchAll() : [];
$paidRevenue = $authorised ? (int)$db->query("SELECT COALESCE(SUM(amount), 0) FROM orders WHERE status = 'paid'")->fetchColumn() : 0;
$paidCount = $authorised ? (int)$db->query("SELECT COUNT(*) FROM orders WHERE status = 'paid'")->fetchColumn() : 0;
$pendingCount = $authorised ? (int)$db->query("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn() : 0;
$reviewQueue = $authorised ? (int)$db->query("SELECT COUNT(*) FROM reviews WHERE status = 'pending'")->fetchColumn() : 0;

$warnings = [];
$mode = (string)$config['payment']['mode'];
if ($mode === 'demo') {
    $warnings[] = 'Payment mode is <strong>demo</strong> — every checkout is marked paid for free. Set PAYMENT_MODE in site/.env before going live. On a live domain demo checkout is blocked unless ALLOW_DEMO=true.';
}
if (site_config('secret') === 'dev-secret-change-me') {
    $warnings[] = 'SITE_SECRET is still the default. Set a long random value in site/.env.';
}
if (!is_file((string)$config['download_file'])) {
    $warnings[] = 'Installer not found at <code>' . h((string)$config['download_file']) . '</code>. Paid buyers will get a "being re-uploaded" message.';
}
function status_pill(string $status): string
{
    $map = [
        'paid' => 'ok', 'pending' => 'warn', 'failed' => 'bad', 'cancelled' => 'muted',
        'approved' => 'ok', 'rejected' => 'bad',
        'unused' => 'muted', 'issued' => 'warn', 'active' => 'ok', 'revoked' => 'bad', 'expired' => 'bad',
    ];
    return '<span class="pill ' . ($map[$status] ?? 'muted') . '">' . h($status) . '</span>';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Site admin · <?= h($config['product']) ?></title>
<link rel="stylesheet" href="assets/site.css?v=<?= h($config['app_version']) ?>">
</head>
<body class="admin-body">
<header class="admin-header">
    <div class="shell admin-header-inner">
        <a class="brand" href="index.php">
            <span class="brand-mark"><img src="assets/img/logo.png" alt="" width="34" height="34"></span>
            <span class="brand-text">DUKANI<em>POS</em></span>
        </a>
        <span class="admin-tag">Site admin</span>
        <?php if ($authorised): ?>
            <div class="admin-header-actions">
                <a href="admin.php?export=orders" class="btn btn-sm btn-outline">Orders CSV</a>
                <a href="admin.php?logout=1" class="btn btn-sm btn-ghost">Sign out</a>
            </div>
        <?php endif; ?>
    </div>
</header>

<main class="shell admin-main">
<?php if (!$authorised): ?>
    <section class="admin-login">
        <h1>Site admin</h1>
        <?php if (!$tokenConfigured): ?>
            <p class="form-error">The dashboard is locked. Set <code>ADMIN_TOKEN</code> in <code>site/.env</code> to a random value at least 32 characters long.</p>
        <?php else: ?>
            <p>Enter the admin token from <code>site/.env</code> to manage orders and reviews.</p>
        <?php endif; ?>
        <form method="post" action="admin.php">
            <label>Admin token<input type="password" name="token" autocomplete="current-password" required<?= $tokenConfigured ? '' : ' disabled' ?>></label>
            <button class="btn btn-primary" type="submit">Open dashboard</button>
        </form>
        <?php if ($tokenConfigured && $provided !== ''): ?><p class="form-error">That token was not accepted.</p><?php endif; ?>
    </section>
<?php else: ?>
    <?php if ($notice): ?><div class="admin-notice"><?= h($notice) ?></div><?php endif; ?>

    <?php foreach ($warnings as $warning): ?>
        <div class="admin-warning"><?= icon('shield', 'ico xs') ?> <span><?= $warning ?></span></div>
    <?php endforeach; ?>

    <div class="admin-kpis">
        <div class="admin-kpi"><span>Paid revenue</span><strong><?= h(money_kes($paidRevenue)) ?></strong></div>
        <div class="admin-kpi"><span>Paid orders</span><strong><?= $paidCount ?></strong></div>
        <div class="admin-kpi"><span>Awaiting payment</span><strong><?= $pendingCount ?></strong></div>
        <div class="admin-kpi"><span>Reviews to check</span><strong><?= $reviewQueue ?></strong></div>
    </div>

    <section class="admin-panel">
        <div class="admin-panel-head">
            <h2>Licence keys</h2>
            <div class="panel-actions">
                <span><?= (int)$licenseStats['total'] ?> total - <?= (int)$licenseStats['unused'] ?> unused - <?= (int)$licenseStats['issued'] ?> issued - <?= (int)$licenseStats['active'] ?> active - <?= (int)$licenseStats['revoked'] ?> revoked</span>
                <a href="<?= h($keyExportUrl) ?>" class="btn btn-sm btn-outline">Download CSV</a>
            </div>
        </div>

        <div class="admin-key-tools">
            <form method="post" class="admin-key-form">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="key_generate">
                <h3>Generate keys</h3>
                <p class="muted" style="margin:0 0 12px;font-size:.8rem">Keys are Ed25519-signed for offline activation in Dukani POS. Status switches to active automatically when the app checks in.</p>
                <div class="admin-key-fields">
                    <label>Tier
                        <select name="plan" required>
                            <?php foreach ($config['plans'] as $plan): ?>
                                <option value="<?= h($plan['id']) ?>"><?= h($plan['name']) ?> (<?= h($plan['code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Quantity
                        <input type="number" name="quantity" min="1" max="50" value="1" required>
                    </label>
                    <label>Customer (optional)
                        <input type="text" name="customer_name" maxlength="120">
                    </label>
                    <label>Business (optional)
                        <input type="text" name="business_name" maxlength="120">
                    </label>
                    <label>Email (optional)
                        <input type="email" name="email" maxlength="160">
                    </label>
                    <label>Note (optional)
                        <input type="text" name="notes" maxlength="500">
                    </label>
                </div>
                <button class="btn btn-primary btn-sm" type="submit">Generate keys</button>
            </form>

            <form method="get" class="admin-key-check">
                <h3>Check key status</h3>
                <label>Paste full licence key
                    <input type="text" name="key" value="<?= h($keySearch) ?>" placeholder="DKP-BIZ-XXXXXX-XXXXXX-XXXXXX-XXXXXX.<signature>" autocomplete="off">
                </label>
                <div class="admin-key-check-actions">
                    <button class="btn btn-sm btn-outline" type="submit">Check status</button>
                    <?php if ($keySearch !== ''): ?>
                        <a class="btn btn-sm btn-outline" href="admin.php">Clear</a>
                    <?php endif; ?>
                </div>
                <?php if ($keySearch !== ''): ?>
                    <?php if ($licenseCheck): ?>
                        <div class="key-check-result">
                            <div><span class="muted">Key</span><code class="key-code"><?= h($licenseCheck['key_value']) ?></code></div>
                            <div><span class="muted">Status</span><?= status_pill((string)$licenseCheck['status']) ?></div>
                            <div><span class="muted">Tier</span><?= h($licenseCheck['plan_name']) ?> (<?= h($licenseCheck['plan_id']) ?>)</div>
                            <div><span class="muted">Customer</span><?= h($licenseCheck['customer_name'] ?: '-') ?><?= $licenseCheck['business_name'] ? ' - ' . h($licenseCheck['business_name']) : '' ?></div>
                            <div><span class="muted">Email</span><?= h($licenseCheck['email'] ?: '-') ?></div>
                            <div><span class="muted">Order</span><?= h($licenseCheck['order_ref'] ?: '-') ?></div>
                            <div><span class="muted">Created</span><?= h(date('d M Y H:i', strtotime((string)$licenseCheck['created_at']) ?: time())) ?></div>
                            <div><span class="muted">Assigned</span><?= h($licenseCheck['assigned_at'] ? date('d M Y H:i', strtotime((string)$licenseCheck['assigned_at']) ?: time()) : '-') ?></div>
                            <div><span class="muted">Activated</span><?= h($licenseCheck['activated_at'] ? date('d M Y H:i', strtotime((string)$licenseCheck['activated_at']) ?: time()) : '-') ?></div>
                            <div><span class="muted">Revoked</span><?= h($licenseCheck['revoked_at'] ? date('d M Y H:i', strtotime((string)$licenseCheck['revoked_at']) ?: time()) : '-') ?></div>
                            <?php if ($licenseCheck['notes'] !== ''): ?><div><span class="muted">Note</span><?= h($licenseCheck['notes']) ?></div><?php endif; ?>
                        </div>
                    <?php else: ?>
                        <p class="form-error">No licence key matches that value.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </form>
        </div>

        <form method="get" class="admin-key-filters">
            <input type="text" name="q" value="<?= h($keyQuery) ?>" placeholder="Search key, customer, email, order or note">
            <select name="status">
                <option value="">All statuses</option>
                <?php foreach (['unused' => 'Unused', 'issued' => 'Issued', 'active' => 'Active', 'revoked' => 'Revoked', 'expired' => 'Expired'] as $value => $label): ?>
                    <option value="<?= h($value) ?>"<?= $keyStatus === $value ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="plan">
                <option value="">All tiers</option>
                <?php foreach ($config['plans'] as $plan): ?>
                    <option value="<?= h($plan['id']) ?>"<?= $keyPlan === $plan['id'] ? ' selected' : '' ?>><?= h($plan['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-outline" type="submit">Filter</button>
            <a class="btn btn-sm btn-outline" href="admin.php">Reset</a>
        </form>

        <div class="table-scroll">
            <table class="admin-table admin-key-table">
                <thead>
                    <tr><th>Licence key</th><th>Tier</th><th>Status</th><th>Customer / order</th><th>Created</th><th></th></tr>
                </thead>
                <tbody>
                <?php if (!$licenseKeys): ?>
                    <tr><td colspan="6" class="empty-row">No licence keys match. Generate keys above or adjust the filters.</td></tr>
                <?php endif; ?>
                <?php foreach ($licenseKeys as $item): ?>
                    <tr>
                        <td>
                            <code class="key-code"><?= h($item['key_value']) ?></code><br>
                            <button type="button" class="tiny-btn" data-copy-key="<?= h($item['key_value']) ?>">Copy</button>
                        </td>
                        <td><?= h($item['plan_name']) ?><br><span class="muted"><?= h($item['plan_id']) ?></span></td>
                        <td><?= status_pill((string)$item['status']) ?></td>
                        <td>
                            <strong><?= h($item['customer_name'] ?: '-') ?></strong>
                            <?php if ($item['business_name'] !== ''): ?><br><span class="muted"><?= h($item['business_name']) ?></span><?php endif; ?>
                            <?php if ($item['email'] !== ''): ?><br><a href="mailto:<?= h($item['email']) ?>"><?= h($item['email']) ?></a><?php endif; ?>
                            <?php if ($item['order_ref'] !== ''): ?><br><span class="muted">Order <?= h($item['order_ref']) ?></span><?php endif; ?>
                            <?php if ($item['notes'] !== ''): ?><br><span class="muted"><?= h($item['notes']) ?></span><?php endif; ?>
                        </td>
                        <td class="muted"><?= h(date('d M Y H:i', strtotime((string)$item['created_at']) ?: time())) ?></td>
                        <td class="row-actions">
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                <?php if ($item['status'] !== 'active' && $item['status'] !== 'revoked'): ?>
                                    <button class="tiny-btn ok" name="do" value="key_activate">Mark active</button>
                                <?php endif; ?>
                                <?php if ($item['status'] === 'revoked'): ?>
                                    <button class="tiny-btn ok" name="do" value="key_restore">Restore</button>
                                <?php else: ?>
                                    <button class="tiny-btn bad" name="do" value="key_revoke" onclick="return confirm('Revoke this licence key?')">Revoke</button>
                                <?php endif; ?>
                                <button class="tiny-btn bad" name="do" value="key_delete" onclick="return confirm('Delete this licence key permanently?')">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-panel">
        <div class="admin-panel-head">
            <h2>Orders</h2>
            <span><?= count($orders) ?> shown · newest first</span>
        </div>
        <div class="table-scroll">
            <table class="admin-table">
                <thead>
                    <tr><th>Reference</th><th>Buyer</th><th>Plan</th><th>Amount</th><th>Gateway</th><th>Status</th><th>Licence</th><th>Created</th><th></th></tr>
                </thead>
                <tbody>
                <?php if (!$orders): ?>
                    <tr><td colspan="9" class="empty-row">No orders yet. Share the site and the first one will land here.</td></tr>
                <?php endif; ?>
                <?php foreach ($orders as $order): ?>
                    <tr>
                        <td><code><?= h($order['reference']) ?></code></td>
                        <td>
                            <strong><?= h($order['customer_name']) ?></strong><br>
                            <span class="muted"><?= h($order['business_name'] ?: '—') ?></span><br>
                            <a href="mailto:<?= h($order['email']) ?>"><?= h($order['email']) ?></a><br>
                            <span class="muted"><?= h($order['phone']) ?></span>
                        </td>
                        <td><?= h($order['plan_name']) ?><br><span class="muted"><?= h($order['location']) ?></span></td>
                        <td><?= h(money_kes((int)$order['amount'])) ?></td>
                        <td><?= h($order['gateway']) ?></td>
                        <td><?= status_pill((string)$order['status']) ?></td>
                        <td><code><?= h($order['license_key'] ?: '—') ?></code></td>
                        <td class="muted"><?= h(date('d M Y H:i', strtotime((string)$order['created_at']) ?: time())) ?></td>
                        <td class="row-actions">
                            <form method="post"><?= csrf_field() ?>
                                <input type="hidden" name="ref" value="<?= h($order['reference']) ?>">
                                <?php if ($order['status'] !== 'paid'): ?>
                                    <button class="tiny-btn ok" name="do" value="order_paid" onclick="return confirm('Confirm this payment was received and issue the licence?')">Mark paid</button>
                                <?php else: ?>
                                    <button class="tiny-btn" name="do" value="order_resend">Resend email</button>
                                <?php endif; ?>
                                <?php if ($order['status'] === 'pending'): ?>
                                    <button class="tiny-btn bad" name="do" value="order_failed">Fail</button>
                                <?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="admin-panel">
        <div class="admin-panel-head">
            <h2>Reviews</h2>
            <div class="panel-actions"><a href="admin.php?export=reviews" class="btn btn-sm btn-outline">Download CSV</a></div>
        </div>
        <div class="review-queue">
            <?php if (!$reviews): ?>
                <p class="empty-row">No reviews yet.</p>
            <?php endif; ?>
            <?php foreach ($reviews as $review): ?>
                <article class="review-item">
                    <header>
                        <div>
                            <strong><?= h($review['name']) ?></strong>
                            <span class="muted"><?= h(trim(($review['role'] ?: 'Customer') . ' · ' . ($review['business'] ?: '—'), ' ·')) ?></span>
                        </div>
                        <div class="review-item-meta">
                            <span class="stars"><?php for ($i = 1; $i <= 5; $i++): ?><span class="star<?= $i <= (int)$review['rating'] ? ' on' : '' ?>"><?= icon('star', 'ico sm') ?></span><?php endfor; ?></span>
                            <?= status_pill((string)$review['status']) ?>
                        </div>
                    </header>
                    <p><?= nl2br(h($review['message'])) ?></p>
                    <footer>
                        <span class="muted"><?= h(date('d M Y H:i', strtotime((string)$review['created_at']) ?: time())) ?></span>
                        <form method="post" class="inline-form"><?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$review['id'] ?>">
                            <?php if ($review['status'] !== 'approved'): ?>
                                <button class="tiny-btn ok" name="do" value="review_approve">Approve</button>
                            <?php endif; ?>
                            <?php if ($review['status'] !== 'rejected'): ?>
                                <button class="tiny-btn" name="do" value="review_reject">Reject</button>
                            <?php endif; ?>
                            <button class="tiny-btn bad" name="do" value="review_delete" onclick="return confirm('Delete this review permanently?')">Delete</button>
                        </form>
                    </footer>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
</main>
<script>
document.addEventListener('click', function (event) {
  var button = event.target.closest('[data-copy-key]');
  if (!button) return;
  var text = button.getAttribute('data-copy-key') || '';
  if (!navigator.clipboard) return;
  navigator.clipboard.writeText(text).then(function () {
    var old = button.textContent;
    button.textContent = 'Copied';
    setTimeout(function () { button.textContent = old; }, 1200);
  });
});
document.addEventListener('submit', function (event) {
  var form = event.target;
  if (!form || String(form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
  if (form.dataset.submitting === '1') {
    event.preventDefault();
    return;
  }
  form.dataset.submitting = '1';
});
<?php if ($authorised): ?>
(function () {
  var initial = <?= json_encode($keyLiveFingerprint) ?>;
  var busy = false;
  function isEditing() {
    var el = document.activeElement;
    if (el && el.closest && el.closest('input, textarea, select')) return true;
    return !!document.querySelector('.admin-key-form:focus-within, .admin-key-check:focus-within, .admin-key-filters:focus-within');
  }
  window.setInterval(function () {
    if (document.hidden || busy || isEditing()) return;
    busy = true;
    fetch('admin.php?ajax=key_statuses', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) {
        if (data && data.ok && data.fingerprint && data.fingerprint !== initial) {
          window.location.reload();
        }
      })
      .catch(function () {})
      .finally(function () { busy = false; });
  }, 5000);
})();
<?php endif; ?>
</script>
</body>
</html>
