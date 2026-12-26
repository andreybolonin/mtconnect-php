<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

/** @internal */
final readonly class Json implements Document
{
    private function __construct(private string $name, private \stdClass $root)
    {
    }

    public static function decode(string $body, int $status, bool $retryAfter = false): self
    {
        try {
            $data = json_decode($body, false, 128, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            if (200 === $status) {
                throw new \UnexpectedValueException('Invalid agent JSON.', previous: $error);
            }
            $data = null;
        }
        if ($data instanceof \stdClass && ($data->MTConnectError ?? null) instanceof \stdClass) {
            foreach (self::entries($data->MTConnectError->Errors ?? null) as $error) {
                $message = $error->ErrorMessage ?? $error->value ?? '';
                $text = $message instanceof \stdClass ? self::attr($message, 'value') : self::scalar($message);
                $query = $error->QueryParameter ?? null;
                $parameter = $query instanceof \stdClass ? self::attr($query, 'name') : (preg_match('/^[\'"]?(count|from)\b/i', $text, $match) ? strtolower($match[1]) : null);
                throw new AgentException(self::attr($error, 'errorCode'), $text, $status, is_string($parameter) ? $parameter : null, $retryAfter);
            }
            throw new \UnexpectedValueException('Empty MTConnectError.');
        }
        if (200 !== $status) {
            throw new AgentException('HTTP_ERROR', "Agent returned HTTP $status", $status, hasRetryAfter: $retryAfter);
        }
        $names = array_values(array_intersect(['MTConnectDevices', 'MTConnectStreams', 'MTConnectAssets'], array_keys((array) $data)));
        if (!$data instanceof \stdClass || 1 !== count($names) || !($data->{$names[0]} instanceof \stdClass)) {
            throw new \UnexpectedValueException('Expected one MTConnect JSON document.');
        }
        $root = $data->{$names[0]};
        if (isset($root->jsonVersion) && !in_array($root->jsonVersion, [1, 2, '1', '2'], true)) {
            throw new \UnexpectedValueException('Unsupported MTConnect JSON version.');
        }

        return new self($names[0], $root);
    }

    public function devices(): array
    {
        $devices = [];
        foreach ($this->collection('Devices') as $type => $device) {
            if (in_array($type, ['Agent', 'Device'], true)) {
                $devices[] = new Device(self::attr($device, 'id'), self::attr($device, 'name'), self::attr($device, 'uuid'), iterator_to_array(self::items($device), false), 'Agent' === $type);
            }
        }

        return $devices;
    }

    /** @return \Generator<int,DataItem> */
    private static function items(\stdClass $node): \Generator
    {
        foreach (self::entries($node->DataItems ?? []) as $name => $item) {
            if ('DataItem' === $name) {
                yield new DataItem(self::attr($item, 'id'), self::attr($item, 'category'), self::attr($item, 'type'), self::attributes($item));
            }
        }
        foreach (self::entries($node->Components ?? []) as $component) {
            yield from self::items($component);
        }
    }

    public function assets(): array
    {
        $assets = [];
        foreach ($this->collection('Assets') as $type => $node) {
            $id = self::attr($node, 'assetId');
            if (isset($assets[$id]) || '' === trim($id)) {
                throw new \UnexpectedValueException('Duplicate or blank asset ID.');
            }
            $removed = match ($node->removed ?? false) {
                true, 'true', '1', 1 => true,
                false, 'false', '0', 0 => false,
                default => throw new \UnexpectedValueException('Invalid removed flag.'),
            };
            $cycle = $node->CuttingToolLifeCycle ?? new \stdClass();
            if (!$cycle instanceof \stdClass || !is_array($cycle->ToolLife ?? [])) {
                throw new \UnexpectedValueException('Invalid tool life cycle.');
            }
            $statuses = $life = [];
            foreach (self::entries($cycle->CutterStatus ?? []) as $name => $status) {
                if ('Status' === $name) {
                    $statuses[] = self::attr($status, 'value');
                }
            }
            foreach ($cycle->ToolLife ?? [] as $counter) {
                if (!$counter instanceof \stdClass) {
                    throw new \UnexpectedValueException('Invalid ToolLife.');
                }
                $life[] = new ToolLife(self::attr($counter, 'type'), self::attr($counter, 'countDirection'), self::attr($counter, 'value'), self::attributes($counter));
            }
            $assets[$id] = new Asset($id, $type, $removed, self::attributes($node), $statuses, $life);
        }

        return array_values($assets);
    }

    public function streams(): Batch
    {
        $header = $this->root->Header ?? null;
        if (!$header instanceof \stdClass) {
            throw new \UnexpectedValueException('Missing stream header.');
        }
        $cursor = new Cursor(self::number($header, 'instanceId'), self::number($header, 'nextSequence'), isset($header->bufferSize) ? (int) self::number($header, 'bufferSize') : null);
        $rows = [];
        foreach ($this->observations() as [$device, $component, $category, $name, $item]) {
            $value = $item->value ?? '';
            $structured = !is_scalar($value);
            $rows[] = new Observation(self::attr($device, 'uuid'), self::attr($component, 'componentId'), self::attr($item, 'dataItemId'), $category, $name, self::number($item, 'sequence'), self::attr($item, 'timestamp'), $structured ? '' : self::scalar($value), self::attributes($item), null, $structured ? json_encode($item, JSON_THROW_ON_ERROR) : null);
        }
        usort($rows, static fn (Observation $a, Observation $b): int => Cursor::compare($a->sequence, $b->sequence));

        return new Batch($cursor, self::number($header, 'firstSequence'), self::number($header, 'lastSequence'), $rows);
    }

    /** @return \Generator<int,array{\stdClass,\stdClass,string,string,\stdClass}> */
    public function observations(): \Generator
    {
        foreach ($this->collection('Streams') as $type => $device) {
            if ('DeviceStream' !== $type) {
                throw new \UnexpectedValueException('Invalid DeviceStream.');
            }
            $components = $device->ComponentStreams ?? (object) ['ComponentStream' => $device->ComponentStream ?? []];
            foreach (self::entries($components) as $kind => $component) {
                if ('ComponentStream' !== $kind) {
                    throw new \UnexpectedValueException('Invalid ComponentStream.');
                }
                foreach (['Samples' => 'SAMPLE', 'Events' => 'EVENT', 'Condition' => 'CONDITION'] as $group => $category) {
                    foreach (self::entries($component->{$group} ?? []) as $name => $item) {
                        yield [$device, $component, $category, $name, $item];
                    }
                }
            }
        }
    }

    /** @return \Generator<string,\stdClass> */
    private function collection(string $name): \Generator
    {
        if ('MTConnect'.$name !== $this->name) {
            throw new \UnexpectedValueException("Expected MTConnect$name.");
        }

        return self::entries($this->root->{$name} ?? null);
    }

    /** @return \Generator<string,\stdClass> */
    private static function entries(mixed $group): \Generator
    {
        // Version 1 wraps each object in a named entry. Version 2 groups arrays by name.
        if (is_array($group)) {
            foreach ($group as $entry) {
                if (!$entry instanceof \stdClass || 1 !== count((array) $entry)) {
                    throw new \UnexpectedValueException('Invalid JSON entry.');
                }
                foreach (get_object_vars($entry) as $name => $value) {
                    if (!is_string($name) || '' === $name || !$value instanceof \stdClass) {
                        throw new \UnexpectedValueException('Expected JSON object.');
                    }
                    yield $name => $value;
                }
            }

            return;
        }
        if (!$group instanceof \stdClass) {
            throw new \UnexpectedValueException('Expected JSON collection.');
        }
        foreach (get_object_vars($group) as $name => $values) {
            if (!is_array($values)) {
                throw new \UnexpectedValueException('Expected grouped JSON array.');
            }
            foreach ($values as $value) {
                if (!is_string($name) || '' === $name || !$value instanceof \stdClass) {
                    throw new \UnexpectedValueException('Expected JSON object.');
                }
                yield $name => $value;
            }
        }
    }

    private static function number(\stdClass $node, string $key): string
    {
        $value = $node->{$key} ?? null;
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException("Invalid $key.");
        }
        try {
            Cursor::validate((string) $value);
        } catch (\InvalidArgumentException $e) {
            throw new \UnexpectedValueException("Invalid $key.", previous: $e);
        }

        return (string) $value;
    }

    private static function attr(\stdClass $node, string $key): string
    {
        $value = self::scalar($node->{$key} ?? null);
        if ('' === $value) {
            throw new \UnexpectedValueException("Empty $key.");
        }

        return $value;
    }

    public static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) && is_finite($value) => json_encode($value, JSON_THROW_ON_ERROR),
            is_string($value), is_int($value) => trim((string) $value),
            default => throw new \UnexpectedValueException('Expected scalar JSON value.'),
        };
    }

    /** @return array<string,string> */
    private static function attributes(\stdClass $node): array
    {
        $result = [];
        foreach (get_object_vars($node) as $key => $value) {
            if (is_string($key) && 'value' !== $key && is_scalar($value)) {
                $result[$key] = self::scalar($value);
            }
        }

        return $result;
    }
}
