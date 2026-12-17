<?php

/**
 * End-to-end in the sandbox: create a payment, simulate the deposit, poll until settled.
 *
 *   LIDDIE_API_KEY=lid_test_... php examples/sandbox_flow.php
 *
 * The sandbox runs the production code over a simulated chain; nothing here moves real funds.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Liddie\LiddieClient;

/** API fields are JSON values; print scalars and leave anything else blank. */
function show(mixed $value): string
{
    return \is_scalar($value) ? (string) $value : '';
}

$liddie = new LiddieClient((string) getenv('LIDDIE_API_KEY'), 'sandbox');

$payment = $liddie->createPayment(25, ['currency' => 'USDT_TRC20', 'merchant_order_id' => 'sandbox-' . time()]);
$paymentId = LiddieClient::assertPaymentId($payment['paymentId'] ?? null);
printf("Created %s: pay %s %s\n", $paymentId, show($payment['amount'] ?? null), show($payment['currency'] ?? null));
printf("Checkout: %s\n", show($payment['checkoutUrl'] ?? null));

$simulation = $liddie->simulatePayment($paymentId, 'paid');
printf("Simulated deposit: %s\n", show($simulation['status'] ?? null));

$deadline = time() + 60;
while (true) {
    $current = $liddie->getPayment($paymentId);
    $status = $current['status'] ?? '';
    printf("Status: %s\n", show($status));
    if (in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
        printf("Settled. Credited %s %s (basis: %s)\n", show($current['netAmount'] ?? null), show($current['currency'] ?? null), show($current['basis'] ?? null));
        break;
    }
    if (in_array($status, LiddieClient::FAILED_STATUSES, true)) {
        echo "Payment ended without settlement\n";
        break;
    }
    if (time() > $deadline) {
        echo "Still not settled after 60 s; check the dashboard\n";
        break;
    }
    sleep(3);
}
