<?php

declare(strict_types=1);

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use ModernERP\MTConnect\Asset;
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\CurrentValues;
use ModernERP\MTConnect\Cursor;
use ModernERP\MTConnect\Format;
use ModernERP\MTConnect\SequenceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonTest extends TestCase
{
    private const PAGE = <<<'JSON'
    {"MTConnectStreams":{"jsonVersion":2,
      "Header":{"instanceId":10,"firstSequence":1,"lastSequence":18446744073709551614,"nextSequence":18446744073709551615},
      "Streams":{"DeviceStream":[{"uuid":"mill","ComponentStream":[{"componentId":"ctl",
        "Samples":{"Speed":[{"dataItemId":"rpm","timestamp":"T","sequence":18446744073709551614,"value":0}]},
        "Events":{"Enabled":[{"dataItemId":"on","timestamp":"T","sequence":18446744073709551613,"value":false}]}
      }]}]}}}
    JSON;

    private function client(MockHandler $handler): Client
    {
        return new Client('https://agent.example', new GuzzleHttp\Client(['handler' => $handler]), new HttpFactory(), format: Format::JSON);
    }

    public function testGroupedReadingsSortedWithoutIntegerOverflow(): void
    {
        $handler = new MockHandler([new Response(200, [], self::PAGE)]);
        $batch = $this->client($handler)->resume(new Cursor('10', '18446744073709551613'));
        self::assertSame('application/json', $handler->getLastRequest()?->getHeaderLine('Accept'));
        self::assertSame('18446744073709551615', $batch->cursor->nextSequence);
        self::assertSame(['false', '0'], array_column($batch->observations, 'value'));
        self::assertSame('0', CurrentValues::fromJson(self::PAGE)->value('rpm'));
    }

    public function testLegacyProjectionAndStructuredReadings(): void
    {
        $page = '{"MTConnectStreams":{"jsonVersion":1,"Header":{"instanceId":1,"firstSequence":1,"lastSequence":1,"nextSequence":2},"Streams":[{"DeviceStream":{"uuid":"mill","ComponentStreams":[{"ComponentStream":{"componentId":"c","Events":[{"VariableDataSet":{"dataItemId":"data","sequence":1,"timestamp":"T","value":{"x":2}}}]}}]}}]}}';
        $row = $this->client(new MockHandler([new Response(200, [], $page)]))->current()->observations[0];
        self::assertNull($row->structuredXml);
        $structured = json_decode((string) $row->structuredJson, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($structured);
        self::assertSame(['x' => 2], $structured['value']);
        $this->expectException(UnexpectedValueException::class);
        CurrentValues::fromJson($page)->value('data');
    }

    public function testDuplicateProjectionWithoutHeader(): void
    {
        $json = '{"MTConnectStreams":{"Streams":{"DeviceStream":[{"ComponentStream":[{"Events":{"Mode":[{"dataItemId":"x","value":"RUN"},{"dataItemId":"x","value":"STOP"}]}}]}]}}}';
        $values = CurrentValues::fromJson($json);
        $this->expectException(UnexpectedValueException::class);
        $values->value('x');
    }

    public function testToolLifeHasSameProjectionAsXml(): void
    {
        $xml = '<MTConnectAssets><Assets><CuttingTool assetId="A" serialNumber="007"><CuttingToolLifeCycle><CutterStatus><Status>NEW</Status></CutterStatus><ToolLife type="MINUTES" countDirection="DOWN">0</ToolLife></CuttingToolLifeCycle></CuttingTool></Assets></MTConnectAssets>';
        $json = '{"MTConnectAssets":{"Assets":{"CuttingTool":[{"assetId":"A","serialNumber":"007","CuttingToolLifeCycle":{"CutterStatus":{"Status":[{"value":"NEW"}]},"ToolLife":[{"type":"MINUTES","countDirection":"DOWN","value":0}]}}]}}}';
        self::assertEquals(Asset::fromXml($xml), Asset::fromJson($json));
    }

    public function testNestedProbe(): void
    {
        $json = '{"MTConnectDevices":{"Devices":{"Device":[{"uuid":"U","name":"mill","id":"M","Components":{"Controller":[{"DataItems":{"DataItem":[{"category":"EVENT","id":"run","type":"EXECUTION"}]}}]}}]}}}';
        $devices = $this->client(new MockHandler([new Response(200, [], $json)]))->probe();
        self::assertSame('run', $devices[0]->dataItems[0]->id);
    }

    public function testSequenceError(): void
    {
        $json = '{"MTConnectError":{"Errors":[{"Error":{"errorCode":"OUT_OF_RANGE","value":"from expired"}}]}}';
        $this->expectException(SequenceException::class);
        $this->client(new MockHandler([new Response(400, [], $json)]))->resume(new Cursor('1', '2'));
    }

    public function testSizeLimit(): void
    {
        $this->expectException(LengthException::class);
        CurrentValues::fromJson(self::PAGE, 20);
    }

    /** @return iterable<string,array{string}> */
    public static function invalid(): iterable
    {
        yield 'malformed' => ['{'];
        yield 'wrong format' => ['<MTConnectStreams/>'];
        yield 'unknown version' => [str_replace('"jsonVersion":2', '"jsonVersion":3', self::PAGE)];
        yield 'fractional id' => [str_replace('"instanceId":10', '"instanceId":1.1', self::PAGE)];
        yield 'invalid group' => [str_replace('"Samples":{', '"Samples":{"Bad":false,', self::PAGE)];
        yield 'multiple roots' => [str_replace('{"MTConnectStreams":', '{"MTConnectAssets":{},"MTConnectStreams":', self::PAGE)];
    }

    #[DataProvider('invalid')]
    public function testInvalidDocument(string $json): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->client(new MockHandler([new Response(200, [], $json)]))->current();
    }
}
