<?php

declare(strict_types=1);

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\Cursor;
use ModernERP\MTConnect\ReadException;
use ModernERP\MTConnect\RetryPolicy;
use ModernERP\MTConnect\SequenceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StreamingTest extends TestCase
{
    private const HEADERS = ['Content-Type' => 'multipart/mixed; boundary="test"'];
    private const END = "--test--\r\n";
    private const PAGE = '<MTConnectStreams><Header instanceId="4" firstSequence="1" lastSequence="2" nextSequence="3"/><Streams><DeviceStream uuid="CNC"><ComponentStream componentId="ctl"><Events><Execution sequence="2" dataItemId="x" timestamp="2026-01-01T10:00:00Z">Работа</Execution></Events></ComponentStream></DeviceStream></Streams></MTConnectStreams>';

    private static function part(string $xml): string
    {
        return "--test\r\nContent-Type: application/xml\r\ncontent-length: ".strlen($xml)."\r\n\r\n".$xml."\r\n";
    }

    private function client(MockHandler $handler, int $limit = 4096, ?RetryPolicy $retry = null): Client
    {
        return new Client('https://agent.example', new GuzzleHttp\Client(['handler' => $handler]), new HttpFactory(), $limit, $retry);
    }

    public function testFragmentedSnapshotsAreLazyAndBoundedPerPart(): void
    {
        $part = self::part(self::PAGE);
        $source = Utils::streamFor($part.$part.self::END);
        $body = FnStream::decorate($source, ['read' => static fn (int $length): string => $source->read(min(3, $length))]);
        $handler = new MockHandler([new Response(200, self::HEADERS, $body)]);
        $stream = $this->client($handler, strlen(self::PAGE))->streamCurrent(250);
        self::assertCount(1, $handler);
        self::assertSame('Работа', $stream->current()->observations[0]->value);
        self::assertLessThanOrEqual(strlen($part), $source->tell());
        self::assertSame('https://agent.example/current?interval=250', (string) $handler->getLastRequest()?->getUri());
        $stream->next();
        self::assertTrue($stream->valid());
        $stream->next();
        self::assertFalse($stream->valid());
        self::assertFalse($source->isReadable());
    }

    public function testInterruptedPartResumesWithoutReplay(): void
    {
        $second = str_replace(['sequence="2"', 'nextSequence="3"', 'lastSequence="2"'], ['sequence="3"', 'nextSequence="4"', 'lastSequence="3"'], self::PAGE);
        $handler = new MockHandler([
            new Response(200, self::HEADERS, self::part(self::PAGE).substr(self::part($second), 0, -20)),
            new Response(200, self::HEADERS, self::part($second).self::END),
        ]);
        $stream = $this->client($handler, retry: new RetryPolicy(2, 1))->streamSample(new Cursor('4', '2', 8), 50, 2000, 100);
        self::assertSame('2', $stream->current()->observations[0]->sequence);
        self::assertSame('from=2&count=8&interval=50&heartbeat=2000', $handler->getLastRequest()?->getUri()->getQuery());
        $stream->next();
        self::assertSame('3', $stream->current()->observations[0]->sequence);
        self::assertStringStartsWith('from=3&', $handler->getLastRequest()->getUri()->getQuery());
        $stream->next();
        self::assertFalse($stream->valid());
    }

    public function testClosingBoundaryWithoutTrailingNewline(): void
    {
        $response = new Response(200, self::HEADERS, self::part(self::PAGE).'--test--');
        $stream = $this->client(new MockHandler([$response]))->streamCurrent();
        self::assertSame(1, iterator_count($stream));
        self::assertFalse($response->getBody()->isReadable());
    }

    public function testReleaseClosesOpenStream(): void
    {
        $response = new Response(200, self::HEADERS, self::part(self::PAGE));
        $stream = $this->client(new MockHandler([$response]))->streamSample(new Cursor('4', '2'));
        $stream->current();
        unset($stream);
        self::assertFalse($response->getBody()->isReadable());
    }

    /** @return iterable<string,array{string,class-string<Throwable>}> */
    public static function invalid(): iterable
    {
        yield 'oversize' => ["--test\r\nContent-Length: 4097\r\n\r\n", LengthException::class];
        yield 'missing length' => ["--test\r\n\r\n", UnexpectedValueException::class];
        yield 'duplicate length' => ["--test\r\nContent-Length: 1\r\nContent-length: 2\r\n\r\n", UnexpectedValueException::class];
        yield 'truncated' => ["--test\r\nContent-Length: 100\r\n\r\n<", ReadException::class];
        yield 'invalid XML' => [self::part('<bad>'), UnexpectedValueException::class];
        yield 'new instance' => [self::part(str_replace('instanceId="4"', 'instanceId="5"', self::PAGE)), SequenceException::class];
        yield 'gap' => [self::part(str_replace('sequence="2"', 'sequence="3"', self::PAGE)), SequenceException::class];
        yield 'agent error' => [self::part('<MTConnectError><Errors><Error errorCode="OUT_OF_RANGE">from expired</Error></Errors></MTConnectError>'), SequenceException::class];
    }

    /** @param class-string<Throwable> $exception */
    #[DataProvider('invalid')]
    public function testRejectsBrokenStream(string $data, string $exception): void
    {
        $response = new Response(200, self::HEADERS, $data);
        $this->expectException($exception);
        try {
            $this->client(new MockHandler([$response]))->streamSample(new Cursor('4', '2'))->current();
        } finally {
            self::assertFalse($response->getBody()->isReadable());
        }
    }
}
