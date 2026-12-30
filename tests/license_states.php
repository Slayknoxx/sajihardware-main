<?php
declare(strict_types=1);

/**
 * Licensing state test: trial, active, grace, expired, machine-bound,
 * tampered keys, revocation, activation/deactivation and the clock-rollback
 * guard.
 *
 * Runs against an isolated temporary data directory via DUKANI_DATA_PATH.
 *
 * Run: php -c .\php-runtime.ini tests\license_states.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_license_states_' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
putenv('DUKANI_DATA_PATH=' . $tmp);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../lib/security.php';
require_once __DIR__ . '/../lib/license.php';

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

function b64url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function issue(array $payload): string
{
    $privateFile = __DIR__ . '/../tools/keys/private.key';
    $secret = base64_decode(trim((string)file_get_contents($privateFile)), true);
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return b64url($json) . '.' . b64url(sodium_crypto_sign_detached($json, $secret));
}

function reset_license(string $key = ''): void
{
    settings_set('license_key', $key);
    settings_set('license_revoked', '0');
    settings_set('license_clock_tampered', '0');
    settings_set('license_last_seen_at', gmdate('c'));
}

function issue_site_key(string $core, ?string $signedMessage = null): string
{
    $privateFile = __DIR__ . '/../tools/keys/private.key';
    $secret = base64_decode(trim((string)file_get_contents($privateFile)), true);
    $message = $signedMessage ?? ('dukani-site-license-v1|' . $core);
    return $core . '.' . b64url(sodium_crypto_sign_detached($message, $secret));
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

    check('install_id seeded', (string)settings_get('install_id', '') !== '');
    check('trial_started_at seeded', (string)settings_get('trial_started_at', '') !== '');
    check('license settings seeded', settings_get('license_key') === '' && settings_get('license_revoked') === '0' && settings_get('license_clock_tampered') === '0');
    check('license restore migration recorded', settings_get('license_restore_migrated') === '1');
    check('license public key configured', strlen(license_public_key_raw()) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
    check('invalid license is rejected', license_decode('not-a-license') === null);
    check('license gate exempts license_status', license_action_is_exempt('license_status'));
    check('license gate exempts backup_restore', license_action_is_exempt('backup_restore'));
    check('license gate blocks dashboard', !license_action_is_exempt('dashboard'));
    check('license gate blocks checkout', !license_action_is_exempt('checkout'));
    $indexMarkup = (string)file_get_contents(__DIR__ . '/../public/index.php');
    $appScript = (string)file_get_contents(__DIR__ . '/../public/assets/app.js');
    check('license banner markup present', str_contains($indexMarkup, 'id="licenseBanner"'));
    check('settings license panel markup present', str_contains($indexMarkup, 'id="licensePanel"') && str_contains($indexMarkup, 'id="licenseKeyInput"') && str_contains($indexMarkup, 'id="activateLicenseBtn"'));
    check('setup license field present', str_contains($indexMarkup, 'name="license_key"'));
    check('app wires license state and endpoints', str_contains($appScript, 'renderLicenseBanner') && str_contains($appScript, "api('license_activate'") && str_contains($appScript, "api('license_deactivate'"));

    $privateFile = __DIR__ . '/../tools/keys/private.key';
    if (!is_file($privateFile)) {
        fwrite(STDERR, "SKIP: tools/keys/private.key not found, cannot issue test licenses\n");
        $cleanup();
        exit(0);
    }

    $base = [
        'v' => 1,
        'customer' => 'State Test Shop',
        'pin' => 'P000000000X',
        'plan' => 'standard',
        'edition' => 'test',
        'seats' => 1,
        'issued_at' => gmdate('c'),
        'expires_at' => null,
        'machine' => '',
        'license_id' => bin2hex(random_bytes(4)),
    ];

    // 1. Fresh trial.
    reset_license('');
    settings_set('trial_started_at', gmdate('c', time() - (2 * 86400)));
    $s = license_status();
    check('trial is valid', $s['valid'] === true && $s['state'] === 'trial', $s['state']);
    check('trial days_left is about 12', $s['days_left'] >= 11 && $s['days_left'] <= 12, (string)$s['days_left']);

    // 2. Expired trial.
    settings_set('trial_started_at', gmdate('c', time() - (20 * 86400)));
    $s = license_status();
    check('expired trial is blocked', $s['valid'] === false && $s['state'] === 'trial_expired', $s['state']);

    // 3. Active license.
    reset_license(issue(array_merge($base, ['expires_at' => gmdate('c', time() + (10 * 86400))])));
    $s = license_status();
    check('active license is valid', $s['valid'] === true && $s['state'] === 'active', $s['state']);
    check('active days_left is about 10', $s['days_left'] >= 9 && $s['days_left'] <= 10, (string)$s['days_left']);

    // 4. Grace period (expired 2 days ago, 7-day grace).
    reset_license(issue(array_merge($base, ['expires_at' => gmdate('c', time() - (2 * 86400))])));
    $s = license_status();
    check('expired license enters grace', $s['valid'] === true && $s['state'] === 'grace', $s['state']);
    check('grace days_left is about 5', $s['days_left'] >= 4 && $s['days_left'] <= 5, (string)$s['days_left']);

    // 5. Expired beyond grace.
    reset_license(issue(array_merge($base, ['expires_at' => gmdate('c', time() - (10 * 86400))])));
    $s = license_status();
    check('license past grace is blocked', $s['valid'] === false && $s['state'] === 'expired', $s['state']);

    // 6. Perpetual license.
    reset_license(issue($base));
    $s = license_status();
    check('perpetual license is active', $s['valid'] === true && $s['state'] === 'active' && $s['expires_at'] === null, $s['state']);

    // 6b. Sales-site generated random keys activate offline.
    $siteCore = 'DKP-BIZ-AB3#KM-9X$Q2P-L%Q+9M-6EWP%4';
    $siteKey = issue_site_key($siteCore);
    reset_license('');
    $s = license_activate($siteKey);
    check('site business key activates offline', $s['valid'] === true && $s['state'] === 'active' && $s['plan'] === 'business' && $s['edition'] === 'Business' && $s['expires_at'] === null, $s['state'] . '/' . $s['plan']);
    $siteDecoded = license_decode($siteKey);
    check('site key decodes with source marker', is_array($siteDecoded) && ($siteDecoded['source'] ?? '') === 'site' && ($siteDecoded['license_id'] ?? '') === $siteCore);
    foreach (['STR' => ['starter', 'Starter'], 'ENT' => ['enterprise', 'Enterprise']] as $code => [$planId, $edition]) {
        $tierCore = 'DKP-' . $code . '-AB3#KM-9X$Q2P-L%Q+9M-6EWP%4';
        $tierPayload = license_decode(issue_site_key($tierCore));
        check('site ' . $code . ' key maps to ' . $planId, is_array($tierPayload) && ($tierPayload['plan'] ?? '') === $planId && ($tierPayload['edition'] ?? '') === $edition);
    }
    check('unsigned site key is rejected', license_decode($siteCore) === null);
    check('site key with wrong signature is rejected', license_decode(substr($siteKey, 0, -2) . 'AA') === null);
    check('site key with tampered core is rejected', license_decode(str_replace('AB3#KM', 'AB3#KN', $siteKey)) === null);
    check('site key signed without domain prefix is rejected', license_decode(issue_site_key($siteCore, $siteCore)) === null);
    check('site key with unknown tier is rejected', license_decode(issue_site_key('DKP-XXX-AB3#KM-9X$Q2P-L%Q+9M-6EWP%4')) === null);

    // 7. Machine-bound license on the wrong machine, then the right machine.
    reset_license(issue(array_merge($base, ['machine' => 'deadbeefdeadbeef'])));
    $s = license_status();
    check('machine mismatch is rejected', $s['valid'] === false && $s['state'] === 'invalid', $s['state']);
    reset_license(issue(array_merge($base, ['machine' => license_machine_id()])));
    $s = license_status();
    check('machine match is active', $s['valid'] === true && $s['state'] === 'active', $s['state']);
    $wrongMachineRejected = false;
    try {
        license_activate(issue(array_merge($base, ['machine' => 'deadbeefdeadbeef'])));
    } catch (InvalidArgumentException $e) {
        $wrongMachineRejected = true;
    }
    check('license_activate rejects a wrong-machine key', $wrongMachineRejected);

    // 8. Tampered key and invalid stored key.
    $validKey = issue($base);
    $tampered = substr($validKey, 0, -3) . 'AAA';
    reset_license($tampered);
    $s = license_status();
    check('tampered key is invalid', $s['valid'] === false && $s['state'] === 'invalid', $s['state']);
    $rejected = false;
    try {
        license_activate($tampered);
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }
    check('license_activate rejects tampered key', $rejected);

    // 9. Revoked license.
    reset_license($validKey);
    settings_set('license_revoked', '1');
    $s = license_status();
    check('revoked license is blocked', $s['valid'] === false && $s['state'] === 'revoked', $s['state']);

    // 10. Activating an already expired key is rejected.
    $expiredRejected = false;
    try {
        license_activate(issue(array_merge($base, ['expires_at' => gmdate('c', time() - (10 * 86400))])));
    } catch (InvalidArgumentException $e) {
        $expiredRejected = true;
    }
    check('license_activate rejects a key past grace', $expiredRejected);
    $blankRejected = false;
    try {
        license_activate('   ');
    } catch (InvalidArgumentException $e) {
        $blankRejected = true;
    }
    check('license_activate rejects a blank key', $blankRejected);

    // 11. Activation stores the key and audits it; deactivation removes it.
    reset_license('');
    settings_set('license_revoked', '1');
    $s = license_activate($validKey);
    check('valid activation returns active status', $s['valid'] === true && $s['state'] === 'active' && $s['customer'] === 'State Test Shop', $s['state']);
    check('activation clears revoked flag', (string)settings_get('license_revoked', '0') === '0');
    $auditStmt = db()->prepare('SELECT COUNT(*) FROM audit_logs WHERE action = ?');
    $auditStmt->execute(['LICENSE_ACTIVATE']);
    check('activation writes an audit entry', (int)$auditStmt->fetchColumn() > 0);
    license_deactivate();
    check('deactivation clears the stored key', (string)settings_get('license_key', '') === '');
    $auditStmt->execute(['LICENSE_DEACTIVATE']);
    check('deactivation writes an audit entry', (int)$auditStmt->fetchColumn() > 0);

    // 12. Clock-rollback guard.
    reset_license('');
    settings_set('license_clock_tampered', '0');
    settings_set('license_last_seen_at', gmdate('c', time() + (3 * 86400)));
    $s = license_status();
    check('clock rollback is detected', $s['valid'] === false && $s['state'] === 'clock_tampered' && $s['clock_tampered'] === true, $s['state']);
    check('clock flag is persisted', (string)settings_get('license_clock_tampered', '0') === '1');

    // 13. A valid license clears the clock flag.
    $s = license_activate($validKey);
    check('activating a valid license clears the clock flag', $s['valid'] === true && $s['state'] === 'active' && $s['clock_tampered'] === false, $s['state']);
    check('clock flag cleared in settings', (string)settings_get('license_clock_tampered', '0') === '0');

    // 14. A forward clock jump followed by a correction must not look like a rollback.
    reset_license(issue($base));
    $anchor = time();
    settings_set('license_last_seen_at', gmdate('c', $anchor - (10 * 86400)));
    license_status($anchor + (3 * 86400));
    $s = license_status($anchor);
    check('forward jump then correction is not a rollback', $s['state'] !== 'clock_tampered' && (string)settings_get('license_clock_tampered', '0') === '0', $s['state']);

    // 15. Offline check-in is a no-op when no server is configured.
    if (LICENSE_SERVER_URL === '') {
        check('license check-in is skipped offline', license_checkin(true) === null);
    }

    // 16. A database from 1.3.0 with a stale trial start gets a fresh trial once.
    reset_license('');
    settings_set('trial_started_at', gmdate('c', time() - (40 * 86400)));
    settings_set('license_restore_migrated', '0');
    init_db();
    $s = license_status();
    check('stale 1.3.0 trial resets once on upgrade', $s['valid'] === true && $s['state'] === 'trial' && $s['days_left'] >= 13, $s['state']);
    check('restored license data keeps a stored key', (static function (): bool {
        settings_set('license_restore_migrated', '0');
        settings_set('license_key', issue(['customer' => 'Keep Key']));
        init_db();
        return (string)settings_get('license_key', '') !== '';
    })());
} catch (Throwable $e) {
    check('license states completed without exception', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    $cleanup();
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
