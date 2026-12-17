# Liddie for PHP

Accept crypto payments in PHP with the [Liddie](https://liddie.io) payment API. Bitcoin, Ethereum, USDT, USDC, Solana, Tron, XRP and more: 23 cryptocurrencies, one API call to create a payment, and a signed webhook when it is paid. Works with Laravel, Symfony, WordPress/WooCommerce or plain PHP.

- No runtime dependencies beyond the `curl` and `json` extensions.
- Webhook verification that is constant-time, replay-protected and checked against the raw body.
- A safe fulfilment helper: never ships an order on the webhook alone, and never ships an underpaid one.
- Sandbox support, so you can simulate deposits without real funds.

Requires PHP 8.1 or later.

## Install

```bash
composer require liddie/liddie-php
```

## Quickstart

```php
use Liddie\LiddieClient;

$liddie = new LiddieClient(getenv('LIDDIE_API_KEY'), 'sandbox'); // lid_test_... key; 'production' with lid_live_...

$payment = $liddie->createPayment('49.90', [   // FIAT amount in your display currency (USD or EUR)
    'currency' => 'USDT_TRC20',                // omit to let the payer choose a coin
    'merchant_order_id' => 'order-1042',
    'idempotency_key' => 'order-1042',         // a retry never creates a second invoice
]);

header('Location: ' . $payment['checkoutUrl']); // send the payer here
```

The amount is always a fiat price. The response tells you the crypto quantity to pay (`$payment['amount']`, in `$payment['currency']`) and the unique `depositAddress` for this payment.

## Receive the webhook

Configure your webhook URL and copy the signing secret in the dashboard's Webhooks section. Then verify every delivery against the **raw** request body:

```php
use Liddie\Fulfillment;
use Liddie\Webhook;

$verified = Webhook::verify(file_get_contents('php://input'), getallheaders(), getenv('LIDDIE_WEBHOOK_SECRET'));
if (!$verified->ok) {
    http_response_code(401);
    exit;
}

// The webhook is a notification, not proof: read the payment back with your key.
$payment = $liddie->getPayment($verified->payload['paymentId']);

switch (Fulfillment::decide($verified->payload, $payment)) {
    case Fulfillment::FULFIL:    /* settled and fully paid: ship the order */ break;
    case Fulfillment::UNDERPAID: /* money received but short: do not ship */ break;
    case Fulfillment::FAILED:    /* expired or cancelled */ break;
    default:                     /* not final yet: wait for the next delivery */
}
```

| Framework | Raw body | Headers |
|-----------|----------|---------|
| Plain PHP | `file_get_contents('php://input')` | `getallheaders()` |
| Laravel | `$request->getContent()` | `$request->headers->all()` |
| Symfony | `$request->getContent()` | `$request->headers->all()` |

Deduplicate on `$verified->deliveryId`, because retries and replays reuse it. Answer `2xx` only once your work is stored; any other answer makes Liddie retry. Exclude the webhook route from CSRF protection (Laravel: `VerifyCsrfToken::$except`).

## Examples

| File | What it shows |
|------|---------------|
| [`examples/create_payment.php`](examples/create_payment.php) | Create a payment and print the checkout link |
| [`examples/webhook.php`](examples/webhook.php) | A complete webhook endpoint: raw body, signature, dedupe in a database, read-back, fulfilment |
| [`examples/sandbox_flow.php`](examples/sandbox_flow.php) | Create, simulate a deposit and poll until settled, end to end in the sandbox |

```bash
composer install
LIDDIE_API_KEY=lid_test_... php examples/sandbox_flow.php
```

## API

| Method | Endpoint | Key scope |
|--------|----------|-----------|
| `createPayment($amount, $options)` | `POST /api/v1/payments` | `payments:create` |
| `getPayment($id)` | `GET /api/v1/payments/:id` | `payments:read` |
| `listPayments($filters)` | `GET /api/v1/payments` | `payments:read` |
| `cancelPayment($id)` | `POST /api/v1/payments/:id/cancel` | `payments:cancel` |
| `simulatePayment($id, $scenario)` | `POST /api/v1/sandbox/payments/:id/simulate` (sandbox only) | `payments:create` |

Errors are thrown as `Liddie\LiddieException`, with `$status` (HTTP), `$errorCode` (when the API sends one) and the message. The client retries `429`, `502`, `503` and network errors on reads and on payment creation (which is idempotent), with backoff. It uses HTTPS only, verifies TLS, never follows redirects (so your key is only ever sent to Liddie), and hides the key from `var_dump()` and `print_r()`.

Withdrawals, mass payouts and API key management are deliberately not available with an API key; they live in the dashboard, behind two-factor authentication.

## Environments

| Environment | API | Hosted checkout | Key prefix |
|-------------|-----|-----------------|------------|
| `sandbox` | `https://sandbox.liddie.io` | `https://sandbox.liddie.io` | `lid_test_` |
| `production` | `https://api.liddie.io` | `https://dash.liddie.io` | `lid_live_` |

## Tests

```bash
composer install
composer test
```

## Documentation

Full API reference: [docs.liddie.io](https://docs.liddie.io).

## Security

Report vulnerabilities to security@liddie.io. Please do not open a public issue. See [SECURITY.md](SECURITY.md).

## License

[MIT](LICENSE)
