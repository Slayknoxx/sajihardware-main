<?php
/**
 * Return URL for hosted gateways (Paystack / Flutterwave).
 * Never trusts the query string alone: the transaction is re-verified
 * server-to-server before the order is marked paid.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

$reference = trim((string)($_GET['reference'] ?? $_GET['tx_ref'] ?? $_GET['trxref'] ?? ''));
$order = $reference !== '' ? order_find($reference) : null;

if ($order === null) {
    header('Location: ' . site_url('?payment=unknown'), true, 302);
    exit;
}

$order = order_refresh($order);

if ($order['status'] === 'paid') {
    header('Location: ' . site_url('?paid=' . rawurlencode($order['reference']) . '&t=' . access_token($order) . '#pricing'), true, 302);
    exit;
}

// A cancelled or failed checkout keeps the order pending so the buyer can retry
// from the success screen without filling the form again.
if (isset($_GET['status']) && strtolower((string)$_GET['status']) === 'cancelled') {
    order_set_status($order['reference'], 'cancelled', 'Buyer cancelled at the gateway.');
}

header('Location: ' . site_url('?payment=pending&ref=' . rawurlencode($order['reference']) . '&t=' . access_token($order)), true, 302);
exit;
