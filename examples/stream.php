<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\Format;
use ModernERP\MTConnect\RetryPolicy;

require dirname(__DIR__).'/vendor/autoload.php';

$url = $argv[1] ?? 'http://127.0.0.1:5000';
$http = new GuzzleHttp\Client(['stream' => true, 'timeout' => 10, 'read_timeout' => 5, 'allow_redirects' => false]);
$format = match ($argv[3] ?? 'xml') {
    'xml' => Format::XML,
    'json' => Format::JSON,
    default => throw new InvalidArgumentException('Choose xml or json.'),
};
$client = new Client($url, $http, new HttpFactory(), retry: new RetryPolicy(), format: $format);
$batches = match ($argv[2] ?? 'sample') {
    'sample' => $client->streamSample($client->current()->cursor, interval: 100, heartbeat: 1000),
    'current' => $client->streamCurrent(interval: 1000),
    default => throw new InvalidArgumentException('Choose sample or current.'),
};
try {
    foreach ($batches as $index => $batch) {
        printf("Instance %s, next %s, observations %d\n", $batch->cursor->instanceId, $batch->cursor->nextSequence, count($batch->observations));
        foreach ($batch->observations as $row) {
            printf("%s %s %s %s\n", $row->sequence, $row->deviceUuid, $row->dataItemId, $row->value);
        }
        if ($index >= 2) {
            break;
        }
    }
} finally {
    unset($batches);
}
