<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * A business/validation failure with a stable error code and an HTTP status.
 * Service methods throw it; API and page controllers render it.
 */
class ApiException extends \RuntimeException
{
    /** @param array<string,string> $fieldErrors */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fieldErrors = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function validation(array $fieldErrors, string $message = 'Please correct the highlighted fields.'): self
    {
        return new self(422, 'VALIDATION_ERROR', $message, $fieldErrors);
    }

    public static function notFound(string $message = 'Not found.', string $code = 'NOT_FOUND'): self
    {
        return new self(404, $code, $message);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self(409, $code, $message);
    }

    public static function unauthorized(string $message = 'Please sign in to continue.', string $code = 'UNAUTHENTICATED'): self
    {
        return new self(401, $code, $message);
    }

    public static function forbidden(string $message = 'You do not have access to this resource.', string $code = 'FORBIDDEN'): self
    {
        return new self(403, $code, $message);
    }

    public static function unprocessable(string $code, string $message): self
    {
        return new self(422, $code, $message);
    }
}
