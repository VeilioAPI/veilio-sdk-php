<?php

declare(strict_types=1);

namespace Veilio\Sdk\Exception;

class AuthenticationException extends VeilioException
{
    public function __construct(string $message = 'Invalid or missing API key')
    {
        parent::__construct($message, 'AUTH_ERROR', 401);
    }
}
