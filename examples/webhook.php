<?php

/**
 * Webhook endpoint for plain PHP (Apache, nginx + PHP-FPM, or `php -S`).
 *
 *   LIDDIE_API_KEY=lid_test_... LIDDIE_WEBHOOK_SECRET=... php -S 0.0.0.0:3000 examples/webhook.php
 *
 * Flow for every delivery:
 *   1. read the RAW body (size-capped) and verify the signature and timestamp;
 *   2. skip deliveries already processed (dedupe on x-liddie-delivery-id);
 *   3. read the payment back from the API: the webhook is a notification, not proof;
 *   4. fulfil only a settled payment that is not underpaid;
 *   5. answer 2xx only after the work is durably done, so Liddie retries on failure.
 *
 * In Laravel or Symfony the steps are the same: pass $request->getContent() (the raw
 * body) and $request->headers->all() to Webhook::verify().
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Liddie\Fulfillment;
use Liddie\LiddieClient;
use Liddie\LiddieException;
use Liddie\Webhook;

const MAX_BODY_BYTES = 1024 * 1024;

function reply(int $status, string $text): never
{
    http_response_code($status);
    header('Content-Type: text/plain');
    echo $text;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/webhooks/liddie') {
    reply(404, 'Not found');
}

$secret = (string) getenv('LIDDIE_WEBHOOK_SECRET');
if ($secret === '') {
    error_log('Set LIDDIE_WEBHOOK_SECRET');
    reply(500, 'Not configured');
}

$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length <= 0 || $length > MAX_BODY_BYTES) {
    reply(413, 'Body too large');
}
$rawBody = (string) file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES);

$verified = Webhook::verify($rawBody, getallheaders(), $secret);
if (!$verified->ok) {
    error_log('Rejected webhook: ' . $verified->reason);
    reply(401, 'Invalid signature');
}
if ($verified->deliveryId === '') {
    reply(400, 'Missing delivery id');
}

// Replace with your database. Example schema:
//   CREATE TABLE liddie_deliveries (delivery_id VARCHAR(255) PRIMARY KEY, processed_at TIMESTAMP NOT NULL);
// Insert the row in the same transaction as the order update; a duplicate key means "already processed".
$store = new PDO('sqlite:' . sys_get_temp_dir() . '/liddie-example.sqlite');
$store->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$store->exec('CREATE TABLE IF NOT EXISTS liddie_deliveries (delivery_id TEXT PRIMARY KEY, processed_at TEXT NOT NULL)');

$seen = $store->prepare('SELECT 1 FROM liddie_deliveries WHERE delivery_id = ?');
$seen->execute([$verified->deliveryId]);
if ($seen->fetchColumn() !== false) {
    reply(200, 'Already processed');
}

try {
    $liddie = new LiddieClient((string) getenv('LIDDIE_API_KEY'), getenv('LIDDIE_ENV') ?: 'sandbox');
    // Source of truth: the payment as Liddie reports it now, under YOUR API key
    // (a payment of another merchant answers 404).
    $payment = $liddie->getPayment((string) ($verified->payload['paymentId'] ?? ''));
    // Use the order reference stored on the payment you just read back.
    $orderId = $payment['merchantOrderId'] ?? ($payment['metadata']['orderId'] ?? null);

    $store->beginTransaction();
    switch (Fulfillment::decide($verified->payload, $payment)) {
        case Fulfillment::FULFIL:
            // UPDATE orders SET status = 'paid' WHERE id = ? AND status <> 'paid'
            error_log(sprintf('Order %s paid: credited %s %s', $orderId, $payment['netAmount'] ?? '', $payment['currency'] ?? ''));
            break;
        case Fulfillment::UNDERPAID:
            error_log(sprintf('Order %s underpaid: received %s of %s. Do not ship.', $orderId, $payment['amountPaid'] ?? '', $payment['amount'] ?? ''));
            break;
        case Fulfillment::FAILED:
            error_log(sprintf('Order %s not paid: %s', $orderId, $payment['status'] ?? ''));
            break;
        default:
            error_log(sprintf('Payment is %s, nothing to do yet', $payment['status'] ?? ''));
    }
    $store->prepare('INSERT INTO liddie_deliveries (delivery_id, processed_at) VALUES (?, ?)')
        ->execute([$verified->deliveryId, gmdate('c')]);
    $store->commit();
} catch (LiddieException | PDOException $e) {
    if ($store->inTransaction()) {
        $store->rollBack();
    }
    // A non-2xx answer makes Liddie retry with backoff.
    error_log('Delivery ' . $verified->deliveryId . ' failed: ' . $e->getMessage());
    reply(500, 'Retry later');
}

reply(200, 'OK');
