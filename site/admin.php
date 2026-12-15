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
    $authorised = true;
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

$db = site_db();
$notice = '';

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
        }
    }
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
    } else {
        fputcsv($out, ['id', 'created_at', 'status', 'rating', 'name', 'business', 'role', 'message']);
        foreach ($db->query('SELECT * FROM reviews ORDER BY id DESC') as $row) {
            fputcsv($out, [$row['id'], $row['created_at'], $row['status'], $row['rating'], $row['name'], $row['business'], $row['role'], $row['message']]);
        }
    }
    fclose($out);
    exit;
}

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
    $map = ['paid' => 'ok', 'pending' => 'warn', 'failed' => 'bad', 'cancelled' => 'muted', 'approved' => 'ok', 'rejected' => 'bad'];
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
</body>
</html>
