<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final class AgentException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }
}
