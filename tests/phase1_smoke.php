<?php
declare(strict_types=1);

/**
 * Phase 1 smoke test: security foundation, settings, licensing, backups.
 * Runs against an isolated temporary data directory.
 * Run: php -c .\php-runtime.ini tests\phase1_smoke.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_phase1_smoke_' . bin2hex(random_bytes(6));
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

init_db();

$tables = db()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll();
$tableNames = array_column($tables, 'name');
check('app_settings table exists', in_array('app_settings', $tableNames, true));
check('login_attempts table exists', in_array('login_attempts', $tableNames, true));

$userColumns = db()->query('PRAGMA table_info(users)')->fetchAll();
check('users.must_change_password exists', in_array('must_change_password', array_column($userColumns, 'name'), true));

check('install_id seeded', (string)settings_get('install_id', '') !== '');
check('trial_started_at seeded', (string)settings_get('trial_started_at', '') !== '');
check('license settings seeded', settings_get('license_key') === '' && settings_get('license_clock_tampered') === '0');

settings_set('__smoke_key', 'value-123');
check('settings round-trip', settings_get('__smoke_key') === 'value-123');
settings_forget('__smoke_key');

$status = license_status();
check('license status has required fields', isset($status['state'], $status['valid'], $status['machine_id']));
check('trial is valid for a fresh install', $status['valid'] === true && in_array($status['state'], ['trial', 'active', 'grace'], true), $status['state']);
check('licensing works offline (machine id present)', strlen((string)$status['machine_id']) === 64);
check('invalid license is rejected', license_decode('not-a-license') === null);

check('login throttle starts unlocked', security_login_lock_seconds('__smoke_user', '127.0.0.1') === 0);

$traversalRejected = false;
try {
    backup_path_for('..\\config.php');
} catch (Throwable $e) {
    $traversalRejected = true;
}
check('backup path traversal rejected', $traversalRejected);

check('backup_list returns an array', is_array(backup_list()));
$smokeBackup = create_backup('smoke');
$listed = array_column(backup_list(), 'file');
check('backup_list sees a freshly created backup', in_array(basename($smokeBackup), $listed, true));
@unlink($smokeBackup);

$autoSetting = settings_get('backup_auto_enabled', '1');
check('automatic backup default enabled', $autoSetting === '1');

db_close();
check('db reconnects after close (restore path)', db() instanceof PDO || db() instanceof SqliteDb);
check('db still readable after reconnect', (int)db()->query('SELECT COUNT(*) FROM app_settings')->fetchColumn() > 0);

foreach (glob($tmp . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
foreach (glob($tmp . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
db_close();
@unlink($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3');
@unlink($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3-wal');
@unlink($tmp . DIRECTORY_SEPARATOR . 'dukani_pos.sqlite3-shm');
@rmdir($tmp . DIRECTORY_SEPARATOR . 'backups');
@rmdir($tmp . DIRECTORY_SEPARATOR . 'logs');
@rmdir($tmp);

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
