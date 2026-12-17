<?php

declare(strict_types=1);

namespace Liddie;

/**
 * Webhook signature verification.
 *
 * Liddie signs HMAC-SHA256(secret, "<timestamp>.<rawBody>") (hex) and sends it in
 * x-liddie-sig, with the Unix-seconds timestamp in x-liddie-timestamp.
 */
final class Webhook
{
    /** Signatures older or newer than this many seconds are rejected (replay window). */
    public const TOLERANCE_SECONDS = 300;

    /**
     * Verify a Liddie webhook.
     *
     * @param string $rawBody The exact bytes received (file_get_contents('php://input')). Never a re-encoded JSON.
     * @param array<string, string|list<string>> $headers Request headers, any case (getallheaders() works).
     * @param string $secret Your webhook signing secret (64 hex, shown once in the dashboard).
     * @param int|null $now Override the clock, in Unix seconds (tests).
     */
    public static function verify(string $rawBody, array $headers, string $secret, ?int $now = null): VerifiedWebhook
    {
        if ($secret === '') {
            return VerifiedWebhook::rejected('missing secret');
        }
        $headers = self::normalizeHeaders($headers);

        $timestamp = $headers['x-liddie-timestamp'] ?? null;
        $signature = $headers['x-liddie-sig'] ?? null;
        if ($timestamp === null || preg_match('/^\d{1,12}$/D', $timestamp) !== 1) {
            return VerifiedWebhook::rejected('missing or invalid timestamp');
        }
        if (abs(($now ?? time()) - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return VerifiedWebhook::rejected('timestamp outside tolerance');
        }
        if ($signature === null || preg_match('/^[0-9a-fA-F]{64}$/D', $signature) !== 1) {
            return VerifiedWebhook::rejected('missing or malformed signature');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        if (!hash_equals($expected, strtolower($signature))) {
            return VerifiedWebhook::rejected('signature mismatch');
        }

        try {
            $payload = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return VerifiedWebhook::rejected('body is not JSON');
        }
        if (!\is_array($payload) || array_is_list($payload)) {
            return VerifiedWebhook::rejected('body is not a JSON object');
        }

        $event = $headers['x-liddie-event'] ?? (\is_string($payload['event'] ?? null) ? $payload['event'] : '');

        return VerifiedWebhook::accepted($event, $headers['x-liddie-delivery-id'] ?? '', $payload);
    }

    /**
     * Lower-case header names; keep the first value of repeated headers.
     *
     * @param array<string, string|list<string>> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $value = \is_array($value) ? ($value[0] ?? null) : $value;
            $key = strtolower(str_replace('_', '-', (string) $name));
            if (\is_string($value) && !isset($normalized[$key])) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
