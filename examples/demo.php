<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use ModernERP\MTConnect\Client;

require dirname(__DIR__).'/vendor/autoload.php';

$client = new Client($argv[1] ?? 'https://demo.mtconnect.org', new GuzzleHttp\Client(['timeout' => 10, 'allow_redirects' => false]), new HttpFactory());
foreach ($client->probe() as $device) {
    printf("%s (%s) — %d data items\n", $device->name, $device->uuid, count($device->dataItems));
}
$current = $client->current();
printf("Current: %d observations, next %s\n", count($current->observations), $current->cursor->nextSequence);
sleep(1);
$page = $client->resume($current->cursor, 100);
printf("Sample: %d observations, next %s\n", count($page->observations), $page->cursor->nextSequence);
