# MTConnect PHP

Read equipment data from an [MTConnect](https://www.mtconnect.org/) agent using PHP 8.4+.
Discover devices, collect the current state of multiple signals in one request, and resume an agent-wide sequence of XML or JSON observations.

The client uses ext-dom, PSR-18 HTTP and PSR-17 request factories. Supply the transport used by your application.

## Install

~~~sh
composer require modernerp/mtconnect
~~~

## Read a machine

The following example uses Guzzle for HTTP and request creation. If you already have a PSR-18 client and a PSR-17 request factory, pass them directly to Client. To run this example as written, install Guzzle separately.

~~~sh
composer require guzzlehttp/guzzle
~~~

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use ModernERP\MTConnect\Client;

require __DIR__.'/vendor/autoload.php';

$client = new Client(
    'https://demo.mtconnect.org',
    new GuzzleHttp\Client(['timeout' => 10, 'allow_redirects' => false]),
    new HttpFactory(),
);

foreach ($client->probe() as $device) {
    if ($device->isAgent) {
        continue;
    }
    foreach ($device->dataItems as $item) {
        echo "$device->name $item->id $item->category $item->type\n";
    }
}

$current = $client->current();
foreach ($current->observations as $row) {
    printf("%s %s %s %s\n", $row->deviceUuid, $row->dataItemId,
        $row->element, $row->isUnavailable() ? 'unavailable' : $row->value);
}
```

Use `$current->forItem('data-item-id', 'device-uuid')` to select matching observations. Multiple conditions can be active for one item. The element name carries the level, such as Fault or Warning. Read native codes from `$row->attributes['nativeCode']` when present. Scalar values, timestamps and unsigned sequence numbers stay as strings. For compound XML values use `structuredXml` instead of flattened text.

## JSON

XML remains the default. Pass Format::JSON to request application/json. The agent chooses the JSON version. The client handles both version 1 (named entries) and version 2 (grouped arrays). A document in the wrong format is rejected.

~~~php
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\Format;

$client = new Client($url, $http, $factory, format: Format::JSON);
$current = $client->current();
$page = $client->resume($current->cursor);
~~~

Probe, assets, current, sample and both streaming methods use the same return types and sequence checks in either format. The client sorts observations by sequence across groups. Unsigned 64-bit sequence identifiers remain decimal strings. JSON numbers are normalized to strings and may lose trailing zeros. For an object or array value, structuredJson contains the re-encoded observation and value is empty.

With your own transport, use CurrentValues::fromJson($body) for scalar readings or Asset::fromJson($body) for an assets response. Both accept the same optional byte limit as their XML counterparts.

## Read tools and other assets

~~~php
$tools = $client->assets(type: 'CuttingTool', count: 100);
foreach ($tools as $tool) {
    foreach ($tool->toolLife as $life) {
        printf("%s %s %s %s\n", $tool->assetId, $life->type, $life->countDirection, $life->value);
    }
}
$asset = $client->asset('T-42');
~~~

Use includeRemoved: true to request removed records too. Check the removed flag before using an asset. Count limits the result, so missing IDs do not prove removal. Store the agent identity alongside assetId. A single lookup rejects a different ID or multiple results.

Asset::fromXml($xml) parses a complete MTConnectAssets document from an existing transport. All assets expose their type and XML attributes. Cutting tools also expose cutter statuses and assembly-level ToolLife counters as strings, including direction and optional limits in attributes. A counter may represent accumulated usage or remaining life. The client does not calculate wear, parse individual cutting edges or update inventory.

## Poll with an existing HTTP transport

Use `ModernERP\\MTConnect\\CurrentValues::fromXml($body)` to parse a current XML response once, then call `$values->value($dataItemId)` for each scalar sample or event. Missing, duplicate, unavailable and structured readings raise UnexpectedValueException for that ID. This projection works without sequence metadata. Use Client for conditions and cursor tracking.

## Collect changes

`current()` gives a snapshot. To start processing subsequent observations, save the cursor alongside the snapshot. On restart, restore the cursor for the same agent, including the optional bufferSize. With this field, resume() caps the requested count to the agent buffer. For older two-field cursors, choose a count within the buffer limit.

```php
use ModernERP\MTConnect\Cursor;
use ModernERP\MTConnect\SequenceException;

$cursor = new Cursor($current->cursor->instanceId, $current->cursor->nextSequence, $current->cursor->bufferSize);
try {
    $page = $client->resume($cursor, count: 500);
    // Persist observations and the new cursor in one transaction.
    // Deduplicate by agent, instanceId and sequence.
    $cursor = $page->cursor;
} catch (SequenceException $gap) {
    // Record a discontinuity. A fresh snapshot cannot restore expired history.
    // After operator or policy approval, start a new baseline with current().
    throw $gap;
}
```

- An empty page with an unchanged cursor is valid. Back off before polling again.
- By default each call makes one attempt. After failure, resume from the last committed cursor.
- `resume()` requires a continuous unfiltered stream. An instance change, expired cursor, missing observation or inconsistent next sequence raises `SequenceException`.
- `sample(from: '123', count: 100)` reads a raw page without enforcing continuity. Agent errors raise `AgentException` with `errorCode` and `httpStatus`.
- Configure authentication, TLS trust, redirects, timeouts and transport-level size limits in your HTTP client. Use a trusted base URL. The parser limits response bodies to 4 MiB by default via `maxBytes`. The transport may buffer data before returning a response.

## Live XML and JSON streams

Use a PSR-18 transport configured to return the response immediately after headers. A buffering transport can wait indefinitely or exhaust memory before the client sees any data. Set the read timeout above the heartbeat or snapshot interval and disable buffering in intermediate proxies. The [runnable example](examples/stream.php) uses the development HTTP transport with streaming enabled.

~~~sh
php examples/stream.php http://127.0.0.1:5000 sample
php examples/stream.php http://127.0.0.1:5000 current
php examples/stream.php http://127.0.0.1:5000 sample json
~~~

Both methods return lazy generators of Batch objects. The example stops after three batches. Use one connection per consumer. Avoid collecting the stream into an array.

- streamSample($cursor, interval: 100, heartbeat: 10000, count: 1000) follows an unfiltered sequence. Empty batches are valid heartbeats. Keep the last durable cursor for each agent and commit it with the observations before requesting the next batch. If processing fails, discard the generator and restart from the committed cursor.
- streamCurrent(interval: 1000) emits periodic snapshots for monitoring. Values may repeat and intermediate events may be missed.
- Intervals and heartbeat are in milliseconds. Use values supported by your agent. Each multipart/mixed part requires a Content-Length and a body in the chosen format. The maxBytes limit applies per part. HTTP chunk decoding belongs to the transport.
- A closing boundary ends iteration. A stalled or truncated stream raises ReadException. With RetryPolicy, the next sample request resumes from the most recently yielded cursor. A complete valid batch resets the retry budget. Sequence gaps and instance changes in sample mode raise SequenceException. The caller decides how to recover.
- To stop early, break the loop and release all references to the generator in a finally block. The client closes the body on release, completion or failure.

## Optional retries

```php
use ModernERP\MTConnect\Client;
use ModernERP\MTConnect\RetryPolicy;

$client = new Client($url, $http, $factory, retry: new RetryPolicy(maxAttempts: 3));
```

This retries the same GET on PSR-18 network failures, cURL receive errors exposed via getHandlerContext() (errno 56), response stream read failures and generic HTTP 408, 502, 503 or 504 responses without Retry-After. The first request counts toward the limit. Delays start at 100 ms and double up to 2 seconds by default. Configure timeouts in your transport. Handle Retry-After in the caller. A sequence gap always requires an explicit recovery decision.

## Scope and verification

The client supports XML and JSON probe, assets, current and sample requests, including multipart current and sample streams. Full model validation and persistent storage are outside the current scope. Device compatibility should be verified against the target agent.

```sh
composer install
composer cs:check
composer analyse
composer test
bash tests/agent/run.sh
php examples/demo.php
```

Unit tests use local responses. The integration script requires Docker and runs the [MTConnect C++ Agent](https://github.com/mtconnect/cppagent) 2.8.0.8 on loopback with synthetic observations. It runs with XML, JSON 1 and JSON 2. It tests a timeout, buffer rollover, restart, assets, heartbeats and stream reconnection, then removes the container. Only the last command contacts the public demo agent. Pass a different agent base URL as the first argument to the demo.

[MIT license](LICENSE)
