<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use ModernERP\MTConnect\AgentException;
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\Cursor;
use ModernERP\MTConnect\RetryPolicy;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    private const PAGE = '<MTConnectStreams><Header instanceId="4" firstSequence="1" lastSequence="2" nextSequence="3" bufferSize="32"/><Streams/></MTConnectStreams>';

    /** @var list<int> */
    private array $delays = [];

    private function client(MockHandler $handler): Client
    {
        return new Client('https://agent.example', new GuzzleHttp\Client(['handler' => $handler]), new HttpFactory(), retry: new RetryPolicy(4, 100, 250, function (int $delay): void {$this->delays[] = $delay; }));
    }

    public function testRetryKeepsCursorAndBoundsDelay(): void
    {
        $handler = new MockHandler([new ConnectException('offline', new Request('GET', '/')), new Response(502), new Response(503), new Response(200, [], self::PAGE)]);
        $cursor = new Cursor('4', '3', 32);
        $batch = $this->client($handler)->resume($cursor);
        self::assertSame([100, 200, 250], $this->delays);
        self::assertSame('from=3&count=32', $handler->getLastRequest()?->getUri()->getQuery());
        self::assertEquals($cursor, $batch->cursor);
    }

    public function testReceiveFailureRetriesButOtherRequestErrorsPropagate(): void
    {
        $request = new Request('GET', '/');
        $reset = new RequestException('reset', $request, null, null, ['errno' => 56]);
        $invalid = new RequestException('invalid', $request);
        $handler = new MockHandler([$reset, new Response(200, [], self::PAGE), $invalid]);
        $client = $this->client($handler);
        $client->current();
        self::assertSame([100], $this->delays);
        $this->expectExceptionObject($invalid);
        $client->current();
    }

    public function testBoundedAttempts(): void
    {
        $handler = new MockHandler(array_map(static fn (): Response => new Response(504), range(1, 5)));
        try {
            $this->client($handler)->current();
            self::fail('Expected failure.');
        } catch (AgentException $e) {
            self::assertSame(504, $e->httpStatus);
            self::assertSame([100, 200, 250], $this->delays);
            self::assertCount(1, $handler);
        }
    }

    public function testExplicitBackoffAndPermanentErrorsReturnImmediately(): void
    {
        foreach ([new Response(401), new Response(503, ['Retry-After' => '60']), new Response(403)] as $response) {
            try {
                $this->client(new MockHandler([$response]))->current();
                self::fail('Expected failure.');
            } catch (AgentException $e) {
                self::assertSame($response->getStatusCode(), $e->httpStatus);
                self::assertSame([], $this->delays);
            }
        }
    }

    public function testCountErrorIsNotAGap(): void
    {
        $xml = '<MTConnectError><Errors><OutOfRange errorCode="OUT_OF_RANGE"><ErrorMessage>Invalid</ErrorMessage><QueryParameter name="count"/></OutOfRange></Errors></MTConnectError>';
        $this->expectException(AgentException::class);
        $this->client(new MockHandler([new Response(400, [], $xml)]))->resume(new Cursor('4', '3'));
    }

    public function testNoRetriesByDefault(): void
    {
        $handler = new MockHandler([new Response(503), new Response(200, [], self::PAGE)]);
        $client = new Client('https://agent.example', new GuzzleHttp\Client(['handler' => $handler]), new HttpFactory());
        $this->expectException(AgentException::class);
        $client->current();
    }
}
