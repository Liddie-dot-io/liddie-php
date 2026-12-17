<?php

declare(strict_types=1);

namespace Liddie;

use Liddie\Http\CurlTransport;
use Liddie\Http\Transport;
use Liddie\Http\TransportException;

/**
 * Minimal client for the Liddie merchant API.
 *
 * Security choices:
 * - The API key is only ever sent to the fixed Liddie origin of the chosen environment.
 * - Redirects are refused, so the Authorization header can never be forwarded elsewhere.
 * - Every request has a timeout.
 * - The key is never included in errors, and is hidden from var_dump() and print_r().
 */
final class LiddieClient
{
    public const ENVIRONMENTS = [
        'sandbox' => ['apiBase' => 'https://sandbox.liddie.io', 'checkoutBase' => 'https://sandbox.liddie.io', 'keyPrefix' => 'lid_test_'],
        'production' => ['apiBase' => 'https://api.liddie.io', 'checkoutBase' => 'https://dash.liddie.io', 'keyPrefix' => 'lid_live_'],
    ];

    /** Statuses after which the payment has been settled to the merchant balance. */
    public const SETTLED_STATUSES = ['SWEPT', 'FINISHED'];

    /** Terminal statuses without a settlement. */
    public const FAILED_STATUSES = ['EXPIRED', 'CANCELLED', 'FAILED'];

    private const RETRYABLE_STATUS = [429, 502, 503, 504];

    /** Optional create-payment fields, snake_case option => API field. */
    private const PAYMENT_FIELDS = [
        'currency' => 'currency',
        'fiat_currency' => 'fiatCurrency',
        'merchant_order_id' => 'merchantOrderId',
        'customer_id' => 'customerId',
        'extra_id' => 'extraId',
        'metadata' => 'metadata',
        'invoice_callback_url' => 'invoiceCallbackUrl',
        'invoice_cancel_url' => 'invoiceCancelUrl',
        'ipn_callback_url' => 'ipnCallbackUrl',
        'expires_in' => 'expiresIn',
    ];

    private readonly string $apiKey;
    /** @var array{apiBase: string, checkoutBase: string, keyPrefix: string} */
    private readonly array $env;
    private readonly string $environment;
    private readonly Transport $transport;
    private readonly int $maxRetries;

