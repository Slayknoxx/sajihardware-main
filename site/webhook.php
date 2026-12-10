<?php
/**
 * Gateway webhooks. Paystack signs the raw body with HMAC-SHA512 using the
 * secret key; Flutterwave sends a shared secret in the verif-hash header.
 * Both are ignored silently when the matching mode is not active.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

$raw = file_get_contents('php://input') ?: '';
$config = site_config('payment');
$mode = (string)$config['mode'];

header('Content-Type: application/json');

try {
    if ($mode === 'paystack') {
        $secret = (string)$config['paystack']['secret_key'];
        $signature = (string)($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '');
        if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha512', $raw, $secret), $signature)) {
            http_response_code(401);
            echo json_encode(['ok' => false]);
            exit;
        }

        $event = json_decode($raw, true);
        $reference = (string)($event['data']['reference'] ?? '');
        if (($event['event'] ?? '') === 'charge.success' && valid_reference($reference)) {
            $order = order_find($reference);
            if ($order && $order['status'] !== 'paid' && paystack_verify($order)) {
                order_mark_paid($order);
            }
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($mode === 'flutterwave') {
        $hash = (string)$config['flutterwave']['secret_hash'];
        $given = (string)($_SERVER['HTTP_VERIF_HASH'] ?? '');
        if ($hash === '' || $given === '' || !hash_equals($hash, $given)) {
            http_response_code(401);
            echo json_encode(['ok' => false]);
            exit;
        }

        $event = json_decode($raw, true);
        $reference = (string)($event['data']['tx_ref'] ?? '');
        if (($event['event'] ?? '') === 'charge.completed' && valid_reference($reference)) {
            $order = order_find($reference);
            if ($order && $order['status'] !== 'paid' && flutterwave_verify($order)) {
                order_mark_paid($order);
            }
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    echo json_encode(['ok' => true, 'ignored' => true]);
} catch (Throwable $e) {
    site_log('Webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false]);
}
