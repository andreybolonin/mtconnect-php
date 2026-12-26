<?php

declare(strict_types=1);

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use ModernERP\MTConnect\Asset;
use ModernERP\MTConnect\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssetTest extends TestCase
{
    private const TOOL = '<CuttingTool assetId="A:1" serialNumber="001" deviceUuid="test-mill" toolId="D10">
        <CuttingToolLifeCycle><CutterStatus><Status>AVAILABLE</Status><Status>NEW</Status></CutterStatus>
        <ToolLife type="MINUTES" countDirection="DOWN" initial="100" warning="10">88.50</ToolLife>
        <ToolLife type="PART_COUNT" countDirection="UP">0</ToolLife></CuttingToolLifeCycle></CuttingTool>';

    private static function document(string $body): string
    {
        return '<MTConnectAssets xmlns="urn:mtconnect.org:MTConnectAssets:2.0"><Assets>'.$body.'</Assets></MTConnectAssets>';
    }

    private function client(MockHandler $handler): Client
    {
        return new Client('https://factory.example/line/', new GuzzleHttp\Client(['handler' => $handler]), new HttpFactory());
    }

    public function testToolLifeAndLookup(): void
    {
        $xml = self::document(self::TOOL);
        $handler = new MockHandler([new Response(200, [], $xml), new Response(200, [], $xml)]);
        $client = $this->client($handler);
        $tools = $client->assets('CuttingTool', 20, true);
        self::assertSame('type=CuttingTool&count=20&removed=true', $handler->getLastRequest()?->getUri()->getQuery());
        $tool = $client->asset('A:1');
        self::assertSame('/line/assets/A%3A1', $handler->getLastRequest()->getUri()->getPath());
        self::assertEquals([$tool], $tools);
        self::assertSame('001', $tool->attributes['serialNumber']);
        self::assertFalse($tool->removed);
        self::assertSame(['AVAILABLE', 'NEW'], $tool->statuses);
        self::assertSame('88.50', $tool->toolLife[0]->value);
        self::assertSame('DOWN', $tool->toolLife[0]->countDirection);
        self::assertSame('10', $tool->toolLife[0]->attributes['warning']);
        self::assertSame('0', $tool->toolLife[1]->value);
    }

    public function testTombstonesAndEmptyCollections(): void
    {
        self::assertSame([], Asset::fromXml(self::document('')));
        $asset = Asset::fromXml(self::document('<Fixture assetId="F" removed="true"/>'))[0];
        self::assertTrue($asset->removed);
        self::assertSame('Fixture', $asset->type);
        self::assertSame([], $asset->toolLife);
    }

    public function testUnexpectedIdentity(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->client(new MockHandler([new Response(200, [], self::document(self::TOOL))]))->asset('B');
    }

    public function testRejectPathTraversal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client(new MockHandler())->asset('../current');
    }

    /** @return iterable<string,array{string}> */
    public static function invalid(): iterable
    {
        yield 'duplicate' => [self::document(self::TOOL.self::TOOL)];
        yield 'missing id' => [self::document('<CuttingTool/>')];
        yield 'wrong document' => ['<MTConnectStreams/>'];
        yield 'unsafe' => ['<!DOCTYPE MTConnectAssets>'.self::document('')];
        yield 'bad removed' => [self::document('<Fixture assetId="F" removed="maybe"/>')];
    }

    #[DataProvider('invalid')]
    public function testInvalidDocument(string $xml): void
    {
        $this->expectException(UnexpectedValueException::class);
        Asset::fromXml($xml);
    }
}
