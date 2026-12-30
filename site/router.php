<?php
/**
 * Router for the PHP built-in server (local preview only):
 *   php -S 127.0.0.1:8000 router.php
 */

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = str_replace('\\', '/', rawurldecode($path));

if ($path === '/sitemap.xml') {
    $path = '/sitemap.php';
}

if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}

if ($path === '/license/checkin') {
    $_GET['action'] = 'license_checkin';
    require __DIR__ . '/api.php';
    return true;
}

$entryPoints = ['/', '/index.php', '/legal.php', '/sitemap.php', '/admin.php', '/api.php', '/callback.php', '/webhook.php', '/download.php'];

if (in_array($path, $entryPoints, true)) {
    require __DIR__ . ($path === '/' ? '/index.php' : $path);
    return true;
}

if ($path === '/robots.txt') {
    header('Content-Type: text/plain; charset=UTF-8');
    readfile(__DIR__ . '/robots.txt');
    return true;
}

if ($path === '/favicon.ico') {
    header('Content-Type: image/png');
    readfile(__DIR__ . '/assets/img/logo.png');
    return true;
}

$mime = [
    'css'  => 'text/css; charset=UTF-8',
    'js'   => 'application/javascript; charset=UTF-8',
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'svg'  => 'image/svg+xml',
    'ico'  => 'image/x-icon',
];

if (str_starts_with($path, '/assets/')) {
    $root = realpath(__DIR__ . '/assets');
    $target = realpath(__DIR__ . $path);
    $rootPrefix = rtrim(strtolower((string)$root), '\\/') . DIRECTORY_SEPARATOR;
    if ($root !== false && $target !== false && is_file($target) && str_starts_with(strtolower($target), $rootPrefix)) {
        header('Content-Type: ' . ($mime[strtolower(pathinfo($target, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string)filesize($target));
        readfile($target);
        return true;
    }
}

http_response_code(404);
echo 'Not found';
return true;
