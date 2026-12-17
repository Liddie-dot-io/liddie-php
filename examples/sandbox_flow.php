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

$liddie = new LiddieClient((string) getenv('LIDDIE_API_KEY'), 'sandbox');

$payment = $liddie->createPayment(25, ['currency' => 'USDT_TRC20', 'merchant_order_id' => 'sandbox-' . time()]);
printf("Created %s: pay %s %s\n", $payment['paymentId'], $payment['amount'] ?? '', $payment['currency'] ?? '');
printf("Checkout: %s\n", $payment['checkoutUrl'] ?? '');

$simulation = $liddie->simulatePayment($payment['paymentId'], 'paid');
printf("Simulated deposit: %s\n", $simulation['status'] ?? '');

$deadline = time() + 60;
while (true) {
    $current = $liddie->getPayment($payment['paymentId']);
    $status = $current['status'] ?? '';
    printf("Status: %s\n", $status);
    if (in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
        printf("Settled. Credited %s %s (basis: %s)\n", $current['netAmount'] ?? '', $current['currency'] ?? '', $current['basis'] ?? '');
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
