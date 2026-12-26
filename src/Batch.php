<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class Batch
{
    /** @param list<Observation> $observations */
    public function __construct(public Cursor $cursor, public string $firstSequence, public string $lastSequence, public array $observations)
    {
    }

    /** @return list<Observation> */
    public function forItem(string $id, ?string $deviceUuid = null): array
    {
        return array_values(array_filter($this->observations, static fn (Observation $row): bool => $row->dataItemId === $id && (null === $deviceUuid || $row->deviceUuid === $deviceUuid)));
    }
}
