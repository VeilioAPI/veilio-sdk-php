<?php

declare(strict_types=1);

namespace Veilio\Sdk\Exception;

use Exception;

class VeilioException extends Exception
{
    public function __construct(
        string $message,
        public readonly string $codeName = 'API_ERROR',
        public readonly int $statusCode = 500,
        public readonly mixed $details = null,
    ) {
        parent::__construct($message, $statusCode);
    }

    public function getErrorCode(): string
    {
        return $this->codeName;
    }
}
