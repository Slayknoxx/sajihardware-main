<?php
declare(strict_types=1);

/**
 * End-to-end restore test (item 1).
 *
 * Runs against an isolated temporary data directory via DUKANI_DATA_PATH so the
 * live database is never touched.
 *
 * Run: php -c .\php-runtime.ini tests\restore_e2e.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_restore_e2e_' . bin2hex(random_bytes(6));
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

function backup_sidecars(string $directory): array
{
    return array_values(array_filter(glob($directory . DIRECTORY_SEPARATOR . '*') ?: [], static function (string $file): bool {
        return (bool)preg_match('/\.sqlite3(?:-wal|-shm)$/', $file);
    }));
}

function restore_leftovers(string $directory): array
{
    return array_values(array_filter(glob($directory . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3.*') ?: [], static function (string $file): bool {
        return is_file($file);
    }));
}

$cleanup = static function () use ($tmp): void {
    db_close();
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($tmp . DIRECTORY_SEPARATOR . 'backups');
    @rmdir($tmp . DIRECTORY_SEPARATOR . 'logs');
    @rmdir($tmp);
};

try {
    init_db();
    check('sandbox database created', is_file(DB_PATH));
    check('admin seeded in sandbox', (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() >= 1);
    check('fresh admin must change the default password', (int)db()->query("SELECT must_change_password FROM users WHERE username='admin'")->fetchColumn() === 1);
    $usersBefore = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();

    settings_set('__restore_marker', 'before');
    $backupFile = create_backup('restoretest');
    $backupName = basename($backupFile);
    check('backup created', is_file($backupFile), $backupName);
    check('backup is listed', in_array($backupName, array_column(backup_list(), 'file'), true));
    check('created backup uses rollback journal mode', strtolower((string)(new SQLite3($backupFile, SQLITE3_OPEN_READONLY))->querySingle('PRAGMA journal_mode')) === 'delete');
    check('backup creation leaves no sidecars', backup_sidecars(BACKUP_PATH) === [], json_encode(backup_sidecars(BACKUP_PATH)));

    // Change the data after the snapshot so a successful restore is observable.
    settings_set('__restore_marker', 'after');
    check('marker changed before restore', settings_get('__restore_marker') === 'after');

    $safety = backup_restore($backupName);
    $safetyName = basename($safety);

    check('marker restored to snapshot value', settings_get('__restore_marker') === 'before', (string)settings_get('__restore_marker', 'null'));
    check('users preserved through restore', (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() === $usersBefore);
    check('pre_restore safety backup created', is_file($safety), $safetyName);
    check('safety backup has pre_restore label', (bool)preg_match('/^backup_pre_restore_\d{8}_\d{6}\.sqlite3$/', $safetyName), $safetyName);
    check('safety backup is listed', in_array($safetyName, array_column(backup_list(), 'file'), true));
    check('backup_last_at updated after restore', (string)settings_get('backup_last_at', '') !== '');
    check('settings table still readable', (int)db()->query('SELECT COUNT(*) FROM app_settings')->fetchColumn() > 0);
    check('license status still works after restore', isset(license_status()['state']));
    check('restore leaves no staging or rollback files', restore_leftovers($tmp) === [], json_encode(restore_leftovers($tmp)));
    check('restore leaves no backup sidecars', backup_sidecars(BACKUP_PATH) === [], json_encode(backup_sidecars(BACKUP_PATH)));

    // A corrupt file must be rejected before the live database is replaced.
    $preRestoreBefore = count(glob(BACKUP_PATH . DIRECTORY_SEPARATOR . 'backup_pre_restore_*.sqlite3') ?: []);
    $corruptPath = BACKUP_PATH . DIRECTORY_SEPARATOR . 'backup_corrupt_' . date('Ymd_His') . '.sqlite3';
    file_put_contents($corruptPath, 'this is not a sqlite database');
    $corruptRejected = false;
    try {
        backup_restore(basename($corruptPath));
    } catch (RuntimeException $e) {
        $corruptRejected = str_contains($e->getMessage(), 'not a readable') || str_contains($e->getMessage(), 'integrity');
    }
    check('corrupt backup is rejected', $corruptRejected);
    check('live data unchanged after rejected restore', settings_get('__restore_marker') === 'before', (string)settings_get('__restore_marker', 'null'));
    $preRestoreAfter = count(glob(BACKUP_PATH . DIRECTORY_SEPARATOR . 'backup_pre_restore_*.sqlite3') ?: []);
    check('rejected restore creates no safety backup', $preRestoreAfter === $preRestoreBefore, $preRestoreBefore . ' -> ' . $preRestoreAfter);
    check('rejected validation creates no backup sidecars', backup_sidecars(BACKUP_PATH) === [], json_encode(backup_sidecars(BACKUP_PATH)));

    // Build an old-schema snapshot with default credentials and stale settings.
    $legacyPath = create_backup('legacy');
    $legacyName = basename($legacyPath);
    $legacyDb = new SQLite3($legacyPath);
    $legacyDb->enableExceptions(true);
    $legacyDb->exec('PRAGMA journal_mode = DELETE');
    $legacyDb->exec('DELETE FROM schema_migrations WHERE version IN (3,4,5)');
    $setLegacyAdmin = $legacyDb->prepare("UPDATE users SET full_name = 'Snapshot Admin', password_hash = :hash, role = 'ADMIN', branch = 'Main', active = 1, must_change_password = 0, session_version = 77 WHERE username = 'admin'");
    $setLegacyAdmin->bindValue(':hash', hash_password_local('admin123'), SQLITE3_TEXT);
    $setLegacyAdmin->execute();
    $setLegacySetting = $legacyDb->prepare('INSERT INTO app_settings(key, value, updated_at) VALUES(:key, :value, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP');
    $legacySettings = [
        'company_name' => 'Snapshot Shop',
        'company_email' => 'snapshot@example.com',
        'company_phone' => '0111111111',
        'company_location' => 'Snapshot Town',
        'company_tagline' => 'Snapshot tagline',
        'receipt_footer' => 'Snapshot footer',
        'brand_color' => '#111111',
        'logo_path' => 'assets/dukani-logo.png',
        'setup_completed' => '0',
        'license_key' => 'SNAPSHOT-LICENSE',
        'license_revoked' => '1',
        'license_last_checkin' => '',
        'license_last_seen_at' => '',
        'license_clock_tampered' => '1',
        'license_restore_migrated' => '0',
        'trial_started_at' => '2020-01-01T00:00:00+00:00',
        'install_id' => 'snapshot-install',
        'session_timeout_minutes' => '15',
        'role_permissions' => '{}',
        'backup_auto_enabled' => '1',
        'backup_keep' => '2',
        '__restore_marker' => 'legacy-snapshot',
    ];
    foreach ($legacySettings as $key => $value) {
        $setLegacySetting->bindValue(':key', $key, SQLITE3_TEXT);
        $setLegacySetting->bindValue(':value', $value, SQLITE3_TEXT);
        $setLegacySetting->execute();
        $setLegacySetting->reset();
    }
    $legacyDb->exec("INSERT INTO products(sku, name, category, selling_price, quantity) VALUES('LEGACY-1', 'Legacy Product', 'Test', 10000, 5)");
    $legacyDb->close();
    check('legacy snapshot prepared', is_file($legacyPath));

    $currentRolePermissions = json_encode([
        'ADMIN' => ['sale.void' => true, 'cost.view' => true, 'records.delete' => true, 'discount_max_percent' => 100],
        'MANAGER' => ['sale.void' => true, 'cost.view' => true, 'records.delete' => false, 'discount_max_percent' => 25],
        'EMPLOYEE' => ['sale.void' => false, 'cost.view' => false, 'records.delete' => false, 'discount_max_percent' => 5],
    ], JSON_THROW_ON_ERROR);
    $currentSettings = [
        'company_name' => 'Current Shop',
        'company_email' => 'current@example.com',
        'company_phone' => '0700000000',
        'company_location' => 'Current City',
        'company_tagline' => 'Current tagline',
        'receipt_footer' => 'Current footer',
        'brand_color' => '#222222',
        'logo_path' => 'assets/dukani-logo.png',
        'setup_completed' => '1',
        'license_key' => 'CURRENT-LICENSE',
        'license_revoked' => '0',
        'license_last_checkin' => '2026-01-01T00:00:00+00:00',
        'license_last_seen_at' => '2026-01-01T00:00:00+00:00',
        'license_clock_tampered' => '0',
        'license_restore_migrated' => '1',
        'trial_started_at' => '2026-01-01T00:00:00+00:00',
        'install_id' => 'current-install',
        'session_timeout_minutes' => '45',
        'role_permissions' => $currentRolePermissions,
        'backup_auto_enabled' => '0',
        'backup_keep' => '9',
        '__restore_marker' => 'live-current',
    ];
    foreach ($currentSettings as $key => $value) {
        settings_set($key, $value);
    }
    // Start from the snapshot state for business tables, then move the live
    // install forward so only the restore can bring the legacy product back.
    $currentAdminHash = hash_password_local('CurrentAdmin123!');
    db()->prepare("UPDATE users SET full_name = 'Current Admin', password_hash = ?, role = 'ADMIN', branch = 'Main', active = 1, must_change_password = 0, session_version = 123 WHERE username = 'admin'")
        ->execute([$currentAdminHash]);
    db()->exec("INSERT INTO products(sku, name, category, selling_price, quantity) VALUES('LIVE-1', 'Live Product', 'Test', 20000, 2)");
    $currentAdmin = db()->query("SELECT id, username, full_name, password_hash, role, branch, active, must_change_password, session_version FROM users WHERE username = 'admin'")->fetch();
    check('current admin prepared for restore', is_array($currentAdmin) && (int)$currentAdmin['session_version'] === 123);

    $legacySafety = backup_restore($legacyName, $currentAdmin);
    check('legacy backup restore succeeds', is_file($legacySafety));

    $restoredAdmin = db()->query("SELECT full_name, password_hash, role, branch, active, must_change_password, session_version FROM users WHERE username = 'admin'")->fetch();
    check('restore keeps the restoring admin password', verify_password_local('CurrentAdmin123!', (string)$restoredAdmin['password_hash']) && !verify_password_local('admin123', (string)$restoredAdmin['password_hash']));
    check('restore keeps the restoring admin profile and flag', $restoredAdmin['full_name'] === 'Current Admin' && $restoredAdmin['role'] === 'ADMIN' && (int)$restoredAdmin['active'] === 1 && (int)$restoredAdmin['must_change_password'] === 0);
    check('restore keeps the restoring admin session version', (int)$restoredAdmin['session_version'] === 123, (string)$restoredAdmin['session_version']);

    $preservedOk = true;
    $preservedMismatch = [];
    foreach ($currentSettings as $key => $value) {
        if ($key === '__restore_marker') {
            continue;
        }
        if ((string)settings_get($key, '') !== $value) {
            $preservedOk = false;
            $preservedMismatch[] = $key . '=' . (string)settings_get($key, '');
        }
    }
    check('restore preserves license, setup, branding and security settings', $preservedOk, implode(', ', $preservedMismatch));
    check('restore still brings business data from the snapshot', settings_get('__restore_marker') === 'legacy-snapshot', (string)settings_get('__restore_marker', 'null'));
    check('restore brings snapshot products back', (int)db()->query("SELECT COUNT(*) FROM products WHERE sku = 'LEGACY-1'")->fetchColumn() === 1);
    check('restore removes products that were only in the live database', (int)db()->query("SELECT COUNT(*) FROM products WHERE sku = 'LIVE-1'")->fetchColumn() === 0);
    check('legacy backup is marked past password migrations', (int)db()->query('SELECT COUNT(*) FROM schema_migrations WHERE version IN (3,4,5)')->fetchColumn() === 3);
    check('legacy restore leaves no staging or rollback files', restore_leftovers($tmp) === [], json_encode(restore_leftovers($tmp)));
    check('legacy restore leaves no backup sidecars', backup_sidecars(BACKUP_PATH) === [], json_encode(backup_sidecars(BACKUP_PATH)));

    // A failure after the swap must roll the original live database back.
    $rollbackPath = create_backup('rollback');
    $rollbackName = basename($rollbackPath);
    $rollbackDb = new SQLite3($rollbackPath);
    $rollbackDb->enableExceptions(true);
    $rollbackDb->exec('PRAGMA journal_mode = DELETE');
    $rollbackDb->exec("UPDATE app_settings SET value = 'rollback-snapshot' WHERE key = '__restore_marker'");
    $rollbackDb->exec("CREATE TRIGGER force_restore_failure BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'forced rollback test'); END");
    $rollbackDb->close();

    settings_set('__restore_marker', 'rollback-live');
    settings_set('company_name', 'Rollback Live Shop');
    $currentAdmin = db()->query("SELECT id, username, full_name, password_hash, role, branch, active, must_change_password, session_version FROM users WHERE username = 'admin'")->fetch();
    $rollbackFailed = false;
    try {
        backup_restore($rollbackName, $currentAdmin);
    } catch (Throwable $e) {
        $rollbackFailed = str_contains($e->getMessage(), 'forced rollback test') || $e instanceof PDOException || $e instanceof RuntimeException;
    }
    check('failure after swap is reported', $rollbackFailed);
    check('failed restore rolls back live marker', settings_get('__restore_marker') === 'rollback-live', (string)settings_get('__restore_marker', 'null'));
    check('failed restore rolls back live settings', settings_get('company_name') === 'Rollback Live Shop', (string)settings_get('company_name', 'null'));
    $afterRollbackAdmin = db()->query("SELECT password_hash, session_version FROM users WHERE username = 'admin'")->fetch();
    check('failed restore rolls back admin credentials', verify_password_local('CurrentAdmin123!', (string)$afterRollbackAdmin['password_hash']) && (int)$afterRollbackAdmin['session_version'] === 123);
    check('failed restore removes staging and rollback files', restore_leftovers($tmp) === [], json_encode(restore_leftovers($tmp)));
    check('failed restore leaves no backup sidecars', backup_sidecars(BACKUP_PATH) === [], json_encode(backup_sidecars(BACKUP_PATH)));

    // Without a preserved user (for example a scripted restore), an old default
    // admin password must still be flagged for mandatory change.
    backup_restore($legacyName);
    $defaultAdmin = db()->query("SELECT password_hash, must_change_password FROM users WHERE username = 'admin'")->fetch();
    check('unpreserved legacy admin keeps snapshot password', verify_password_local('admin123', (string)$defaultAdmin['password_hash']));
    check('unpreserved legacy default admin is forced to change password', (int)$defaultAdmin['must_change_password'] === 1);
    check('final restore leaves no staging or rollback files', restore_leftovers($tmp) === [], json_encode(restore_leftovers($tmp)));
    check('final restore leaves no backup sidecars', backup_sidecars(BACKUP_PATH) === [], json_encode(backup_sidecars(BACKUP_PATH)));
} catch (Throwable $e) {
    check('restore completed without exception', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    $cleanup();
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
