<?php
/**
 * Single JSON endpoint for the marketing site.
 *
 *   POST api.php?action=checkout   create order + start payment
 *   GET  api.php?action=order      order receipt (ref + token)
 *   GET  api.php?action=status     poll a pending payment (ref + token)
 *   POST api.php?action=review     submit a moderated review
 *   GET  api.php?action=reviews    approved reviews + rating summary
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

function request_body(): array
{
    $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'application/json')) {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function public_order(array $order): array
{
    $paid = ($order['status'] ?? '') === 'paid';
    return [
        'reference'   => $order['reference'],
        'plan'        => $order['plan_id'],
        'plan_name'   => $order['plan_name'],
        'amount'      => (int)$order['amount'],
        'currency'    => $order['currency'],
        'status'      => $order['status'],
        'name'        => $order['customer_name'],
        'email'       => $order['email'],
        'business'    => $order['business_name'],
        'created_at'  => $order['created_at'],
        'paid_at'     => $order['paid_at'],
        'license_key' => $paid ? $order['license_key'] : null,
        'download_url' => $paid ? download_url($order) : null,
    ];
}

try {
    if (in_array($action, ['checkout', 'order', 'status'], true) && !site_secret_is_configured()) {
        json_response(['ok' => false, 'error' => 'Secure order access is not configured. Please contact us.'], 503);
    }

    if ($action === 'license_checkin') {
        if ($method !== 'POST') {
            json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
        }
        if (!throttle('license_checkin', 240, 60)) {
            json_response(['ok' => false, 'error' => 'Too many check-in attempts.'], 429);
        }
        $body = request_body();
        $key = trim((string)($body['license_key'] ?? $body['key'] ?? ''));
        $fingerprint = trim((string)($body['key_fingerprint'] ?? ''));
        if ($key === '' && $fingerprint === '') {
            json_response(['ok' => false, 'error' => 'Missing licence key.'], 422);
        }
        $row = license_key_checkin($key, $fingerprint);
        if ($row === null) {
            json_response(['ok' => false, 'error' => 'Licence key not found.'], 404);
        }
        $status = (string)$row['status'];
        json_response([
            'ok'           => true,
            'status'       => $status,
            'revoked'      => $status === 'revoked',
            'expired'      => $status === 'expired',
            'plan'         => (string)$row['plan_id'],
            'activated_at' => $row['activated_at'],
        ]);
    }

    if ($action === 'checkout') {
        if ($method !== 'POST') {
            json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
        }

        $body = request_body();
        if (!csrf_valid((string)($body['csrf'] ?? ''))) {
            json_response(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 419);
        }
        if (!throttle('checkout', 8, 600)) {
            json_response(['ok' => false, 'error' => 'Too many checkout attempts. Please wait a few minutes and try again.'], 429);
        }

        $order = order_create($body);
        $started = payment_start($order);
        $order = order_find($order['reference']) ?? $order;

        $payload = [
            'ok'        => true,
            'reference' => $order['reference'],
            'token'     => access_token($order),
            'type'      => $started['type'],
            'order'     => public_order($order),
        ];

        if ($started['type'] === 'redirect') {
            $payload['url'] = $started['url'];
        }
        if ($started['type'] === 'manual') {
            $payload['instructions'] = $started['instructions'];
        }

        json_response($payload);
    }

    if ($action === 'order' || $action === 'status') {
        $reference = trim((string)($_GET['ref'] ?? ''));
        $token = trim((string)($_GET['token'] ?? ''));
        $order = order_by_access($reference, $token);
        if ($order === null) {
            json_response(['ok' => false, 'error' => 'Order not found.'], 404);
        }

        if ($order['status'] === 'pending' && $action === 'status') {
            $order = order_refresh($order);
        }

        json_response(['ok' => true, 'order' => public_order($order)]);
    }

    if ($action === 'review') {
        if ($method !== 'POST') {
            json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
        }

        $body = request_body();
        if (!csrf_valid((string)($body['csrf'] ?? ''))) {
            json_response(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 419);
        }
        if (!throttle('review', max(1, (int)site_config('reviews')['max_per_ip_day']), 86400)) {
            json_response(['ok' => false, 'error' => 'You have already sent a review today. Thank you!'], 429);
        }

        $name = trim((string)($body['name'] ?? ''));
        $business = trim((string)($body['business'] ?? ''));
        $role = trim((string)($body['role'] ?? ''));
        $message = trim((string)($body['message'] ?? ''));
        $rating = (int)($body['rating'] ?? 0);

        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? $name;
        $business = preg_replace('/[\x00-\x1F\x7F]/u', '', $business) ?? $business;
        $role = preg_replace('/[\x00-\x1F\x7F]/u', '', $role) ?? $role;
        $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? $message;

        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            json_response(['ok' => false, 'error' => 'Please enter your name (2–60 characters).'], 422);
        }
        if (mb_strlen($business) > 80 || mb_strlen($role) > 40) {
            json_response(['ok' => false, 'error' => 'Please shorten the shop name or role.'], 422);
        }
        if ($rating < 1 || $rating > 5) {
            json_response(['ok' => false, 'error' => 'Please choose a star rating.'], 422);
        }
        if (mb_strlen($message) < 20 || mb_strlen($message) > 700) {
            json_response(['ok' => false, 'error' => 'Please write between 20 and 700 characters.'], 422);
        }
        if (preg_match('~https?://|www\.~i', $message)) {
            json_response(['ok' => false, 'error' => 'Please leave links out of reviews.'], 422);
        }

        $status = site_config('reviews')['require_approval'] ? 'pending' : 'approved';
        site_db()->prepare(
            'INSERT INTO reviews (name, business, role, rating, message, status, created_at, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            mb_substr($name, 0, 60),
            mb_substr($business, 0, 80),
            mb_substr($role, 0, 40),
            $rating,
            mb_substr($message, 0, 700),
            $status,
            date('c'),
            request_ip_hash(),
        ]);

        json_response([
            'ok'       => true,
            'approved' => $status === 'approved',
            'message'  => $status === 'approved'
                ? 'Thank you — your review is live.'
                : 'Thank you — your review is waiting for approval.',
        ]);
    }

    if ($action === 'reviews') {
        $reviews = review_approved(24);
        $summary = review_summary();
        json_response([
            'ok'      => true,
            'reviews' => array_map(static fn(array $r): array => [
                'name'       => $r['name'],
                'business'   => $r['business'],
                'role'       => $r['role'],
                'rating'     => (int)$r['rating'],
                'message'    => $r['message'],
                'created_at' => $r['created_at'],
            ], $reviews),
            'summary' => $summary,
        ]);
    }

    json_response(['ok' => false, 'error' => 'Unknown action.'], 404);
} catch (InvalidArgumentException|SiteException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    site_log('API error (' . $action . '): ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'Something went wrong on our side. Please try again or contact us on WhatsApp.'], 500);
}
