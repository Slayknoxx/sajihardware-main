<?php
/**
 * Site smoke test. Runs against a throwaway SQLite database so it never
 * touches the live site data.
 *
 *   php -c .\php-runtime.ini site\tests\site_smoke.php
 */

declare(strict_types=1);

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani-site-smoke-' . bin2hex(random_bytes(4));
mkdir($temp, 0775, true);
putenv('SITE_DATA_PATH=' . $temp);
putenv('PAYMENT_MODE=demo');
putenv('SITE_SECRET=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef');
putenv('ADMIN_TOKEN=abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789');
putenv('SITE_URL=https://example.test');

require_once __DIR__ . '/../lib.php';

$failures = 0;
$checks = 0;

function check(string $label, bool $condition, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function expect_throw(string $label, callable $fn): void
{
    try {
        $fn();
        check($label, false, 'no exception thrown');
    } catch (Throwable $e) {
        check($label, true);
    }
}

echo "Dukani site smoke test\n";

// --- Plans -------------------------------------------------------------------
$plan = plan_by_id('business');
check('business plan exists', $plan !== null);
check('business price is KES 39,500', $plan && (int)$plan['kes'] === 3950000);
check('unknown plan returns null', plan_by_id('nope') === null);
check('default site signing secret is rejected', !site_secret_is_configured('dev-secret-change-me'));
check('short site signing secret is rejected', !site_secret_is_configured('short-secret'));
check('long site signing secret is accepted', site_secret_is_configured(str_repeat('s', 32)));
check('default admin token is rejected', !site_admin_token_is_configured('change-me-before-launch'));
check('short admin token is rejected', !site_admin_token_is_configured('short-token'));
check('long admin token is accepted', site_admin_token_is_configured(str_repeat('t', 32)));

check('remote client cannot claim localhost through Host header', !site_request_is_local('localhost:8000', '198.51.100.10'));
check('loopback localhost is recognized', site_request_is_local('localhost:8000', '127.0.0.1'));

// --- Validation --------------------------------------------------------------
expect_throw('rejects unknown plan', fn() => order_create(['plan' => 'nope', 'name' => 'Test Buyer', 'email' => 'buyer@example.com', 'phone' => '0712345678']));
expect_throw('rejects bad email', fn() => order_create(['plan' => 'starter', 'name' => 'Test Buyer', 'email' => 'not-an-email', 'phone' => '0712345678']));
expect_throw('rejects bad phone', fn() => order_create(['plan' => 'starter', 'name' => 'Test Buyer', 'email' => 'buyer@example.com', 'phone' => 'abc']));
expect_throw('rejects one-letter name', fn() => order_create(['plan' => 'starter', 'name' => 'A', 'email' => 'buyer@example.com', 'phone' => '0712345678']));

// --- Orders ------------------------------------------------------------------
$order = order_create([
    'plan'     => 'business',
    'name'     => 'Wanjiru Kamau',
    'business' => 'Kamau Hardware',
    'email'    => 'wanjiru@example.com',
    'phone'    => '0712 345 678',
    'location' => 'Nakuru',
]);
check('order reference format', valid_reference((string)$order['reference']), (string)$order['reference']);
check('order starts pending', $order['status'] === 'pending');
check('order amount matches plan', (int)$order['amount'] === 3950000);
check('order stores buyer', $order['email'] === 'wanjiru@example.com');

check('access token round-trips', order_by_access($order['reference'], access_token($order)) !== null);
check('bad access token rejected', order_by_access($order['reference'], str_repeat('0', 32)) === null);
check('bad reference rejected', order_by_access('DKP-000000-DEADBEEF', access_token($order)) === null);

$key = license_generate($order);
check('licence key format', (bool)preg_match('/^DKP-BIZ-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $key), $key);

// --- Demo payment ------------------------------------------------------------
$started = payment_start($order);
check('demo checkout returns paid', ($started['type'] ?? '') === 'paid');

$paid = order_find($order['reference']);
check('order marked paid', $paid['status'] === 'paid');
check('licence stored', (bool)preg_match('/^DKP-BIZ-/', (string)$paid['license_key']));
check('paid_at recorded', !empty($paid['paid_at']));

$token = download_token($paid);
check('download token is 32 chars', strlen($token) === 32);
check('download token changes with licence', $token !== substr(hash_hmac('sha256', $paid['reference'] . '|', 'test-secret'), 0, 32));

// Charging twice must not rotate the licence.
$again = order_mark_paid($paid);
check('repeat mark-paid keeps licence', $again['license_key'] === $paid['license_key']);

// --- Reviews -----------------------------------------------------------------
$pending = site_config('reviews')['require_approval'] ? 'pending' : 'approved';
$insert = site_db()->prepare('INSERT INTO reviews (name, business, role, rating, message, status, created_at, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$insert->execute(['Peter Otieno', 'Otieno Hardware', 'Owner', 5, 'Cut our stock count from a whole day to twenty minutes.', $pending, date('c'), 'x']);
$insert->execute(['Grace M.', 'M.', 'Cashier', 3, 'Works well, but we needed help setting up the printer.', $pending, date('c'), 'y']);
site_db()->prepare("UPDATE reviews SET status = 'approved'")->execute();

$reviews = review_approved(10);
check('approved reviews load', count($reviews) === 2);
$summary = review_summary($reviews);
check('summary counts reviews', $summary['count'] === 2);
check('summary averages 4.0', (float)$summary['average'] === 4.0, (string)$summary['average']);
check('summary distribution', $summary['dist'][5] === 1 && $summary['dist'][3] === 1);

// --- Throttle ----------------------------------------------------------------
$bucket = 'smoke-' . bin2hex(random_bytes(3));
$results = [throttle($bucket, 2, 60), throttle($bucket, 2, 60), throttle($bucket, 2, 60)];
check('throttle allows then blocks', $results === [true, true, false]);

// --- Cleanup -----------------------------------------------------------------
$dbFile = $temp . DIRECTORY_SEPARATOR . 'site.sqlite3';
foreach (['', '-wal', '-shm'] as $suffix) {
    @unlink($dbFile . $suffix);
}
@rmdir($temp . DIRECTORY_SEPARATOR . 'logs');
@rmdir($temp);

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
