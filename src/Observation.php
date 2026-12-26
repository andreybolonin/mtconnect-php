<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class Observation
{
    /** @param array<string,string> $attributes */
    public function __construct(public string $deviceUuid, public string $componentId, public string $dataItemId, public string $category, public string $element, public string $sequence, public string $timestamp, public string $value, public array $attributes, public ?string $structuredXml, public ?string $structuredJson = null)
    {
    }

    public function isUnavailable(): bool
    {
        return 'CONDITION' === $this->category ? 'Unavailable' === $this->element : 'UNAVAILABLE' === $this->value;
    }
}
