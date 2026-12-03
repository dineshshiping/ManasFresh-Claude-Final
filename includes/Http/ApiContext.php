<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\ApiException;

final class ApiContext
{
    public ?string $idempotencyKeyHash = null;

    public function __construct(
        public readonly string $method,
        public readonly array $query,
        public readonly array $body,
        public readonly ?array $actor,
    ) {
    }

    public function userId(): int
    {
        if ($this->actor === null) {
            throw ApiException::unauthorized();
        }
        return (int) $this->actor['user']['id'];
    }

    public function user(): array
    {
        if ($this->actor === null) {
            throw ApiException::unauthorized();
        }
        return $this->actor['user'];
    }

    public function via(): ?string
    {
        return $this->actor['via'] ?? null;
    }

    /** Required positive integer id from query string. */
    public function queryId(string $name = 'id'): int
    {
        $v = $this->query[$name] ?? null;
        if (!is_string($v) || !preg_match('/^[1-9]\d{0,18}$/', $v)) {
            throw ApiException::validation([$name => 'A valid id is required.']);
        }
        return (int) $v;
    }

    public function bodyInt(string $name): int
    {
        $v = $this->body[$name] ?? null;
        if (is_int($v) && $v > 0) {
            return $v;
        }
        if (is_string($v) && preg_match('/^[1-9]\d{0,18}$/', $v)) {
            return (int) $v;
        }
        throw ApiException::validation([$name => 'A valid id is required.']);
    }
}
