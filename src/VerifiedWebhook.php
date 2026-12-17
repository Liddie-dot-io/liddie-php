<?php

declare(strict_types=1);

namespace Liddie;

/**
 * Result of Webhook::verify(). When $ok is false, $reason says why.
 */
final class VerifiedWebhook
{
    /**
     * @param array<string, mixed> $payload
     */
    private function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly string $event,
        public readonly string $deliveryId,
        public readonly array $payload,
    ) {
    }

    public static function rejected(string $reason): self
    {
        return new self(false, $reason, '', '', []);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function accepted(string $event, string $deliveryId, array $payload): self
    {
        return new self(true, '', $event, $deliveryId, $payload);
    }
}
