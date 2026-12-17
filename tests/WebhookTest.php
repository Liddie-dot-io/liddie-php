<?php

declare(strict_types=1);

namespace Liddie\Tests;

use Liddie\Webhook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const NOW = 1_800_000_000;
    private const BODY = '{"event":"payment.finished","paymentId":"6a0000000000000000000001","underpaid":false}';

    private static function sign(string $body, int $ts = self::NOW, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $ts . '.' . $body, $secret);
    }

    /**
     * @param array<string, string|list<string>|null> $overrides null removes the header
     * @return array<string, string|list<string>>
     */
    private static function headers(array $overrides = []): array
    {
        $headers = [
            'X-Liddie-Sig' => self::sign(self::BODY),
            'X-Liddie-Timestamp' => (string) self::NOW,
            'X-Liddie-Event' => 'payment.finished',
            'X-Liddie-Delivery-Id' => '6a0000000000000000000001:payment.finished',
        ];
        foreach ($overrides as $name => $value) {
            if ($value === null) {
                unset($headers[$name]);
            } else {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    public function testShouldAcceptACorrectlySignedFreshDelivery(): void
    {
        $result = Webhook::verify(self::BODY, self::headers(), self::SECRET, self::NOW);
        self::assertTrue($result->ok);
        self::assertSame('payment.finished', $result->event);
        self::assertSame('6a0000000000000000000001:payment.finished', $result->deliveryId);
        self::assertSame('6a0000000000000000000001:payment.finished:null', $result->dedupeKey);
        self::assertFalse($result->payload['underpaid']);
    }

    public function testShouldAcceptLowerCaseHeadersAndUpperCaseHex(): void
    {
        $headers = array_change_key_case(self::headers(['X-Liddie-Sig' => strtoupper(self::sign(self::BODY))]), CASE_LOWER);
        self::assertTrue(Webhook::verify(self::BODY, $headers, self::SECRET, self::NOW)->ok);
    }

    public function testShouldRejectABodyModifiedAfterSigning(): void
    {
        $tampered = str_replace('"underpaid":false', '"underpaid":true', self::BODY);
        $result = Webhook::verify($tampered, self::headers(), self::SECRET, self::NOW);
        self::assertFalse($result->ok);
        self::assertSame('signature mismatch', $result->reason);
    }

    public function testShouldRejectASignatureMadeWithAnotherSecret(): void
    {
        $headers = self::headers(['X-Liddie-Sig' => self::sign(self::BODY, self::NOW, str_repeat('b', 64))]);
        self::assertFalse(Webhook::verify(self::BODY, $headers, self::SECRET, self::NOW)->ok);
    }

    public function testShouldRejectAReplayOutsideTheWindowAndAcceptItsEdge(): void
    {
        self::assertSame('timestamp outside tolerance', Webhook::verify(self::BODY, self::headers(), self::SECRET, self::NOW + 301)->reason);
        self::assertSame('timestamp outside tolerance', Webhook::verify(self::BODY, self::headers(), self::SECRET, self::NOW - 301)->reason);
        self::assertTrue(Webhook::verify(self::BODY, self::headers(), self::SECRET, self::NOW + 300)->ok);
    }

    public function testShouldRejectATimestampSwappedWithoutReSigning(): void
    {
        $headers = self::headers(['X-Liddie-Timestamp' => (string) (self::NOW + 10)]);
        self::assertFalse(Webhook::verify(self::BODY, $headers, self::SECRET, self::NOW)->ok);
    }

    /** @return iterable<string, array{string|null}> */
    public static function badTimestamps(): iterable
    {
        yield 'missing' => [null];
        yield 'non-numeric' => ['abc'];
        yield 'negative' => ['-5'];
        yield 'fractional' => ['1.5'];
        yield 'exponent' => ['1e9'];
        yield 'trailing newline' => [self::NOW . "\n"];
    }

    #[DataProvider('badTimestamps')]
    public function testShouldRejectBadTimestamps(?string $value): void
    {
        self::assertFalse(Webhook::verify(self::BODY, self::headers(['X-Liddie-Timestamp' => $value]), self::SECRET, self::NOW)->ok);
    }

    /** @return iterable<string, array{string|null}> */
    public static function badSignatures(): iterable
    {
        yield 'missing' => [null];
        yield 'short' => ['abcd'];
        yield 'non-hex' => [str_repeat('z', 64)];
        yield 'too long' => [str_repeat('a', 66)];
        yield 'trailing newline' => [str_repeat('a', 64) . "\n"];
    }

    #[DataProvider('badSignatures')]
    public function testShouldRejectBadSignatures(?string $value): void
    {
        self::assertFalse(Webhook::verify(self::BODY, self::headers(['X-Liddie-Sig' => $value]), self::SECRET, self::NOW)->ok);
    }

    public function testShouldRejectAReEncodedBody(): void
    {
        $reencoded = json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT);
        self::assertFalse(Webhook::verify((string) $reencoded, self::headers(), self::SECRET, self::NOW)->ok);
    }

    public function testShouldRejectAnEmptySecret(): void
    {
        self::assertFalse(Webhook::verify(self::BODY, self::headers(), '', self::NOW)->ok);
    }

    public function testShouldRejectASignedBodyThatIsNotAJsonObject(): void
    {
        foreach (['[1,2,3]', '"text"', '42', 'not json'] as $body) {
            $headers = self::headers(['X-Liddie-Sig' => self::sign($body)]);
            self::assertFalse(Webhook::verify($body, $headers, self::SECRET, self::NOW)->ok, $body);
        }
    }

    public function testShouldUseTheFirstValueOfARepeatedHeader(): void
    {
        $headers = self::headers(['X-Liddie-Sig' => [self::sign(self::BODY), 'forged']]);
        self::assertTrue(Webhook::verify(self::BODY, $headers, self::SECRET, self::NOW)->ok);
    }

    public function testShouldTakeTheEventFromTheSignedBodyAndRejectAMismatchingHeader(): void
    {
        $result = Webhook::verify(self::BODY, self::headers(['X-Liddie-Event' => null]), self::SECRET, self::NOW);
        self::assertTrue($result->ok);
        self::assertSame('payment.finished', $result->event);

        $forged = Webhook::verify(self::BODY, self::headers(['X-Liddie-Event' => 'payment.refunded']), self::SECRET, self::NOW);
        self::assertFalse($forged->ok);
    }

    public function testShouldBuildTheDedupeKeyFromSignedFieldsOnly(): void
    {
        $body = '{"event":"payment.finished","paymentId":"6a0000000000000000000001","amountPaid":100.5,"underpaid":false}';
        $first = Webhook::verify($body, self::headers(['X-Liddie-Sig' => self::sign($body)]), self::SECRET, self::NOW);
        // An attacker replaying the same signed delivery cannot change the key by changing the unsigned id.
        $replay = Webhook::verify($body, self::headers(['X-Liddie-Sig' => self::sign($body), 'X-Liddie-Delivery-Id' => 'fresh-id']), self::SECRET, self::NOW);
        self::assertSame('6a0000000000000000000001:payment.finished:100.5', $first->dedupeKey);
        self::assertSame($first->dedupeKey, $replay->dedupeKey);
    }

    public function testShouldRejectASignedBodyWithoutEventOrPaymentId(): void
    {
        foreach (['{"paymentId":"6a0000000000000000000001"}', '{"event":"payment.finished"}', '{"event":1,"paymentId":"x"}', '{}'] as $body) {
            $headers = self::headers(['X-Liddie-Sig' => self::sign($body), 'X-Liddie-Event' => null]);
            self::assertFalse(Webhook::verify($body, $headers, self::SECRET, self::NOW)->ok, $body);
        }
    }

    public function testShouldRejectAnExcessivelyNestedBodyWithoutCrashing(): void
    {
        $body = '{"event":"payment.finished","paymentId":"x","deep":' . str_repeat('[', 600) . str_repeat(']', 600) . '}';
        $result = Webhook::verify($body, self::headers(['X-Liddie-Sig' => self::sign($body)]), self::SECRET, self::NOW);
        self::assertFalse($result->ok);
    }

    public function testShouldAcceptTheDeliverySignedByTheLiddieBackend(): void
    {
        /** @var array{body: string, secret: string, timestamp: string, signature: string} $vector */
        $vector = json_decode((string) file_get_contents(__DIR__ . '/fixtures/reference-webhook.json'), true, 512, JSON_THROW_ON_ERROR);
        $headers = ['X-Liddie-Sig' => $vector['signature'], 'X-Liddie-Timestamp' => $vector['timestamp'], 'X-Liddie-Delivery-Id' => 'ref:1'];
        $result = Webhook::verify($vector['body'], $headers, $vector['secret'], (int) $vector['timestamp']);
        self::assertTrue($result->ok);
        $metadata = $result->payload['metadata'] ?? null;
        self::assertIsArray($metadata);
        self::assertSame('ünïcode ✓', $metadata['note'] ?? null);
    }
}
