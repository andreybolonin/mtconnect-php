<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

enum Format: string
{
    case XML = 'application/xml';
    case JSON = 'application/json';

    /** @internal */
    public function decode(string $body, int $status, bool $retryAfter = false): Document
    {
        return match ($this) {
            self::XML => new Xml(Xml::root($body, $status, $retryAfter)),
            self::JSON => Json::decode($body, $status, $retryAfter),
        };
    }
}
