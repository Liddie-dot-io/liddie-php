<?php

declare(strict_types=1);

namespace Liddie\Tests;

use Liddie\Http\Transport;

/**
 * Records requests and answers from a queue of [status, body] pairs or exceptions.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @var list<array{0: int, 1: mixed}|\Throwable> */
    private array $responses;

    /** @param array{0: int, 1: mixed}|\Throwable ...$responses */
    public function __construct(array|\Throwable ...$responses)
    {
        $this->responses = array_values($responses);
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeoutSeconds): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $next = array_shift($this->responses);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if ($next === null) {
            throw new \LogicException('No response queued');
        }

        return [$next[0], $next[1] === null ? '' : (string) json_encode($next[1])];
    }

    /** @return array<string, mixed> */
    public function jsonBody(int $index): array
    {
        $decoded = json_decode((string) $this->requests[$index]['body'], true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($decoded)) {
            throw new \UnexpectedValueException('Request body is not a JSON object');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
