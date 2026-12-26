<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class Device
{
    /** @param list<DataItem> $dataItems */
    public function __construct(public string $id, public string $name, public string $uuid, public array $dataItems, public bool $isAgent)
    {
    }
}
