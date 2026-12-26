<?php

declare(strict_types=1);

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use ModernERP\MTConnect\AgentException;
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\Cursor;
use ModernERP\MTConnect\SequenceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private MockHandler $http;

    private function client(string $xml, int $status = 200, int $maxBytes = 4096): Client
    {
        $this->http = new MockHandler([new Response($status, [], $xml)]);

        return new Client('https://factory.example/line/', new GuzzleHttp\Client(['handler' => $this->http]), new HttpFactory(), $maxBytes);
    }

    private static function streams(string $content = ''): string
    {
        return '<MTConnectStreams xmlns="urn:mtconnect.org:MTConnectStreams:2.0"><Header instanceId="20" firstSequence="4" lastSequence="9" nextSequence="10"/><Streams><DeviceStream uuid="CNC"><ComponentStream componentId="ctl">'.$content.'</ComponentStream></DeviceStream></Streams></MTConnectStreams>';
    }

    public function testProbeFindsNestedItems(): void
    {
        $xml = '<MTConnectDevices xmlns="urn:mtconnect.org:MTConnectDevices:2.0"><Devices><Device name="Lathe" id="M1" uuid="ABC"><Components><Controller><DataItems><DataItem id="x" category="SAMPLE" type="POSITION" units="MILLIMETER"/></DataItems></Controller></Components></Device></Devices></MTConnectDevices>';
        $devices = $this->client($xml)->probe();
        self::assertSame('ABC', $devices[0]->uuid);
        self::assertSame('MILLIMETER', $devices[0]->dataItems[0]->attributes['units']);
        self::assertSame('/line/probe', $this->http->getLastRequest()?->getUri()->getPath());
    }

    public function testCurrentPreservesConditionsAndOrder(): void
    {
        $xml = self::streams('<Samples><Position sequence="9" timestamp="2026-01-01T10:00:00Z" dataItemId="x">0</Position></Samples>
            <Events><Execution sequence="6" timestamp="2026-01-01T09:00:00Z" dataItemId="run">UNAVAILABLE</Execution></Events>
            <Condition><Fault nativeCode="E2" sequence="7" timestamp="2026-01-01T09:01:00Z" dataItemId="err">Coolant</Fault><Warning sequence="8" timestamp="2026-01-01T09:02:00Z" dataItemId="err">Heat</Warning></Condition>');
        $batch = $this->client($xml)->current();
        self::assertSame('10', $batch->cursor->nextSequence);
        self::assertTrue($batch->observations[0]->isUnavailable());
        self::assertCount(2, $batch->forItem('err', 'CNC'));
        self::assertSame('E2', $batch->forItem('err')[0]->attributes['nativeCode']);
        self::assertSame('0', $batch->forItem('x')[0]->value);
        self::assertFalse($batch->forItem('x')[0]->isUnavailable());
        self::assertSame([], $batch->forItem('x', 'other'));
    }

    public function testEmptyPageKeepsCursor(): void
    {
        $cursor = new Cursor('20', '10');
        $batch = $this->client(self::streams())->resume($cursor, 15);
        self::assertSame('https://factory.example/line/sample?from=10&count=15', (string) $this->http->getLastRequest()?->getUri());
        self::assertEquals($cursor, $batch->cursor);
        self::assertSame([], $batch->observations);
    }

    public function testResumeRequiresCompletePage(): void
    {
        $xml = self::streams('<Events><Execution sequence="9" timestamp="2026-01-01T10:00:00Z" dataItemId="run">ACTIVE</Execution></Events>');
        $batch = $this->client($xml)->resume(new Cursor('20', '9'));
        self::assertSame('10', $batch->cursor->nextSequence);
        $this->expectException(SequenceException::class);
        $this->client($xml)->resume(new Cursor('20', '8'));
    }

    public function testMissingTailCannotAdvanceCursor(): void
    {
        $this->expectException(SequenceException::class);
        $this->client(self::streams())->resume(new Cursor('20', '9'));
    }

    public function testUnsignedSequenceIsNotRounded(): void
    {
        $max = '18446744073709551615';
        $xml = str_replace('nextSequence="10"', 'nextSequence="'.$max.'"', self::streams());
        self::assertSame($max, $this->client($xml)->sample($max)->cursor->nextSequence);
        self::assertStringContainsString('from='.$max, (string) $this->http->getLastRequest()?->getUri());
        $this->expectException(InvalidArgumentException::class);
        new Cursor('20', '18446744073709551616');
    }

    /** @return iterable<string,array{string,string}> */
    public static function badCursors(): iterable
    {
        yield 'agent restart' => ['19', '10'];
        yield 'buffer rolled over' => ['20', '3'];
        yield 'cursor moved back' => ['20', '11'];
    }

    #[DataProvider('badCursors')]
    public function testLostContinuity(string $instance, string $sequence): void
    {
        $this->expectException(SequenceException::class);
        $this->client(self::streams())->resume(new Cursor($instance, $sequence));
    }

    public function testAgentError(): void
    {
        $xml = '<MTConnectError><Errors><Error errorCode="INVALID_REQUEST">Invalid</Error></Errors></MTConnectError>';
        try {
            $this->client($xml, 400)->current();
            self::fail('Expected MTConnectError');
        } catch (AgentException $e) {
            self::assertSame(400, $e->httpStatus);
            self::assertSame('INVALID_REQUEST', $e->errorCode);
        }
    }

    public function testOutOfRangeRequiresExplicitRecovery(): void
    {
        $xml = '<MTConnectError><Errors><OutOfRange errorCode="OUT_OF_RANGE"><ErrorMessage>Expired</ErrorMessage></OutOfRange></Errors></MTConnectError>';
        $this->expectException(SequenceException::class);
        $this->client($xml, 400)->resume(new Cursor('20', '1'));
    }

    public function testSizeLimit(): void
    {
        $this->expectException(LengthException::class);
        $this->client(self::streams(), 200, 16)->current();
    }

    /** @return iterable<array{string}> */
    public static function invalidXml(): iterable
    {
        yield ['<!DOCTYPE MTConnectStreams>'.self::streams()];
        yield ['<html/>'];
        yield ['<MTConnectStreams>'];
        yield [self::streams('<Events><Execution/></Events>')];
        yield [str_replace('firstSequence="4"', 'firstSequence="NaN"', self::streams())];
    }

    #[DataProvider('invalidXml')]
    public function testRejectMalformedResponse(string $xml): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->client($xml)->current();
    }
}
