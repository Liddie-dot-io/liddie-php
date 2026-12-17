<?php

declare(strict_types=1);

namespace Liddie\Tests;

use Liddie\Http\TransportException;
use Liddie\LiddieClient;
use Liddie\LiddieException;
use PHPUnit\Framework\TestCase;

final class LiddieClientTest extends TestCase
{
    private const KEY = 'lid_test_0123456789abcdef';
    private const PAYMENT_ID = '6a0000000000000000000001';

    private static function client(FakeTransport $transport, int $maxRetries = 0): LiddieClient
    {
        return new LiddieClient(self::KEY, 'sandbox', 15.0, $maxRetries, $transport);
    }

    public function testShouldRefuseAKeyOfTheOtherEnvironment(): void
    {
        $this->expectException(LiddieException::class);
        new LiddieClient('lid_live_0123456789abcdef', 'sandbox', transport: new FakeTransport());
    }

    public function testShouldRefuseATestKeyInProductionAndAnUnknownEnvironment(): void
    {
        foreach ([[self::KEY, 'production'], [self::KEY, 'staging']] as [$key, $env]) {
            try {
                new LiddieClient($key, $env, transport: new FakeTransport());
                self::fail("accepted $env");
            } catch (LiddieException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testShouldRefuseAKeyWithControlCharacters(): void
    {
        $this->expectException(LiddieException::class);
        new LiddieClient(self::KEY . "\r\nX-Evil: 1", transport: new FakeTransport());
    }

    public function testShouldHideTheKeyFromDumpsAndErrors(): void
    {
        $client = self::client(new FakeTransport());
        self::assertStringNotContainsString(self::KEY, print_r($client, true));
        ob_start();
        var_dump($client);
        self::assertStringNotContainsString(self::KEY, (string) ob_get_clean());
        self::assertStringNotContainsString(self::KEY, var_export($client, true));
        self::assertStringNotContainsString(self::KEY, print_r((array) $client, true));
        try {
            serialize($client);
            self::fail('serialized the client');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
        try {
            new LiddieClient('lid_live_supersecret');
        } catch (LiddieException $e) {
            self::assertStringNotContainsString('supersecret', $e->getMessage());
        }
    }

    public function testShouldPostWithAuthAndIdempotencyToTheSandbox(): void
    {
        $transport = new FakeTransport([201, ['paymentId' => self::PAYMENT_ID, 'status' => 'WAITING', 'invoiceUrl' => '/i/abc123']]);
        $payment = self::client($transport)->createPayment('25', ['currency' => 'USDT_TRC20', 'merchant_order_id' => 'SO-1', 'idempotency_key' => 'order-1']);

        $request = $transport->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://sandbox.liddie.io/api/v1/payments', $request['url']);
        self::assertSame('Bearer ' . self::KEY, $request['headers']['Authorization']);
        self::assertSame('order-1', $request['headers']['Idempotency-Key']);
        self::assertSame(['amount' => 25, 'currency' => 'USDT_TRC20', 'merchantOrderId' => 'SO-1'], $transport->jsonBody(0));
        self::assertSame('https://sandbox.liddie.io/i/abc123', $payment['checkoutUrl']);
    }

    public function testShouldUseProductionOriginsWithALiveKey(): void
    {
        $transport = new FakeTransport([201, ['paymentId' => self::PAYMENT_ID, 'invoiceUrl' => '/i/abc123']]);
        $payment = (new LiddieClient('lid_live_0123456789abcdef', 'production', transport: $transport))->createPayment(10);
        self::assertSame('https://api.liddie.io/api/v1/payments', $transport->requests[0]['url']);
        self::assertSame('https://dash.liddie.io/i/abc123', $payment['checkoutUrl']);
    }

    public function testShouldSendDecimalStringAmountsAsJsonNumbers(): void
    {
        $transport = new FakeTransport([201, []]);
        self::client($transport)->createPayment('49.90');
        self::assertStringContainsString('"amount":49.9', (string) $transport->requests[0]['body']);
    }

    public function testShouldReuseTheGeneratedIdempotencyKeyOnRetry(): void
    {
        $transport = new FakeTransport([503, ['ok' => false, 'error' => ['code' => 'SWEEP_COST_UNPRICED', 'message' => 'retry']]], [201, ['paymentId' => self::PAYMENT_ID]]);
        self::client($transport, 1)->createPayment(10);
        self::assertCount(2, $transport->requests);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $transport->requests[0]['headers']['Idempotency-Key']);
        self::assertSame($transport->requests[0]['headers']['Idempotency-Key'], $transport->requests[1]['headers']['Idempotency-Key']);
    }

    public function testShouldRejectInvalidAmountsBeforeAnyRequest(): void
    {
        $transport = new FakeTransport();
        foreach ([0, -1, 0.0, NAN, INF, 'abc', '', '1e3', '-5', ' 5', '5 ', "5\n", '0x10', '1.123456789', true, false, null, [], 1_000_000_000_000, '1000000000000', '99999999999.99999999', '123456789012.12345678', 49.123456789, 1e-7, 1e21, -0.0, 0.1 + 0.2] as $amount) {
            try {
                self::client($transport)->createPayment($amount);
                self::fail('accepted ' . var_export($amount, true));
            } catch (LiddieException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame([], $transport->requests);
    }

    public function testShouldAcceptFloatsWhoseShortestDecimalIsWithinTheLimits(): void
    {
        $transport = new FakeTransport([201, []], [201, []], [201, []]);
        foreach ([49.9, 0.3, 123456789012.123] as $amount) {
            self::client($transport)->createPayment($amount);
        }
        self::assertSame([49.9, 0.3, 123456789012.123], array_map(static fn (int $i): mixed => $transport->jsonBody($i)['amount'], [0, 1, 2]));
    }

    public function testShouldRefuseATimeoutOrRetryCountThatWouldDisableASafeguard(): void
    {
        foreach ([[0.0, 2], [INF, 2], [NAN, 2], [15.0, -1], [15.0, 11]] as [$timeout, $retries]) {
            try {
                new LiddieClient(self::KEY, 'sandbox', $timeout, $retries, new FakeTransport());
                self::fail('accepted ' . var_export([$timeout, $retries], true));
            } catch (LiddieException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testShouldRefuseToCloneTheClient(): void
    {
        $this->expectException(\LogicException::class);
        $client = self::client(new FakeTransport());
        $copy = clone $client;
        unset($copy);
    }

    public function testShouldRejectBadIdempotencyKeysAndUnknownOptions(): void
    {
        foreach ([['idempotency_key' => 'has space'], ['idempotency_key' => "order-1\n"], ['amoutn' => 1]] as $options) {
            try {
                self::client(new FakeTransport())->createPayment(1, $options);
                self::fail('accepted ' . json_encode($options));
            } catch (LiddieException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testShouldRefusePaymentIdsThatAreNot24Hex(): void
    {
        $transport = new FakeTransport();
        foreach (['../api-keys', self::PAYMENT_ID . '/cancel', '', str_repeat('x', 24), self::PAYMENT_ID . "\n"] as $bad) {
            try {
                self::client($transport)->getPayment($bad);
                self::fail('accepted ' . $bad);
            } catch (LiddieException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame([], $transport->requests);
    }

    public function testShouldMapTheLegacyErrorShape(): void
    {
        try {
            self::client(new FakeTransport([404, ['error' => 'Payment not found']]))->getPayment(self::PAYMENT_ID);
            self::fail('no exception');
        } catch (LiddieException $e) {
            self::assertSame([404, 'Payment not found'], [$e->status, $e->getMessage()]);
        }
    }

    public function testShouldMapTheEnvelopedErrorShape(): void
    {
        try {
            self::client(new FakeTransport([409, ['ok' => false, 'error' => ['code' => 'DISPLAY_CURRENCY_CHANGED', 'message' => 'changed']]]))->createPayment(1);
            self::fail('no exception');
        } catch (LiddieException $e) {
            self::assertSame([409, 'DISPLAY_CURRENCY_CHANGED'], [$e->status, $e->errorCode]);
        }
    }

    public function testShouldNotRetryA4xxNorACancel(): void
    {
        $transport = new FakeTransport([400, ['error' => 'Payment creation failed']], [201, []]);
        try {
            self::client($transport, 2)->createPayment(1);
        } catch (LiddieException) {
        }
        self::assertCount(1, $transport->requests);

        $transport = new FakeTransport([503, []], [200, ['success' => true]]);
        try {
            self::client($transport, 2)->cancelPayment(self::PAYMENT_ID);
        } catch (LiddieException) {
        }
        self::assertCount(1, $transport->requests);
        self::assertSame('{}', $transport->requests[0]['body']);
    }

    public function testShouldWrapNetworkErrorsWithoutTheKey(): void
    {
        try {
            self::client(new FakeTransport(new TransportException('Network error (cURL 7)')))->getPayment(self::PAYMENT_ID);
            self::fail('no exception');
        } catch (LiddieException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testShouldEncodeListFilters(): void
    {
        $transport = new FakeTransport([200, ['items' => [], 'total' => 0]]);
        self::client($transport)->listPayments(['status' => 'FINISHED', 'q' => 'order&x=1', 'currency' => null]);
        self::assertSame('https://sandbox.liddie.io/api/v1/payments?status=FINISHED&q=order%26x%3D1', $transport->requests[0]['url']);
    }

    public function testShouldRefuseSimulationInProduction(): void
    {
        $this->expectException(LiddieException::class);
        (new LiddieClient('lid_live_x', 'production', transport: new FakeTransport()))->simulatePayment(self::PAYMENT_ID, 'paid');
    }

    public function testShouldOnlyBuildSameOriginCheckoutLinks(): void
    {
        $client = self::client(new FakeTransport());
        self::assertSame('https://sandbox.liddie.io/i/abc123', $client->checkoutUrl('/i/abc123'));
        foreach (['https://evil.example/i/x', '//evil.example/i/x', '/\\evil.example', 'i/x', '', null, "/i/x\n"] as $hostile) {
            self::assertNull($client->checkoutUrl($hostile), var_export($hostile, true));
        }
    }
}
