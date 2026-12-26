<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final class AgentException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus, public readonly ?string $parameter = null, public readonly bool $hasRetryAfter = false)
    {
        parent::__construct($message);
    }
}
