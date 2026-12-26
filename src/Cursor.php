<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class Cursor
{
    public function __construct(public string $instanceId, public string $nextSequence, public ?int $bufferSize = null)
    {
        if (null !== $bufferSize && $bufferSize < 1) {
            throw new \InvalidArgumentException('Buffer size must be positive.');
        }
        self::validate($instanceId);
        self::validate($nextSequence);
    }

    public static function validate(string $number): void
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,19})$/D', $number) || self::compare($number, '18446744073709551615') > 0) {
            throw new \InvalidArgumentException('Expected an unsigned 64-bit decimal identifier.');
        }
    }

    public static function compare(string $a, string $b): int
    {
        return (strlen($a) <=> strlen($b)) ?: strcmp($a, $b);
    }
}
