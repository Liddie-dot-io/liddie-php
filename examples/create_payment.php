<?php

/**
 * Create a payment and print the hosted checkout link.
 *
 *   LIDDIE_API_KEY=lid_test_... php examples/create_payment.php
 *
 * Send the payer to `checkoutUrl`. Do NOT ship the order yet: wait for the signed
 * webhook (see webhook.php), then confirm the payment with the API.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Liddie\LiddieClient;
use Liddie\LiddieException;

/** API fields are JSON values; print scalars and leave anything else blank. */
function show(mixed $value): string
{
    return \is_scalar($value) ? (string) $value : '';
}

$liddie = new LiddieClient((string) getenv('LIDDIE_API_KEY'), getenv('LIDDIE_ENV') ?: 'sandbox');
$orderId = 'order-' . time();

try {
    $payment = $liddie->createPayment('49.90', [  // fiat, in your display currency (USD or EUR)
        'currency' => 'USDT_TRC20',               // omit to let the payer pick a coin on the checkout
        'merchant_order_id' => $orderId,
        'metadata' => ['orderId' => $orderId, 'plan' => 'pro-monthly'],
        'invoice_callback_url' => 'https://example.com/thank-you',
        'expires_in' => 3600,
        'idempotency_key' => $orderId,            // a retry with the same order never creates a second invoice
    ]);
} catch (LiddieException $e) {
    fwrite(STDERR, sprintf("Liddie error (%s%s): %s\n", $e->status ?? 'no status', $e->errorCode ? ', ' . $e->errorCode : '', $e->getMessage()));
    exit(1);
}

echo "Payment created\n";
printf("  id:           %s\n", show($payment['paymentId'] ?? null));
printf("  status:       %s\n", show($payment['status'] ?? null));
printf("  pay exactly:  %s %s\n", show($payment['amount'] ?? null), show($payment['currency'] ?? null));
printf("  to address:   %s\n", show($payment['depositAddress'] ?? null));
printf("  checkout:     %s\n", show($payment['checkoutUrl'] ?? null));
