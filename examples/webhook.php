<?php

/**
 * Webhook endpoint for plain PHP (Apache, nginx + PHP-FPM, or `php -S`).
 *
 *   LIDDIE_API_KEY=lid_test_... LIDDIE_WEBHOOK_SECRET=... php -S 0.0.0.0:3000 examples/webhook.php
 *
 * Flow for every delivery:
 *   1. read the RAW body (size-capped) and verify the signature and timestamp;
 *   2. skip deliveries already processed (dedupe on the signed dedupeKey);
 *   3. read the payment back from the API: the webhook is a notification, not proof;
 *   4. fulfil only a settled payment that is not underpaid, once per order; send repeat and
 *      wrong-currency deposits to review;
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

/** API fields are JSON values; print scalars and leave anything else blank. */
function show(mixed $value): string
{
    return \is_scalar($value) ? (string) $value : '';
}

const MAX_BODY_BYTES = 1024 * 1024;

function reply(int $status, string $text): never
{
    http_response_code($status);
    header('Content-Type: text/plain');
    echo $text;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || parse_url(show($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) !== '/webhooks/liddie') {
    reply(404, 'Not found');
}

$secret = (string) getenv('LIDDIE_WEBHOOK_SECRET');
if ($secret === '') {
    error_log('Set LIDDIE_WEBHOOK_SECRET');
    reply(500, 'Not configured');
}

$length = (int) show($_SERVER['CONTENT_LENGTH'] ?? '0');
if ($length <= 0 || $length > MAX_BODY_BYTES) {
    reply(413, 'Body too large');
}
$rawBody = (string) file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES);

/** @var array<string, string> $headers getallheaders() returns header names mapped to values. */
$headers = getallheaders();
$verified = Webhook::verify($rawBody, $headers, $secret);
if (!$verified->ok) {
    error_log('Rejected webhook: ' . $verified->reason);
    reply(401, 'Invalid signature');
}
// Dedupe on the key built from signed fields; the x-liddie-delivery-id header is not signed.
$dedupeKey = $verified->dedupeKey;
$payload = $verified->payload;
$paymentId = show($payload['paymentId']);  // a non-empty string: Webhook::verify() checked it

// Replace with your database. Example schema:
//   CREATE TABLE liddie_deliveries (dedupe_key VARCHAR(255) PRIMARY KEY, processed_at TIMESTAMP NOT NULL);
//   CREATE TABLE orders (id ..., liddie_payment_id VARCHAR(64) UNIQUE, status ...);
// The delivery row is inserted FIRST, inside the same transaction as the order update:
// a concurrent duplicate blocks on (or fails at) the primary key instead of running twice.
$store = new PDO('sqlite:' . sys_get_temp_dir() . '/liddie-example.sqlite');
$store->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$store->exec('CREATE TABLE IF NOT EXISTS liddie_deliveries (dedupe_key TEXT PRIMARY KEY, processed_at TEXT NOT NULL)');
$store->exec('CREATE TABLE IF NOT EXISTS orders (id TEXT PRIMARY KEY, liddie_payment_id TEXT UNIQUE, status TEXT NOT NULL)');

/**
 * Orders are matched by the paymentId you stored when you created the payment, never by
 * merchantOrderId: a repeat deposit creates a child payment that inherits the parent's
 * merchantOrderId and metadata.
 *
 * @return array{id: string}|null
 */
function findOrderByPaymentId(PDO $store, string $paymentId): ?array
{
    $find = $store->prepare('SELECT id FROM orders WHERE liddie_payment_id = ?');
    $find->execute([$paymentId]);
    $id = $find->fetchColumn();

    return \is_scalar($id) ? ['id' => (string) $id] : null;
}

/**
 * Several deliveries of one payment can each say "fulfil" (a late payment.confirming
 * retried after payment.finished, for example). Ship only on the transition to paid.
 *
 * @param array<string, mixed> $payment
 */
function markPaid(PDO $store, string $orderId, array $payment): void
{
    $update = $store->prepare("UPDATE orders SET status = 'paid' WHERE id = ? AND status <> 'paid'");
    $update->execute([$orderId]);
    if ($update->rowCount() === 1) {
        error_log(sprintf('Order %s paid: credited %s %s. Ship it now.', $orderId, show($payment['netAmount'] ?? null), show($payment['currency'] ?? null)));
    }
}

try {
    // SQLite needs an immediate (write) transaction for the duplicate to block; on
    // PostgreSQL or MySQL a plain BEGIN plus the primary key does the same.
    $store->exec('BEGIN IMMEDIATE');
    $claim = $store->prepare('INSERT OR IGNORE INTO liddie_deliveries (dedupe_key, processed_at) VALUES (?, ?)');
    $claim->execute([$dedupeKey, gmdate('c')]);
    if ($claim->rowCount() === 0) {
        $store->exec('ROLLBACK');
        reply(200, 'Already processed');
    }

    $liddie = new LiddieClient((string) getenv('LIDDIE_API_KEY'), getenv('LIDDIE_ENV') ?: 'sandbox');
    // Source of truth: the payment as Liddie reports it now, under YOUR API key
    // (a payment of another merchant answers 404).
    $payment = $liddie->getPayment($paymentId);
    $decision = Fulfillment::decide($payload, $payment);

    if ($decision === Fulfillment::REVIEW) {
        // Repeat and wrong-currency deposits go to a person, whatever order they point at.
        error_log(sprintf('Payment %s needs review (repeat or wrong-currency deposit, or an amount mismatch: %s %s). Do not ship automatically.', $paymentId, show($payment['amountPaid'] ?? null), show($payment['currency'] ?? null)));
    } elseif ($decision === Fulfillment::PENDING) {
        // Nothing durable happened: release the claim so a replay is processed again.
        $store->exec('ROLLBACK');
        // payment.finished is sent once: if the API does not show it settled yet, ask
        // Liddie to retry instead of dropping it. Earlier events are informational.
        if (($payload['event'] ?? null) === Fulfillment::FINAL_EVENT) {
            reply(503, 'Not settled yet, retry later');
        }
        reply(200, 'Nothing to do yet');
    } else {
        $order = findOrderByPaymentId($store, $paymentId);
        if ($order === null) {
            error_log(sprintf('No order for payment %s; review it by hand', $paymentId));
        } else {
            match ($decision) {
                Fulfillment::FULFIL => markPaid($store, $order['id'], $payment),
                Fulfillment::UNDERPAID => error_log(sprintf('Order %s underpaid: received %s of %s. Do not ship.', $order['id'], show($payment['amountPaid'] ?? null), show($payment['amount'] ?? null))),
                Fulfillment::EXPIRED => error_log(sprintf('Order %s expired before it was fully paid. Keep it reopenable: a late deposit can still settle it.', $order['id'])),
                Fulfillment::CANCELLED => error_log(sprintf('Order %s cancelled', $order['id'])),
            };
        }
    }
    $store->exec('COMMIT');
} catch (LiddieException | PDOException $e) {
    if ($store->inTransaction()) {
        $store->rollBack();
    } else {
        try {
            $store->exec('ROLLBACK');
        } catch (PDOException) {
            // No transaction was open.
        }
    }
    // A non-2xx answer makes Liddie retry with backoff.
    error_log('Delivery ' . $dedupeKey . ' failed: ' . $e->getMessage());
    reply(500, 'Retry later');
}

reply(200, 'OK');
