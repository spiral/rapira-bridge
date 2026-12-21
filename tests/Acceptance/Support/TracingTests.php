<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance\Support;

use Spiral\RapiraBridge\Tests\Acceptance\Support\Telemetry\TelemetryPlugin;
use Spiral\RapiraBridge\Tests\Acceptance\Support\Telemetry\TraceTree;
use Spiral\RapiraBridge\Tests\Acceptance\Support\Telemetry\TrapClient;
use Testo\Assert;

/**
 * The spans of the application join the trace of the host: `spiral/otel-bridge` exports them through
 * `rapira/opentelemetry`, and the host sends them to the suite's Trap with its own.
 */
trait TracingTests
{
    public function requestSpanJoinsTheTraceOfTheHost(): void
    {
        $traceId = \bin2hex(\random_bytes(16));
        $clientSpanId = \bin2hex(\random_bytes(8));

        $response = Http::request('GET', self::url('/hello'), headers: [
            "traceparent: 00-{$traceId}-{$clientSpanId}-01",
            'tracestate: a=1',
            'tracestate: b=2',
        ]);

        // Spiral answers with the context of its request span.
        Assert::same($response->status, 200);
        Assert::same($response->header('tracestate'), 'a=1,b=2');
        $traceparent = (string) $response->header('traceparent');
        Assert::string($traceparent)->startsWith("00-{$traceId}-");
        $requestSpanId = \explode('-', $traceparent)[2];

        $trace = self::trap()->waitForTrace($traceId, static fn(TraceTree $t): bool => \count($t->spans) === 2);
        $host = $trace->spans[0];
        $request = $trace->byId($requestSpanId);
        Assert::notNull($request, "no span {$requestSpanId} in the trace:\n{$trace->text}");
        Assert::same($host->parentId, $clientSpanId);
        Assert::same($request->parentId, $host->id);
        Assert::same($request->attributes['url.path'] ?? null, '"/hello"');
    }

    public function unsampledRequestExportsNothing(): void
    {
        $unsampled = \bin2hex(\random_bytes(16));
        $sampled = \bin2hex(\random_bytes(16));

        Http::request('GET', self::url('/'), headers: ["traceparent: 00-{$unsampled}-b7ad6b7169203331-00"]);
        Http::request('GET', self::url('/'), headers: ["traceparent: 00-{$sampled}-b7ad6b7169203331-01"]);

        // The host exports in order: once the later request is in, the earlier one would be too.
        self::trap()->waitForTrace($sampled, static fn(TraceTree $t): bool => \count($t->spans) === 2);
        Assert::null(self::trap()->getTrace($unsampled));
    }

    private static function trap(): TrapClient
    {
        return new TrapClient(TelemetryPlugin::TRAP_PORT);
    }
}
