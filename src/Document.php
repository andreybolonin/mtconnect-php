<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

/** @internal */
interface Document
{
    /** @return list<Device> */
    public function devices(): array;

    /** @return list<Asset> */
    public function assets(): array;

    public function streams(): Batch;
}
