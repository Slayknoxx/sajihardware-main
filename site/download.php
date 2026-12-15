<?php
/**
 * Streams the paid installer. Access requires the signed download token that
 * is issued only after an order reaches "paid".
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

$reference = trim((string)($_GET['ref'] ?? ''));
$token = trim((string)($_GET['token'] ?? ''));

header('X-Robots-Tag: noindex, nofollow');

if (!site_secret_is_configured()) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Downloads are temporarily unavailable. Please contact us.\n";
    exit;
}

$order = valid_reference($reference) ? order_find($reference) : null;
if ($order === null || !hash_equals(download_token($order), $token)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This download link is not valid.\n\nIf you have paid, open the link from your confirmation email or contact us.";
    exit;
}

if ($order['status'] !== 'paid') {
    http_response_code(402);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This order has not been paid yet.\n\nReference: " . $order['reference'];
    exit;
}

if (!throttle('download', 40, 3600)) {
    http_response_code(429);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Too many downloads. Please try again later.';
    exit;
}

$file = (string)site_config('download_file');
if (!is_file($file) || !is_readable($file)) {
    site_log('Download file missing for ' . $order['reference'] . ': ' . $file);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Your payment is confirmed, but the installer is being re-uploaded.\n\n"
        . "Your licence key: " . $order['license_key'] . "\n"
        . "Contact us on WhatsApp " . site_config('phone') . " and we will send it straight away.";
    exit;
}

$name = (string)site_config('download_name');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
header('Content-Length: ' . (string)filesize($file));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

while (ob_get_level() > 0) {
    ob_end_clean();
}
readfile($file);
exit;
