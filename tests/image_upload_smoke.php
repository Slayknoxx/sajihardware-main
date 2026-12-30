<?php
declare(strict_types=1);

/**
 * Image upload smoke test.
 *
 * Covers validation, safe generated filenames, folder selection, audit
 * logging and rejection of non-images and oversize files.
 *
 * Run: php -c .\php-runtime.ini tests\image_upload_smoke.php
 */

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dukani_image_upload_' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
$uploadRoot = $tmp . DIRECTORY_SEPARATOR . 'uploads';
putenv('DUKANI_DATA_PATH=' . $tmp);
putenv('DUKANI_UPLOAD_PATH=' . $uploadRoot);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../lib/uploads.php';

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
    echo "FAIL  {$name}" . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n";
}

$cleanup = static function () use ($tmp, $uploadRoot): void {
    db_close();
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($tmp);
};

try {
    init_db();

    // 1x1 transparent PNG.
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    $pngPath = $tmp . DIRECTORY_SEPARATOR . 'sample.png';
    file_put_contents($pngPath, $pngBytes);
    $notImagePath = $tmp . DIRECTORY_SEPARATOR . 'fake.png';
    file_put_contents($notImagePath, "<?php echo 'not an image'; ");

    $admin = ['id' => 1, 'username' => 'admin', 'role' => 'ADMIN'];
    $uploadFile = [
        'name' => '../../evil name.png',
        'type' => 'image/png',
        'tmp_name' => $pngPath,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($pngBytes),
    ];

    $result = image_upload_store($uploadFile, 'products', $admin, false);
    check('valid PNG upload succeeds', ($result['ok'] ?? false) === true, json_encode($result));
    check('upload returns a safe path under uploads', str_starts_with((string)$result['path'], 'uploads/products/')
        && !str_contains((string)$result['path'], 'evil')
        && str_ends_with((string)$result['path'], '.png'), (string)($result['path'] ?? ''));
    $stored = $uploadRoot . DIRECTORY_SEPARATOR . 'products' . DIRECTORY_SEPARATOR . basename((string)$result['path']);
    check('uploaded file exists on disk', is_file($stored), $stored);

    $audit = db()->query("SELECT action, details FROM audit_logs ORDER BY id DESC LIMIT 1")->fetch();
    check('upload writes an audit entry', ($audit['action'] ?? '') === 'UPLOAD_IMAGE'
        && str_contains((string)($audit['details'] ?? ''), 'uploads/products/'), json_encode($audit));

    $branding = image_upload_store([
        'tmp_name' => $pngPath,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($pngBytes),
    ], 'branding', $admin, false);
    check('branding uploads use their own folder', str_starts_with((string)$branding['path'], 'uploads/branding/'), (string)($branding['path'] ?? ''));

    $fallback = image_upload_store([
        'tmp_name' => $pngPath,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($pngBytes),
    ], '../../etc', $admin, false);
    check('unknown folders fall back to general', str_starts_with((string)$fallback['path'], 'uploads/general/'), (string)($fallback['path'] ?? ''));

    $rejectedText = false;
    try {
        image_upload_store([
            'tmp_name' => $notImagePath,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($notImagePath),
        ], 'products', $admin, false);
    } catch (InvalidArgumentException $e) {
        $rejectedText = str_contains($e->getMessage(), 'JPG, PNG, WebP, or GIF');
    }
    check('non-image uploads are rejected', $rejectedText);

    $rejectedSize = false;
    try {
        image_upload_store([
            'tmp_name' => $pngPath,
            'error' => UPLOAD_ERR_OK,
            'size' => image_upload_max_bytes() + 1,
        ], 'products', $admin, false);
    } catch (InvalidArgumentException $e) {
        $rejectedSize = str_contains($e->getMessage(), '2 MB');
    }
    check('oversize uploads are rejected', $rejectedSize);

    $rejectedCopy = false;
    try {
        image_upload_store($uploadFile, 'products', $admin, true);
    } catch (InvalidArgumentException $e) {
        $rejectedCopy = str_contains($e->getMessage(), 'Choose an image file');
    }
    check('non-HTTP upload paths are rejected when a real upload is required', $rejectedCopy);

    check('upload size limit is 2 MB', image_upload_max_bytes() === 2 * 1024 * 1024);
} finally {
    $cleanup();
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
