<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class ToolLife
{
    /** @param array<string,string> $attributes */
    public function __construct(
        public string $type,
        public string $countDirection,
        public string $value,
        public array $attributes,
    ) {
    }
}
