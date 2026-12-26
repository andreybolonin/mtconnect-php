<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use ModernERP\MTConnect\AgentException;
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\Cursor;
use ModernERP\MTConnect\Format;
use ModernERP\MTConnect\RetryPolicy;
use ModernERP\MTConnect\SequenceException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
}

function containerAction(string $action): void
{
    $id = getenv('AGENT_ID');
    if (!$id || !preg_match('/^[0-9a-f]{64}$/D', $id)) {
        throw new RuntimeException('Run tests/agent/run.sh');
    }
    exec('docker '.escapeshellarg($action).' '.$id, $output, $status);
    if (0 !== $status) {
        throw new RuntimeException('Docker '.$action.' failed');
    }
}

$url = getenv('AGENT_URL');
if (!$url || !preg_match('#^http://127\.0\.0\.1:\d+$#D', $url)) {
    throw new RuntimeException('Run tests/agent/run.sh');
}
$http = new GuzzleHttp\Client(['timeout' => 1, 'allow_redirects' => false, 'proxy' => '']);
$factory = new HttpFactory();
$format = getenv('AGENT_JSON') ? Format::JSON : Format::XML;
$client = new Client($url, $http, $factory, retry: new RetryPolicy(8, 100, 500), format: $format);
check(in_array('test-mill', array_column($client->probe(), 'uuid'), true), 'probe finds Mill');
$before = $client->current()->cursor;
check(32 === $before->bufferSize, 'agent reports a 32-event buffer');
$http->put($url.'/Mill', ['query' => ['speed' => 123, 'temp' => 'FAULT|E1|||Hot']]);
$page = $client->resume($before);
check('123' === ($page->forItem('speed')[0]->value ?? null), 'sample resumes from current');
if (Format::JSON === $format) {
    $reference = (new Client($url, $http, $factory))->resume($before);
    check($page->cursor == $reference->cursor && $page->forItem('speed') == $reference->forItem('speed') && $page->forItem('temp') == $reference->forItem('temp'), 'JSON and XML agree on sample, fault and cursor');
}
check('Fault' === ($page->forItem('temp')[0]->element ?? null), 'condition is preserved');
try {
    $client->resume(new Cursor($before->instanceId, $before->nextSequence), 100);
    throw new RuntimeException('Expected count rejection');
} catch (AgentException $e) {
    check('count' === $e->parameter, 'oversized count is not reported as data loss');
}
$http->put($url.'/Mill', ['query' => ['speed' => 124]]);
containerAction('pause');
$delays = [];
$recovering = new Client($url, $http, $factory, retry: new RetryPolicy(sleep: static function (int $ms) use (&$delays): void {
    if (!$delays) {
        containerAction('unpause');
    }
    $delays[] = $ms;
    usleep($ms * 1000);
}), format: $format);
$recovered = $recovering->resume($page->cursor);
check([] !== $delays && '124' === ($recovered->forItem('speed')[0]->value ?? null), 'timeout and recovery at the same cursor');
foreach (range(201, 240) as $speed) {
    $http->put($url.'/Mill', ['query' => ['speed' => $speed]]);
}
try {
    $client->resume($recovered->cursor);
    throw new RuntimeException('Expected buffer loss');
} catch (SequenceException $e) {
    check($e->getPrevious() instanceof AgentException, 'expired cursor detected after actual buffer rollover');
}
$baseline = $client->current();
check('240' === ($baseline->forItem('speed')[0]->value ?? null), 'explicit baseline after gap');
containerAction('restart');
$reset = $client->current();
check($reset->cursor->instanceId !== $before->instanceId, 'restart changed instanceId');
try {
    $client->resume($before);
    throw new RuntimeException('Expected restart detection');
} catch (SequenceException $e) {
    check('Agent instance changed.' === $e->getMessage(), 'old cursor rejected even within the new buffer');
}

$toolXml = '<CuttingTool assetId="T-42" serialNumber="0042" toolId="D10"><CuttingToolLifeCycle>
    <CutterStatus><Status>AVAILABLE</Status></CutterStatus>
    <ToolLife type="MINUTES" countDirection="DOWN" initial="100">85</ToolLife>
    </CuttingToolLifeCycle></CuttingTool>';
$http->put($url.'/Mill/assets/T-42', ['body' => $toolXml, 'headers' => ['Content-Type' => 'application/xml']]);
check(in_array('T-42', array_column($client->assets('CuttingTool', 10), 'assetId'), true), 'tool listed by type');
$tool = $client->asset('T-42');
check('0042' === ($tool->attributes['serialNumber'] ?? null) && '85' === ($tool->toolLife[0]->value ?? null), 'tool serial number and life');

$streamHttp = new GuzzleHttp\Client(['stream' => true, 'timeout' => 5, 'read_timeout' => 4, 'allow_redirects' => false, 'proxy' => '']);
$live = new Client($url, $streamHttp, $factory, format: $format);
$checkpoint = $client->current()->cursor;
$http->put($url.'/Mill', ['query' => ['speed' => 301]]);
$events = $live->streamSample($checkpoint, heartbeat: 1000);
check('301' === ($events->current()->forItem('speed')[0]->value ?? null), 'stream delivers first value');
$http->put($url.'/Mill', ['query' => ['speed' => 302]]);
for ($i = 0; $i < 10; ++$i) {
    $events->next();
    if ($events->current()->observations) {
        break;
    }
}
check('302' === ($events->current()->forItem('speed')[0]->value ?? null), 'same stream delivers update');
$events->next();
check([] === $events->current()->observations, 'idle heartbeat');
unset($events);
$snapshots = $live->streamCurrent(100);
check('302' === ($snapshots->current()->forItem('speed')[0]->value ?? null), 'streaming current snapshot');
unset($snapshots);

$checkpoint = $client->current()->cursor;
$http->put($url.'/Mill', ['query' => ['speed' => 303]]);
$retries = 0;
$resilient = new Client($url, $streamHttp, $factory, retry: new RetryPolicy(maxAttempts: 2, sleep: static function (int $ms) use (&$retries, $url, $http): void {
    ++$retries;
    containerAction('unpause');
    $http->put($url.'/Mill', ['query' => ['speed' => 304]]);
}), format: $format);
$events = $resilient->streamSample($checkpoint, heartbeat: 1000);
check('303' === ($events->current()->forItem('speed')[0]->value ?? null), 'stream before interruption');
containerAction('pause');
$events->next();
check(1 === $retries && '304' === ($events->current()->forItem('speed')[0]->value ?? null), 'stream reconnects from last delivered sequence');
unset($events);
