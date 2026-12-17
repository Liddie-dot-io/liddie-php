<?php

declare(strict_types=1);

namespace Liddie;

/**
 * Decide what to do with an order after a verified webhook.
 */
final class Fulfillment
{
    public const FULFIL = 'fulfil';
    public const UNDERPAID = 'underpaid';
    public const FAILED = 'failed';
    public const PENDING = 'pending';

    /**
     * Combine the verified webhook with the payment read back from the API.
     *
     * - 'fulfil'    settled and fully paid: ship the order.
     * - 'underpaid' settled, but short: money received, order NOT fulfilled.
     * - 'failed'    expired or cancelled without settlement.
     * - 'pending'   nothing to do yet; a later delivery carries the final state.
     *
     * @param array<string, mixed> $webhookPayload Verified webhook body (carries the `underpaid` flag).
     * @param array<string, mixed> $payment Fresh result of LiddieClient::getPayment().
     */
    public static function decide(array $webhookPayload, array $payment): string
    {
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        if (\in_array($status, LiddieClient::FAILED_STATUSES, true)) {
            return self::FAILED;
        }
        if (!\in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
            return self::PENDING;
        }
        // The `underpaid` verdict lives on the signed webhook, not on the payment detail.
        // It only describes the payment if both report the same amount received; an older
        // delivery processed late describes an earlier state, so wait for the final one.
        if (!self::sameAmount($webhookPayload['amountPaid'] ?? null, $payment['amountPaid'] ?? null)) {
            return self::PENDING;
        }
        // A settled payment can still be short. Anything but an explicit false means "do not ship".
        if (($webhookPayload['underpaid'] ?? null) !== false) {
            return self::UNDERPAID;
        }

        return self::FULFIL;
    }

    /** json_decode turns 100 into int and 100.5 into float; compare numerically, never across types. */
    private static function sameAmount(mixed $a, mixed $b): bool
    {
        if (!(\is_int($a) || \is_float($a)) || !(\is_int($b) || \is_float($b))) {
            return false;
        }

        return (float) $a === (float) $b;
    }
}
