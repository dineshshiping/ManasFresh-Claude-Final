<?php

declare(strict_types=1);

namespace ManasFresh\Http;

final class ApiResult
{
    public function __construct(
        public readonly mixed $data,
        public readonly string $message = 'OK',
        public readonly int $status = 200,
        public readonly ?string $resourceType = null,
        public readonly string|int|null $resourceId = null,
    ) {
    }
}
