<?php

declare(strict_types=1);

namespace Veilio\Sdk\Exception;

class PlanLimitException extends VeilioException
{
    public function __construct(string $message = 'Plan limit exceeded', mixed $details = null)
    {
        parent::__construct($message, 'PLAN_LIMIT', 403, $details);
    }
}