    /**
     * @param string $apiKey Secret key: lid_test_... (sandbox) or lid_live_... (production).
     * @param string $environment 'sandbox' (default) or 'production'.
     * @param float $timeoutSeconds Per-request timeout.
     * @param int $maxRetries Retries on 429/502/503/504 and network errors, for reads and payment creation.
     */
    public function __construct(
        string $apiKey,
        string $environment = 'sandbox',
        private readonly float $timeoutSeconds = 15.0,
        int $maxRetries = 2,
        ?Transport $transport = null,
    ) {
        $env = self::ENVIRONMENTS[$environment] ?? null;
        if ($env === null) {
            throw new LiddieException(sprintf('Unknown environment "%s" (use "sandbox" or "production")', $environment));
        }
        if (!str_starts_with($apiKey, $env['keyPrefix'])) {
            throw new LiddieException(sprintf('The %s environment needs a secret key starting with %s', $environment, $env['keyPrefix']));
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $apiKey) === 1) {
            throw new LiddieException('The API key contains invalid characters');
        }
        $this->apiKey = $apiKey;
        $this->env = $env;
        $this->environment = $environment;
        $this->maxRetries = max(0, $maxRetries);
        $this->transport = $transport ?? new CurlTransport();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['environment' => $this->environment, 'apiKey' => '<redacted>'];
    }

    /**
     * Create a payment. `$amount` is a FIAT amount in your display currency (USD or EUR).
     *
     * An Idempotency-Key is always sent; pass your own (for example the order id) in
     * `idempotency_key` so a retry after a crash never creates a second invoice. The
     * result has an extra `checkoutUrl` field with the full hosted checkout link.
     *
     * @param int|float|string $amount
     * @param array<string, mixed> $options currency, fiat_currency, merchant_order_id, customer_id, extra_id,
     *     metadata, invoice_callback_url, invoice_cancel_url, ipn_callback_url, expires_in, idempotency_key
     * @return array<string, mixed>
     */
    public function createPayment(int|float|string $amount, array $options = []): array
    {
        $idempotencyKey = $options['idempotency_key'] ?? bin2hex(random_bytes(16));
        if (!\is_string($idempotencyKey) || preg_match('/^[\x21-\x7e]{1,255}$/', $idempotencyKey) !== 1) {
            throw new LiddieException('idempotency_key must be 1-255 printable ASCII characters without spaces');
        }
        $unknown = array_diff(array_keys($options), [...array_keys(self::PAYMENT_FIELDS), 'idempotency_key']);
        if ($unknown !== []) {
            throw new LiddieException('Unknown option: ' . implode(', ', $unknown));
        }

        $body = ['amount' => self::fiatAmount($amount)];
        foreach (self::PAYMENT_FIELDS as $option => $field) {
            if (isset($options[$option])) {
                $body[$field] = $options[$option];
            }
        }

        $payment = $this->request('POST', '/api/v1/payments', $body, ['Idempotency-Key' => $idempotencyKey], true);
        $payment['checkoutUrl'] = $this->checkoutUrl($payment['invoiceUrl'] ?? null);

        return $payment;
    }

    /**
     * Read one payment. This is the source of truth before fulfilling an order.
     *
     * @return array<string, mixed>
     */
    public function getPayment(string $paymentId): array
    {
        return $this->request('GET', '/api/v1/payments/' . self::assertPaymentId($paymentId), null, [], true);
    }

    /**
     * List payments: ['items' => [...], 'total' => n].
     *
     * @param array<string, scalar|null> $filters status, currency, from, to, q, page, limit
     * @return array<string, mixed>
     */
    public function listPayments(array $filters = []): array
    {
        $query = http_build_query(array_filter($filters, static fn ($v) => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

        return $this->request('GET', '/api/v1/payments' . ($query === '' ? '' : '?' . $query), null, [], true);
    }

    /**
     * Cancel a payment that has received nothing yet.
     *
     * @return array<string, mixed>
     */
    public function cancelPayment(string $paymentId): array
    {
        return $this->request('POST', '/api/v1/payments/' . self::assertPaymentId($paymentId) . '/cancel', new \stdClass());
    }

    /**
     * Sandbox only: simulate a deposit on one of your sandbox payments.
     *
     * @param string $scenario paid, partial, underpaid, overpaid, expire or cancel
     * @param array{amount?: string, confirmations?: 'instant'|'stepped'} $options
     * @return array<string, mixed>
     */
    public function simulatePayment(string $paymentId, string $scenario, array $options = []): array
    {
        if ($this->environment !== 'sandbox') {
            throw new LiddieException('simulatePayment is only available in the sandbox');
        }
        $result = $this->request(
            'POST',
            '/api/v1/sandbox/payments/' . self::assertPaymentId($paymentId) . '/simulate',
            ['scenario' => $scenario] + array_intersect_key($options, ['amount' => true, 'confirmations' => true]),
        );

        return \is_array($result['data'] ?? null) ? $result['data'] : $result;
    }

    /** Turn the relative invoiceUrl returned by the API into the full hosted checkout link. */
    public function checkoutUrl(mixed $invoiceUrl): ?string
    {
        // Only a same-origin path: "//host" and backslashes would resolve to another origin.
        if (!\is_string($invoiceUrl) || preg_match('#^/(?![/\\\\])[^\\\\\x00-\x20\x7f]*$#D', $invoiceUrl) !== 1) {
            return null;
        }

        return $this->env['checkoutBase'] . $invoiceUrl;
    }

    /** Validate a payment id before it is placed in a URL path. */
    public static function assertPaymentId(mixed $paymentId): string
    {
        if (!\is_string($paymentId) || preg_match('/^[0-9a-fA-F]{24}$/D', $paymentId) !== 1) {
            throw new LiddieException('paymentId must be a 24-character hexadecimal id');
        }

        return $paymentId;
    }

    private static function fiatAmount(int|float|string $amount): int|float
    {
        if (\is_string($amount)) {
            if (preg_match('/^\d+(\.\d+)?$/D', $amount) !== 1) {
                throw new LiddieException('amount must be a positive fiat amount');
            }
            $amount = str_contains($amount, '.') ? (float) $amount : (int) $amount;
        }
        if (!is_finite((float) $amount) || $amount <= 0) {
            throw new LiddieException('amount must be a positive fiat amount');
        }

        return $amount;
    }

    /**
     * @param array<string, mixed>|\stdClass|null $body
     * @param array<string, string> $extraHeaders
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array|\stdClass|null $body = null, array $extraHeaders = [], bool $retry = false): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'liddie-php/0.1.0',
        ] + $extraHeaders;
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }

        $attempts = $retry ? $this->maxRetries + 1 : 1;
        $lastError = null;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if ($attempt > 0) {
                usleep((int) (min(8.0, 0.5 * 2 ** ($attempt - 1)) * 1_000_000) + random_int(0, 250_000));
            }
            try {
                [$status, $raw] = $this->transport->send($method, $this->env['apiBase'] . $path, $headers, $payload, $this->timeoutSeconds);
            } catch (TransportException $e) {
                $lastError = new LiddieException('Request to Liddie failed: ' . $e->getMessage());
                continue;
            }
            $parsed = self::parseJson($raw, $status);
            if ($status >= 200 && $status < 300) {
                return \is_array($parsed) ? $parsed : [];
            }
            $lastError = self::toError($status, $parsed);
            if (!\in_array($status, self::RETRYABLE_STATUS, true)) {
                break;
            }
        }

        throw $lastError ?? new LiddieException('Request to Liddie failed');
    }

    private static function parseJson(string $raw, int $status): mixed
    {
        if ($raw === '') {
            return [];
        }
        try {
            return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['error' => sprintf('Unexpected non-JSON response (HTTP %d)', $status)];
        }
    }

    private static function toError(int $status, mixed $body): LiddieException
    {
        // The API uses two error shapes: {"error":"message"} and {"ok":false,"error":{"code","message"}}.
        $error = \is_array($body) ? ($body['error'] ?? null) : null;
        if (\is_array($error)) {
            $code = isset($error['code']) && \is_string($error['code']) ? $error['code'] : null;

            return new LiddieException((string) ($error['message'] ?? 'HTTP ' . $status), $status, $code, $body);
        }

        return new LiddieException(\is_string($error) ? $error : 'HTTP ' . $status, $status, null, $body);
    }
}
