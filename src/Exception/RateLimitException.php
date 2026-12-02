<?php

declare(strict_types=1);

namespace Veilio\Sdk\Exception;

class RateLimitException extends VeilioException
{
    public function __construct(
        string $message = 'Rate limit exceeded',
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, 'RATE_LIMIT_ERROR', 429);
    }
}
