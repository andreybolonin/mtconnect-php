<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

use Psr\Http\Message\StreamInterface;

/** @internal MTConnect multipart/mixed on an already dechunked HTTP response. */
final class Multipart
{
    public function __construct(private readonly StreamInterface $body, private readonly int $maxBytes)
    {
    }

    /** @return \Generator<int,string> */
    public function parts(string $contentType): \Generator
    {
        if (!preg_match('~^multipart/mixed\s*;~i', $contentType)
            || !preg_match('~;\s*boundary\s*=\s*("[^"]+"|[^;\s]+)\s*(?:;|$)~i', $contentType, $match)) {
            throw new \UnexpectedValueException('Expected multipart/mixed with a boundary.');
        }
        $boundary = trim($match[1], '"');
        if (!preg_match("~^[a-zA-Z0-9'()+_,./:=? -]{1,70}$~D", $boundary)) {
            throw new \UnexpectedValueException('Invalid multipart boundary.');
        }
        $delimiter = '--'.$boundary;
        while (true) {
            $line = $this->line($delimiter.'--');
            if ('' === $line) {
                $line = $this->line($delimiter.'--');
            }
            if ($line === $delimiter.'--') {
                return;
            }
            if ($line !== $delimiter) {
                throw new \UnexpectedValueException('Invalid part delimiter.');
            }
            $headers = [];
            $remaining = 8192;
            while ('' !== ($line = $this->line())) {
                $remaining -= strlen($line) + 2;
                if ($remaining < 0 || !str_contains($line, ':')) {
                    throw new \UnexpectedValueException('Invalid part headers.');
                }
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                if (isset($headers[$name])) {
                    throw new \UnexpectedValueException('Duplicate part header.');
                }
                $headers[$name] = trim($value);
            }
            $size = $headers['content-length'] ?? '';
            if (!preg_match('/^[1-9][0-9]*$/D', $size)) {
                throw new \UnexpectedValueException('Invalid part length.');
            }
            if ((int) $size > $this->maxBytes) {
                throw new \LengthException('Agent part exceeds maxBytes.');
            }
            $part = '';
            $length = (int) $size;
            while (strlen($part) < $length) {
                $part .= $this->read(min(65536, $length - strlen($part)));
            }
            yield $part;
        }
    }

    private function line(?string $closing = null): string
    {
        $line = '';
        // Blocking transports can wait for the full requested length across heartbeats.
        while (!str_ends_with($line, "\r\n")) {
            if (strlen($line) >= 8192) {
                throw new \LengthException('Part header line too long.');
            }
            $chunk = $this->read(1, $line === $closing);
            if ('' === $chunk) {
                return $line;
            }
            $line .= $chunk;
        }

        return substr($line, 0, -2);
    }

    private function read(int $length, bool $allowEof = false): string
    {
        try {
            $chunk = $this->body->read($length);
        } catch (\RuntimeException $e) {
            throw new ReadException('Failed to read agent stream.', previous: $e);
        }
        if ('' === $chunk && (!$allowEof || !$this->body->eof())) {
            throw new ReadException('Agent stream interrupted.');
        }

        return $chunk;
    }
}
