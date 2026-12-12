<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\Telemetry;

use ConfigDirector\Internal\Telemetry\CollectedTelemetry;
use PHPUnit\Framework\TestCase;

final class CollectedTelemetryTest extends TestCase
{
    private const array META_CONTEXT = ['sdkName' => 'php-server', 'sdkVersion' => '1.0.0'];

    public function testAReportBuiltFromStoredTelemetryWithoutContextsOverASizeLimitIsWrittenAsBefore(): void
    {
        $collectedTelemetry = new CollectedTelemetry(5_000, 1794484800000, self::META_CONTEXT);
        $collectedTelemetry->addTelemetryOfAClient(1794484800000, [
            'collectingSince' => 1794484800000,
            'metaContext' => self::META_CONTEXT,
            'evaluationCounts' => ['{"key":"page-size","type":"integer"}' => 2],
            'capturedContexts' => ['user:user-1' => '{"id":"user-1","kind":"user","anonymous":false}'],
            'invalidContextCounts' => ['Tenant' => 3],
            'invalidContextCountBeyondTheSampleLimit' => 1,
            'droppedEvaluations' => 4,
            'droppedCapturedContexts' => 5,
            'trackedEvents' => ['{"name":"checkout-completed","happenedAt":"2026-11-12T12:00:05.000Z"}'],
        ]);

        $reportJson = $collectedTelemetry->reportJson('server-sdk-key', 1794484830000);

        self::assertSame(
            '{"serverSdkKey":"server-sdk-key","metaContext":{"sdkName":"php-server","sdkVersion":"1.0.0"},'
            . '"discreteEvents":{"capturedContexts":[{"id":"user-1","kind":"user","anonymous":false}],'
            . '"trackedEvents":[{"name":"checkout-completed","happenedAt":"2026-11-12T12:00:05.000Z"}]},'
            . '"aggregatedEvents":{"evaluatedConfig":[{"startTime":"2026-11-12T12:00:00.000Z",'
            . '"endTime":"2026-11-12T12:00:30.000Z","count":2,"event":{"key":"page-size","type":"integer"}}],'
            . '"invalidContext":[{"startTime":"2026-11-12T12:00:00.000Z","endTime":"2026-11-12T12:00:30.000Z",'
            . '"count":3,"event":{"reason":"invalid-context-kind","kindSample":"Tenant"}},'
            . '{"startTime":"2026-11-12T12:00:00.000Z","endTime":"2026-11-12T12:00:30.000Z","count":1,'
            . '"event":{"reason":"invalid-context-kind"}}]},'
            . '"droppedEvents":{"evaluatedConfig":4,"capturedContexts":5}}',
            $reportJson,
        );
    }

    public function testAClientThatCountedNoContextOverASizeLimitStoresTheLineItStoredBefore(): void
    {
        $collectedTelemetry = new CollectedTelemetry(5_000, 1794484800000, self::META_CONTEXT);
        $collectedTelemetry->countEvaluations('{"key":"page-size","type":"integer"}', 2);

        $telemetryFileLine = $collectedTelemetry->telemetryFileLine();

        self::assertSame(
            '{"collectingSince":1794484800000,"metaContext":{"sdkName":"php-server","sdkVersion":"1.0.0"},'
            . '"evaluationCounts":{"{\"key\":\"page-size\",\"type\":\"integer\"}":2},"capturedContexts":[],'
            . '"invalidContextCounts":[],"invalidContextCountBeyondTheSampleLimit":0,"droppedEvaluations":0,'
            . '"droppedCapturedContexts":0,"trackedEvents":[]}',
            $telemetryFileLine,
        );
    }
}
