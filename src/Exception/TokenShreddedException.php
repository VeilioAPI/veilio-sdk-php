<?php

declare(strict_types=1);

namespace Veilio\Sdk\Exception;

class TokenShreddedException extends VeilioException
{
    public function __construct(
        string $message = 'Token has been cryptographically shredded',
        mixed $details = null,
    ) {
        parent::__construct($message, 'TOKEN_SHREDDED', 410, $details);
    }
}
