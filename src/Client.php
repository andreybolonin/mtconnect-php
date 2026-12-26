<?php

declare(strict_types=1);

namespace ModernERP\MTConnect;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;

final readonly class Client
{
    public function __construct(private string $baseUrl, private ClientInterface $http, private RequestFactoryInterface $requests, private int $maxBytes = 4194304, private ?RetryPolicy $retry = null)
    {
        $parts = parse_url($baseUrl);
        if (!$parts || !in_array($parts['scheme'] ?? null, ['http', 'https'], true) || empty($parts['host']) || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) || preg_match('/[\x00-\x20\x7f\\\\]/', $baseUrl) || $maxBytes < 1 || $maxBytes >= PHP_INT_MAX) {
            throw new \InvalidArgumentException('Use an HTTP(S) agent base URL without credentials, query or fragment and a positive response limit.');
        }
    }

    /** @return list<Device> */
    public function probe(): array
    {
        return Xml::devices($this->get('probe'));
    }

    /** @return list<Asset> */
    public function assets(?string $type = null, ?int $count = null, bool $includeRemoved = false): array
    {
        if ((null !== $type && '' === trim($type)) || (null !== $count && $count < 1)) {
            throw new \InvalidArgumentException('Use a nonempty asset type and positive count.');
        }
        $query = http_build_query(['type' => $type, 'count' => $count, 'removed' => $includeRemoved ? 'true' : null], '', '&', PHP_QUERY_RFC3986);

        return Xml::assets($this->get('assets'.('' === $query ? '' : '?'.$query)));
    }

    public function asset(string $assetId): Asset
    {
        if ('' === trim($assetId) || in_array($assetId, ['.', '..'], true) || preg_match('/[\x00-\x1f\x7f\/\\\\;]/', $assetId)) {
            throw new \InvalidArgumentException('Expected a single asset ID.');
        }
        $assets = Xml::assets($this->get('assets/'.rawurlencode($assetId)));
        if (1 !== count($assets) || $assets[0]->assetId !== $assetId) {
            throw new \UnexpectedValueException('Expected exactly the requested asset.');
        }

        return $assets[0];
    }

    public function current(): Batch
    {
        return Xml::streams($this->get('current'));
    }

    public function sample(string|int $from, int $count = 1000): Batch
    {
        Cursor::validate((string) $from);
        if ($count < 1) {
            throw new \InvalidArgumentException('Count must be positive.');
        }

        return Xml::streams($this->get("sample?from=$from&count=$count"));
    }

    public function resume(Cursor $cursor, int $count = 1000): Batch
    {
        try {
            $batch = $this->sample($cursor->nextSequence, min($count, $cursor->bufferSize ?? $count));
        } catch (AgentException $e) {
            if ('OUT_OF_RANGE' !== $e->errorCode || 'count' === $e->parameter) {
                throw $e;
            }
            throw new SequenceException('Cursor outside the agent buffer. Check for lost observations.', previous: $e);
        }
        if ($batch->cursor->instanceId !== $cursor->instanceId) {
            throw new SequenceException('Agent instance changed.');
        }
        if (Cursor::compare($batch->firstSequence, $cursor->nextSequence) > 0 || Cursor::compare($batch->cursor->nextSequence, $cursor->nextSequence) < 0) {
            throw new SequenceException('Cursor outside returned sequence range.');
        }

        // resume() is intentionally strict and only supports unfiltered agent-wide streams.
        $expected = $cursor->nextSequence;
        foreach ($batch->observations as $row) {
            if ($row->sequence !== $expected) {
                throw new SequenceException("Expected sequence $expected, received $row->sequence.");
            }
            $expected = self::successor($expected);
        }
        if ($batch->cursor->nextSequence !== $expected) {
            throw new SequenceException("Incomplete page. Expected nextSequence $expected.");
        }

        return $batch;
    }

    private static function successor(string $number): string
    {
        for ($i = strlen($number) - 1; $i >= 0; --$i) {
            if ('9' !== $number[$i]) {
                $number[$i] = (string) ((int) $number[$i] + 1);

                return $number;
            }
            $number[$i] = '0';
        }

        return '1'.$number;
    }

    private function get(string $path): \DOMElement
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->fetch($path);
            } catch (NetworkExceptionInterface|RequestExceptionInterface|ReadException|AgentException $error) {
                if (null === $this->retry || $attempt >= $this->retry->maxAttempts) {
                    throw $error;
                }
                // Some PSR-18 transports classify CURLE_RECV_ERROR as a request error.
                if ($error instanceof RequestExceptionInterface && !$error instanceof NetworkExceptionInterface) {
                    $context = is_callable([$error, 'getHandlerContext']) ? $error->getHandlerContext() : null;
                    if (!is_array($context) || 56 !== ($context['errno'] ?? null)) {
                        throw $error;
                    }
                }
                if ($error instanceof AgentException && ('HTTP_ERROR' !== $error->errorCode || !in_array($error->httpStatus, [408, 502, 503, 504], true) || $error->hasRetryAfter)) {
                    throw $error;
                }
                $this->retry->wait($attempt);
            }
        }
    }

    private function fetch(string $path): \DOMElement
    {
        $request = $this->requests->createRequest('GET', rtrim($this->baseUrl, '/').'/'.$path)->withHeader('Accept', 'application/xml');
        $response = $this->http->sendRequest($request);
        $stream = $response->getBody();
        $body = '';
        try {
            while (true) {
                $chunk = $stream->read(min(65536, $this->maxBytes - strlen($body) + 1));
                if ('' === $chunk) {
                    if ($stream->eof()) {
                        break;
                    }
                    throw new ReadException('Response stream stalled.');
                }
                $body .= $chunk;
                if (strlen($body) > $this->maxBytes) {
                    throw new \LengthException('Agent response exceeds maxBytes.');
                }
            }
        } catch (\RuntimeException $e) {
            throw new ReadException('Failed to read agent response.', previous: $e);
        } finally {
            $stream->close();
        }

        return Xml::root($body, $response->getStatusCode(), $response->hasHeader('Retry-After'));
    }
}
