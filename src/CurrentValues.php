<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

/** Scalar projection for polling an existing /current URL with a custom transport. */
final readonly class CurrentValues
{
    /** @param array<array-key, string|null> $values */
    private function __construct(private array $values)
    {
    }

    public static function fromXml(string $xml, int $maxBytes = 4194304): self
    {
        if (strlen($xml) > $maxBytes) {
            throw new \LengthException('Agent response exceeds maxBytes.');
        }
        $root = Xml::root($xml, 200);
        if ('MTConnectStreams' !== $root->localName) {
            throw new \UnexpectedValueException('Expected MTConnectStreams.');
        }

        $values = [];
        foreach ($root->getElementsByTagName('*') as $node) {
            if (!in_array($node->parentNode?->localName, ['Samples', 'Events'], true)) {
                continue;
            }
            $id = $node->getAttribute('dataItemId');
            if ('' === $id) {
                continue;
            }
            $value = trim($node->textContent);
            $values[$id] = array_key_exists($id, $values) || $node->childElementCount || '' === $value || 'UNAVAILABLE' === $value ? null : $value;
        }

        return new self($values);
    }

    public static function fromJson(string $json, int $maxBytes = 4194304): self
    {
        if (strlen($json) > $maxBytes) {
            throw new \LengthException('Agent response exceeds maxBytes.');
        }
        $values = [];
        foreach (Json::decode($json, 200)->observations() as [, , $category, , $item]) {
            $id = $item->dataItemId ?? null;
            if ('CONDITION' === $category || !is_string($id) || '' === $id) {
                continue;
            }
            $value = is_scalar($item->value ?? null) ? Json::scalar($item->value) : '';
            $values[$id] = array_key_exists($id, $values) || '' === $value || 'UNAVAILABLE' === $value ? null : $value;
        }

        return new self($values);
    }

    public function value(string $dataItemId): string
    {
        return $this->values[$dataItemId] ?? throw new \UnexpectedValueException('Expected a unique, available scalar observation.');
    }
}
