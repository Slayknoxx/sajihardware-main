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
check('licence key format', (bool)preg_match('/^DKP-BIZ(?:-[A-Z0-9!@#$%^&*+=?]{6}){4}\.[A-Za-z0-9_-]{86}$/', $key), $key);
check('licence key includes letters, digits and symbols', (bool)preg_match('/[A-Z]/', $key) && (bool)preg_match('/[0-9]/', $key) && (bool)preg_match('/[!@#$%^&*+=?]/', $key), $key);
$signedParts = explode('.', $key, 2);
$publicKeyRaw = base64_decode(trim((string)file_get_contents(__DIR__ . '/../../tools/keys/public.key')), true);
$signatureRaw = base64_decode(strtr($signedParts[1] ?? '', '-_', '+/'), true);
check('licence key signature verifies with POS public key', is_string($publicKeyRaw) && is_string($signatureRaw)
    && sodium_crypto_sign_verify_detached($signatureRaw, SITE_LICENSE_SIGN_PREFIX . ($signedParts[0] ?? ''), $publicKeyRaw));
$sampleKeys = [];
for ($i = 0; $i < 5; $i++) {
    $sampleKeys[] = license_random_key('STR');
}
check('random keys are unique and mixed', count(array_unique($sampleKeys)) === 5 && count(array_filter($sampleKeys, fn($k) => (bool)preg_match('/[!@#$%^&*+=?]/', $k))) === 5);
check('tampering with a signed key is rejected by POS verifier', !empty($signedParts[0]) && !empty($signedParts[1])
    && !sodium_crypto_sign_verify_detached($signatureRaw, SITE_LICENSE_SIGN_PREFIX . ($signedParts[0] . 'X'), $publicKeyRaw));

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

// --- Licence key manager -----------------------------------------------------
$paidKeyRow = license_key_find((string)$paid['license_key']);
check('order key is registered in key manager', $paidKeyRow !== null && $paidKeyRow['order_ref'] === $paid['reference']);
check('order key starts issued', $paidKeyRow && $paidKeyRow['status'] === 'issued');

$batch = license_keys_generate('starter', 3, ['notes' => 'smoke batch']);
check('generates requested quantity', count($batch) === 3);
check('batch keys are unused', count(array_filter($batch, fn($r) => $r['status'] === 'unused' && $r['plan_id'] === 'starter')) === 3);
check('batch keys use the tier code, symbols and signature', count(array_filter($batch, fn($r) => str_starts_with($r['key_value'], 'DKP-STR-') && (bool)preg_match('/[!@#$%^&*+=?]/', $r['key_value']) && (bool)preg_match('/^DKP-STR(?:-[A-Z0-9!@#$%^&*+=?]{6}){4}\.[A-Za-z0-9_-]{86}$/', $r['key_value']))) === 3);
check('batch keys are unique', count(array_unique(array_column($batch, 'key_value'))) === 3);

$assignedOne = license_keys_generate('enterprise', 1, [
    'customer_name' => 'Acme Retail',
    'business_name' => 'Acme Ltd',
    'email'         => 'owner@example.com',
]);
$assignedKey = $assignedOne[0];
check('customer key starts issued', $assignedKey['status'] === 'issued' && !empty($assignedKey['assigned_at']));
check('customer key records tier and customer', $assignedKey['plan_id'] === 'enterprise' && $assignedKey['customer_name'] === 'Acme Retail');

check('exact key lookup works with symbols', license_key_find($assignedKey['key_value']) !== null);
check('unknown key lookup returns null', license_key_find('DKP-NOPE-000000') === null);
check('search finds customer key', count(license_keys_list(50, '', '', 'Acme Retail')) >= 1);
check('status and tier filters work', count(license_keys_list(50, 'issued', 'business')) === 1 && count(license_keys_list(50, 'unused', 'starter')) === 3);

$activeKey = license_key_set_status((int)$assignedKey['id'], 'active');
check('key can be marked active', $activeKey && $activeKey['status'] === 'active' && !empty($activeKey['activated_at']));
$revokedKey = license_key_set_status((int)$assignedKey['id'], 'revoked');
check('key can be revoked', $revokedKey && $revokedKey['status'] === 'revoked' && !empty($revokedKey['revoked_at']));
$restoredKey = license_key_set_status((int)$assignedKey['id'], 'restore');
check('restored customer key returns to issued', $restoredKey && $restoredKey['status'] === 'issued' && $restoredKey['revoked_at'] === null);
$clearedKey = license_key_set_status((int)$batch[0]['id'], 'revoked');
$clearedKey = license_key_set_status((int)$clearedKey['id'], 'restore');
check('restored unused key returns to unused', $clearedKey && $clearedKey['status'] === 'unused');

$stats = license_keys_stats();
check('stats count keys', $stats['total'] >= 5 && $stats['issued'] >= 2 && $stats['unused'] >= 3);

$snapshotBefore = license_keys_live_snapshot();
$checkedIn = license_key_checkin($batch[1]['key_value']);
check('check-in marks an unused key active', $checkedIn && $checkedIn['status'] === 'active' && !empty($checkedIn['activated_at']));
$checkedByFingerprint = license_key_checkin('', hash('sha256', $batch[1]['key_value']));
check('check-in by key fingerprint works', $checkedByFingerprint && $checkedByFingerprint['id'] === $batch[1]['id'] && $checkedByFingerprint['status'] === 'active');
$revokedForCheckin = license_key_set_status((int)$batch[0]['id'], 'revoked');
$revokedCheckin = license_key_checkin($batch[0]['key_value']);
check('check-in leaves a revoked key revoked', $revokedForCheckin && $revokedCheckin && $revokedCheckin['status'] === 'revoked');
check('check-in rejects an unknown key', license_key_checkin('DKP-STR-NOPE00-NOPE00-NOPE00-NOPE00.aaa') === null);
check('check-in rejects an invalid fingerprint', license_key_find_by_fingerprint('not-a-fingerprint') === null);
$snapshotAfter = license_keys_live_snapshot();
check('admin live snapshot changes when a key is activated', $snapshotBefore['fingerprint'] !== $snapshotAfter['fingerprint']);

check('key delete removes the row', license_key_delete((int)$batch[2]['id']) && license_key_find($batch[2]['key_value']) === null);
check('unknown plan is rejected', (function (): bool {
    try { license_keys_generate('nope', 1); return false; } catch (InvalidArgumentException $e) { return true; }
})());
check('invalid optional email is rejected', (function (): bool {
    try { license_keys_generate('starter', 1, ['email' => 'not-an-email']); return false; } catch (InvalidArgumentException $e) { return true; }
})());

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
