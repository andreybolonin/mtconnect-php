<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

/** @internal */
final readonly class Xml implements Document
{
    public function __construct(private \DOMElement $document)
    {
    }

    public static function root(string $body, int $status, bool $hasRetryAfter = false): \DOMElement
    {
        $doc = new \DOMDocument();
        if ('' === $body || str_contains($body, "\0") || false !== stripos($body, '<!DOCTYPE')
            || !$doc->loadXML($body, LIBXML_NONET | (defined('LIBXML_NO_XXE') ? LIBXML_NO_XXE : 0) | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype || !$doc->documentElement) {
            if (200 !== $status) {
                throw new AgentException('HTTP_ERROR', "Agent returned HTTP $status", $status, hasRetryAfter: $hasRetryAfter);
            }
            throw new \UnexpectedValueException('Invalid or unsafe agent XML.');
        }
        $root = $doc->documentElement;
        if ('MTConnectError' === $root->localName) {
            foreach (self::children(self::one($root, 'Errors')) as $error) {
                $message = self::children($error, 'ErrorMessage')[0] ?? $error;
                $parameter = self::children($error, 'QueryParameter')[0] ?? null;
                $text = trim($message->textContent);
                // Older agents put the rejected parameter only in the error message.
                $name = $parameter?->getAttribute('name') ?? (preg_match('/^[\'"]?(count|from)\b/i', $text, $match) ? strtolower($match[1]) : null);
                throw new AgentException(self::attr($error, 'errorCode'), $text, $status, $name, $hasRetryAfter);
            }
            throw new \UnexpectedValueException('Empty MTConnectError.');
        }
        if (200 !== $status) {
            throw new AgentException('HTTP_ERROR', "Agent returned HTTP $status", $status, hasRetryAfter: $hasRetryAfter);
        }

        return $root;
    }

    /** @return list<Asset> */
    public function assets(): array
    {
        $root = $this->document;
        if ('MTConnectAssets' !== $root->localName) {
            throw new \UnexpectedValueException('Expected MTConnectAssets.');
        }
        $assets = [];
        foreach (self::children(self::one($root, 'Assets'), extensions: true) as $node) {
            $id = self::attr($node, 'assetId');
            if (isset($assets[$id]) || '' === trim($id)) {
                throw new \UnexpectedValueException('Duplicate or blank asset ID.');
            }
            $removed = match ($node->getAttribute('removed')) {
                'true', '1' => true,
                '', 'false', '0' => false,
                default => throw new \UnexpectedValueException('Invalid removed flag.'),
            };
            $statuses = $life = [];
            foreach (self::children($node, 'CuttingToolLifeCycle') as $cycle) {
                foreach (self::children($cycle, 'CutterStatus') as $group) {
                    foreach (self::children($group, 'Status') as $status) {
                        $statuses[] = trim($status->textContent);
                    }
                }
                foreach (self::children($cycle, 'ToolLife') as $item) {
                    $value = trim($item->textContent);
                    if ('' === $value) {
                        throw new \UnexpectedValueException('Missing tool life value.');
                    }
                    $life[] = new ToolLife(self::attr($item, 'type'), self::attr($item, 'countDirection'), $value, self::attributes($item));
                }
            }
            $assets[$id] = new Asset($id, $node->localName ?? $node->tagName, $removed, self::attributes($node), $statuses, $life);
        }

        return array_values($assets);
    }

    /** @return list<Device> */
    public function devices(): array
    {
        $root = $this->document;
        if ('MTConnectDevices' !== $root->localName) {
            throw new \UnexpectedValueException('Expected MTConnectDevices.');
        }
        $devices = [];
        foreach (self::children(self::one($root, 'Devices')) as $device) {
            if (!in_array($device->localName, ['Device', 'Agent'], true)) {
                continue;
            }
            $items = [];
            foreach ($device->getElementsByTagNameNS($root->namespaceURI ?? '', 'DataItem') as $item) {
                if ('DataItems' !== $item->parentNode?->localName) {
                    continue;
                }
                $items[] = new DataItem(self::attr($item, 'id'), self::attr($item, 'category'), self::attr($item, 'type'), self::attributes($item));
            }
            $devices[] = new Device(self::attr($device, 'id'), self::attr($device, 'name'), self::attr($device, 'uuid'), $items, 'Agent' === $device->localName);
        }

        return $devices;
    }

    public function streams(): Batch
    {
        $root = $this->document;
        if ('MTConnectStreams' !== $root->localName) {
            throw new \UnexpectedValueException('Expected MTConnectStreams.');
        }
        $header = self::one($root, 'Header');
        $cursor = new Cursor(self::number($header, 'instanceId'), self::number($header, 'nextSequence'), $header->hasAttribute('bufferSize') ? (int) self::number($header, 'bufferSize') : null);
        $first = self::number($header, 'firstSequence');
        $last = self::number($header, 'lastSequence');
        $observations = [];
        foreach (self::children(self::one($root, 'Streams'), 'DeviceStream') as $device) {
            $uuid = self::attr($device, 'uuid');
            foreach (self::children($device, 'ComponentStream') as $component) {
                $componentId = self::attr($component, 'componentId');
                foreach (['Samples' => 'SAMPLE', 'Events' => 'EVENT', 'Condition' => 'CONDITION'] as $group => $category) {
                    foreach (self::children($component, $group) as $container) {
                        foreach (self::children($container, extensions: true) as $item) {
                            $structured = null;
                            if ($item->childElementCount) {
                                $structured = $item->ownerDocument?->saveXML($item) ?: throw new \UnexpectedValueException('Cannot read structured observation.');
                            }
                            $observations[] = new Observation($uuid, $componentId, self::attr($item, 'dataItemId'), $category, $item->localName ?? $item->tagName, self::number($item, 'sequence'), self::attr($item, 'timestamp'), trim($item->textContent), self::attributes($item), $structured);
                        }
                    }
                }
            }
        }
        usort($observations, static fn (Observation $a, Observation $b): int => Cursor::compare($a->sequence, $b->sequence));

        return new Batch($cursor, $first, $last, $observations);
    }

    /** @return array<string,string> */
    private static function attributes(\DOMElement $node): array
    {
        $attributes = [];
        foreach ($node->attributes as $attr) {
            $attributes[$attr->nodeName] = $attr->value;
        }

        return $attributes;
    }

    private static function attr(\DOMElement $node, string $key): string
    {
        $value = $node->getAttribute($key);
        if ('' === $value) {
            throw new \UnexpectedValueException("Missing $key on ".$node->tagName);
        }

        return $value;
    }

    private static function number(\DOMElement $node, string $key): string
    {
        $value = self::attr($node, $key);
        try {
            Cursor::validate($value);
        } catch (\InvalidArgumentException $e) {
            throw new \UnexpectedValueException("Invalid $key", previous: $e);
        }

        return $value;
    }

    private static function one(\DOMElement $node, string $name): \DOMElement
    {
        $children = self::children($node, $name);
        if (1 !== count($children)) {
            throw new \UnexpectedValueException("Expected one $name element.");
        }

        return $children[0];
    }

    /** @return list<\DOMElement> */
    private static function children(\DOMElement $node, ?string $name = null, bool $extensions = false): array
    {
        $result = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && ($extensions || $child->namespaceURI === $node->namespaceURI) && (null === $name || $name === $child->localName)) {
                $result[] = $child;
            }
        }

        return $result;
    }
}
