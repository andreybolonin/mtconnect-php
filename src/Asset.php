<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

final readonly class Asset
{
    /**
     * @param array<string,string> $attributes
     * @param list<string>         $statuses
     * @param list<ToolLife>       $toolLife
     */
    public function __construct(
        public string $assetId,
        public string $type,
        public bool $removed,
        public array $attributes,
        public array $statuses,
        public array $toolLife,
    ) {
    }

    /** @return list<self> */
    public static function fromXml(string $xml, int $maxBytes = 4194304): array
    {
        if (strlen($xml) > $maxBytes) {
            throw new \LengthException('Agent response exceeds maxBytes.');
        }

        return Format::XML->decode($xml, 200)->assets();
    }

    /** @return list<self> */
    public static function fromJson(string $json, int $maxBytes = 4194304): array
    {
        if (strlen($json) > $maxBytes) {
            throw new \LengthException('Agent response exceeds maxBytes.');
        }

        return Json::decode($json, 200)->assets();
    }
}
