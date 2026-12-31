<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// Decode once and normalise separators, then reject traversal before any
// filesystem lookup. The built-in server is the supported run mode and does
// NOT apply the .htaccess deny rules, so this check is the real boundary.
$path = str_replace('\\', '/', rawurldecode($path));
if ($path === '' || $path[0] !== '/') {
    $path = '/' . $path;
}
if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}

if ($path === '/') {
    require __DIR__ . '/public/index.php';
    return true;
}
if ($path === '/api.php') {
    require __DIR__ . '/public/api.php';
    return true;
}
if (str_starts_with($path, '/api/')) {
    // Files under api/ are internal helpers (eTIMS, migrations) and are never
    // served directly over HTTP.
    http_response_code(404);
    echo 'Not found';
    return true;
}

// Static files may only come from public/, even if a path escapes it.
$publicRoot = realpath(__DIR__ . '/public');
$target = realpath(__DIR__ . '/public' . $path);
if ($publicRoot === false || $target === false || !is_file($target)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}
$normalizedRoot = rtrim(strtolower($publicRoot), '\\/') . DIRECTORY_SEPARATOR;
if (!str_starts_with(strtolower($target), $normalizedRoot)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}

$contentTypes = [
    'css' => 'text/css; charset=UTF-8',
    'js' => 'application/javascript; charset=UTF-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
];
$extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
$contentType = $contentTypes[$extension] ?? 'application/octet-stream';
header('Content-Type: ' . $contentType);
header('Content-Length: ' . (string)filesize($target));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
readfile($target);
return true;
