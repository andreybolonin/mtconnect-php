<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class DataItem
{
    /** @param array<string,string> $attributes */
    public function __construct(public string $id, public string $category, public string $type, public array $attributes)
    {
    }
}
