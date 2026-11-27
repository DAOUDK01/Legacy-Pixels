<?php

namespace App\Support;

use RuntimeException;

/**
 * Error rendered with the specification's envelope (section 23):
 * { code, message, fieldErrors, requestId, retryable } plus `latest` on version conflicts.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string,string>|null  $fieldErrors
     * @param  array<string,string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $fieldErrors = null,
        public readonly mixed $latest = null,
        public readonly ?bool $retryable = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function isRetryable(): bool
    {
        return $this->retryable ?? in_array($this->status, [429, 503], true);
    }
}
