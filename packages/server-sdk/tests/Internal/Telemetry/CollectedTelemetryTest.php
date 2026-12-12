<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\Telemetry;

use ConfigDirector\Internal\Identity\ServerSdkKey;
use ConfigDirector\Internal\Telemetry\BoundedTelemetryReport;
use ConfigDirector\Internal\Telemetry\BoundedTelemetryReportOutcome;
use ConfigDirector\Internal\Telemetry\CollectedTelemetry;
use PHPUnit\Framework\TestCase;

final class CollectedTelemetryTest extends TestCase
{
    private const array META_CONTEXT = ['sdkName' => 'php-server', 'sdkVersion' => '1.0.0'];

    public function testAReportUnderTheTelemetryReportSizeLimitThatCountsNoContextOverTheContextSizeLimitsIsWrittenAsBefore(): void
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

        $boundedReport = $collectedTelemetry->boundedReport(new ServerSdkKey('server-sdk-key'), 1794484830000);

        self::assertSame(BoundedTelemetryReportOutcome::Whole, $boundedReport->outcome);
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
            $boundedReport->body(),
        );
    }

    public function testAReportOfExactly10485760BytesLeavesNothingOut(): void
    {
        $telemetry = self::telemetryOfExactly(10_485_760);

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertSame(BoundedTelemetryReportOutcome::Whole, $boundedReport->outcome);
        self::assertSame(10_485_760, strlen($boundedReport->body()));
    }

    public function testAReportOneByteOverTheSizeLimitLeavesItsLastCapturedContextOutAndCountsItAsDropped(): void
    {
        $telemetry = self::telemetryOfExactly(10_485_761);

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertSame(
            [BoundedTelemetryReportOutcome::EntriesLeftOut, 0, 1],
            [$boundedReport->outcome, $boundedReport->evaluationsLeftOut, $boundedReport->capturedContextsLeftOut],
        );
        self::assertLessThanOrEqual(10_485_760, strlen($boundedReport->body()));
        self::assertSame(['user-a'], self::capturedContextIdentifiersSentIn($boundedReport));
        self::assertSame(
            array_keys(self::evaluationCountsByKeyFillingAbout(9_000_000)),
            self::evaluationKeysSentIn($boundedReport),
        );
        self::assertSame(
            ['evaluatedConfig' => 7, 'capturedContexts' => 3],
            self::reportSentIn($boundedReport)['droppedEvents'],
        );
    }

    public function testAReportOverTheSizeLimitKeepsItsTrackedEventsInvalidContextSubmissionsAndFirstEvaluationsAndLeavesEveryCapturedContextOut(): void
    {
        $evaluationCountsByKey = [];
        foreach (array_keys(self::evaluationCountsByKeyFillingAbout(12_000_000)) as $index => $key) {
            $evaluationCountsByKey[$key] = $index + 1;
        }
        $telemetry = self::telemetryHolding($evaluationCountsByKey, ['user-a', 'user-b']);

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertLessThanOrEqual(10_485_760, strlen($boundedReport->body()));
        $keysSent = self::evaluationKeysSentIn($boundedReport);
        self::assertGreaterThan(0, count($keysSent));
        self::assertLessThan(count($evaluationCountsByKey), count($keysSent));
        self::assertSame(array_slice(array_keys($evaluationCountsByKey), 0, count($keysSent)), $keysSent);
        $evaluationsLeftOut = array_sum(array_slice($evaluationCountsByKey, count($keysSent)));
        self::assertSame(
            [BoundedTelemetryReportOutcome::EntriesLeftOut, $evaluationsLeftOut, 2],
            [$boundedReport->outcome, $boundedReport->evaluationsLeftOut, $boundedReport->capturedContextsLeftOut],
        );
        $reportSent = self::reportSentIn($boundedReport);
        self::assertSame('server-sdk-key', $reportSent['serverSdkKey']);
        self::assertSame(
            [
                'capturedContexts' => [],
                'trackedEvents' => [['name' => 'checkout-completed', 'happenedAt' => '2026-11-12T12:00:05.000Z']],
            ],
            $reportSent['discreteEvents'],
        );
        self::assertIsArray($reportSent['aggregatedEvents']);
        self::assertSame(
            [[
                'startTime' => '2026-11-12T12:00:00.000Z',
                'endTime' => '2026-11-12T12:00:30.000Z',
                'count' => 3,
                'event' => ['reason' => 'invalid-context-kind', 'kindSample' => 'Tenant'],
            ]],
            $reportSent['aggregatedEvents']['invalidContext'],
        );
        self::assertSame(
            ['evaluatedConfig' => 7 + $evaluationsLeftOut, 'capturedContexts' => 4],
            $reportSent['droppedEvents'],
        );
    }

    public function testOneMoreEvaluationFitsWhenItsEntryIsExactlyTheRoomLeft(): void
    {
        $evaluationCountsByKey = [...self::evaluationCountsByKeyFillingAbout(9_000_000), 'config-last' => 3];
        $padding = 10_485_760 - self::bytesOfTheWholeReportOf(self::telemetryHolding($evaluationCountsByKey, []));
        $telemetry = self::telemetryHolding($evaluationCountsByKey, ['user-a'], appName: str_repeat('a', $padding));

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertSame(
            [BoundedTelemetryReportOutcome::EntriesLeftOut, 0, 1],
            [$boundedReport->outcome, $boundedReport->evaluationsLeftOut, $boundedReport->capturedContextsLeftOut],
        );
        self::assertSame(10_485_760, strlen($boundedReport->body()));
        self::assertSame(array_keys($evaluationCountsByKey), self::evaluationKeysSentIn($boundedReport));
    }

    public function testOneMoreEvaluationIsLeftOutWhenTheDigitsItsDroppedCountGainsWouldTakeTheReportPastTheSizeLimit(): void
    {
        $evaluationCountsByKey = self::evaluationCountsByKeyFillingAbout(9_000_000);
        $padding = 10_485_760 - self::bytesOfTheWholeReportOf(self::telemetryHolding($evaluationCountsByKey, []));
        $telemetry = self::telemetryHolding(
            [...$evaluationCountsByKey, 'config-last' => 1_000_000],
            [],
            appName: str_repeat('a', $padding),
        );

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertSame(
            [BoundedTelemetryReportOutcome::EntriesLeftOut, 1_000_001, 0],
            [$boundedReport->outcome, $boundedReport->evaluationsLeftOut, $boundedReport->capturedContextsLeftOut],
        );
        self::assertLessThanOrEqual(10_485_760, strlen($boundedReport->body()));
        self::assertSame(
            array_slice(array_keys($evaluationCountsByKey), 0, -1),
            self::evaluationKeysSentIn($boundedReport),
        );
        self::assertSame(
            ['evaluatedConfig' => 1_000_008, 'capturedContexts' => 2],
            self::reportSentIn($boundedReport)['droppedEvents'],
        );
    }

    public function testOneMoreEvaluationIsLeftOutWhenTheDigitsTheDroppedCountOfCapturedContextsGainsAsEveryOneIsLeftOutWouldTakeTheReportPastTheSizeLimit(): void
    {
        $evaluationCountsByKey = self::evaluationCountsByKeyFillingAbout(9_000_000);
        $padding = 10_485_760 - self::bytesOfTheWholeReportOf(
            self::telemetryHolding($evaluationCountsByKey, [], droppedCapturedContexts: 9_999),
        );
        $telemetry = self::telemetryHolding(
            [...$evaluationCountsByKey, 'config-last' => 1],
            ['user-a'],
            appName: str_repeat('a', $padding),
            droppedCapturedContexts: 9_999,
        );

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertSame(
            [BoundedTelemetryReportOutcome::EntriesLeftOut, 2, 1],
            [$boundedReport->outcome, $boundedReport->evaluationsLeftOut, $boundedReport->capturedContextsLeftOut],
        );
        self::assertLessThanOrEqual(10_485_760, strlen($boundedReport->body()));
        self::assertSame(
            array_slice(array_keys($evaluationCountsByKey), 0, -1),
            self::evaluationKeysSentIn($boundedReport),
        );
        self::assertSame(
            ['evaluatedConfig' => 9, 'capturedContexts' => 10_000],
            self::reportSentIn($boundedReport)['droppedEvents'],
        );
    }

    public function testOneMoreCapturedContextIsLeftOutWhenTheDigitsItsDroppedCountGainsWouldTakeTheReportPastTheSizeLimit(): void
    {
        $evaluationCountsByKey = self::evaluationCountsByKeyFillingAbout(9_000_000);
        $padding = 10_485_760 - self::bytesOfTheWholeReportOf(
            self::telemetryHolding($evaluationCountsByKey, ['user-a'], droppedCapturedContexts: 9_999),
        );
        $telemetry = self::telemetryHolding(
            $evaluationCountsByKey,
            ['user-a', 'user-b'],
            appName: str_repeat('a', $padding),
            droppedCapturedContexts: 9_999,
        );

        $boundedReport = self::boundedReportOf($telemetry);

        self::assertSame(
            [BoundedTelemetryReportOutcome::EntriesLeftOut, 0, 2],
            [$boundedReport->outcome, $boundedReport->evaluationsLeftOut, $boundedReport->capturedContextsLeftOut],
        );
        self::assertLessThanOrEqual(10_485_760, strlen($boundedReport->body()));
        self::assertSame([], self::capturedContextIdentifiersSentIn($boundedReport));
        self::assertSame(
            ['evaluatedConfig' => 7, 'capturedContexts' => 10_001],
            self::reportSentIn($boundedReport)['droppedEvents'],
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

    /**
     * @return array<string, int>
     */
    private static function evaluationCountsByKeyFillingAbout(int $bytes): array
    {
        $entries = (int) ceil($bytes / strlen(self::evaluationEventJsonOf('config-0000')));
        $evaluationCountsByKey = [];
        foreach (range(0, $entries - 1) as $index) {
            $evaluationCountsByKey[sprintf('config-%04d', $index)] = 1;
        }

        return $evaluationCountsByKey;
    }

    private static function evaluationEventJsonOf(string $key): string
    {
        return json_encode(
            [
                'key' => $key,
                'type' => 'string',
                'defaultValue' => ['value' => str_repeat('あ', 500)],
                'requestedType' => 'string',
                'evaluatedValue' => ['value' => str_repeat('い', 500)],
                'usedDefault' => false,
                'evaluationReason' => 'found-match',
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * @param array<string, int> $evaluationCountsByKey
     * @param list<string> $capturedContextIdentifiers
     */
    private static function telemetryHolding(
        array $evaluationCountsByKey,
        array $capturedContextIdentifiers,
        string $appName = '',
        int $droppedCapturedContexts = 2,
    ): CollectedTelemetry {
        $telemetry = new CollectedTelemetry(100_000, 1794484800000, [...self::META_CONTEXT, 'appName' => $appName]);
        $telemetry->addTelemetryOfAClient(1794484800000, [
            'invalidContextCounts' => ['Tenant' => 3],
            'trackedEvents' => ['{"name":"checkout-completed","happenedAt":"2026-11-12T12:00:05.000Z"}'],
        ]);
        foreach ($evaluationCountsByKey as $key => $count) {
            $telemetry->countEvaluations(self::evaluationEventJsonOf($key), $count);
        }
        foreach ($capturedContextIdentifiers as $identifier) {
            $telemetry->captureContext(
                "user:{$identifier}",
                sprintf('{"id":"%s","kind":"user","traits":{"plan":"pro"}}', $identifier),
            );
        }
        $telemetry->countAsDropped(7, $droppedCapturedContexts);

        return $telemetry;
    }

    private static function telemetryOfExactly(int $bytes): CollectedTelemetry
    {
        $evaluationCountsByKey = self::evaluationCountsByKeyFillingAbout(9_000_000);
        $padding = $bytes - self::bytesOfTheWholeReportOf(
            self::telemetryHolding($evaluationCountsByKey, ['user-a', 'user-b']),
        );

        return self::telemetryHolding($evaluationCountsByKey, ['user-a', 'user-b'], appName: str_repeat('a', $padding));
    }

    private static function boundedReportOf(CollectedTelemetry $telemetry): BoundedTelemetryReport
    {
        return $telemetry->boundedReport(new ServerSdkKey('server-sdk-key'), 1794484830000);
    }

    private static function bytesOfTheWholeReportOf(CollectedTelemetry $telemetry): int
    {
        $boundedReport = self::boundedReportOf($telemetry);
        self::assertSame(BoundedTelemetryReportOutcome::Whole, $boundedReport->outcome);

        return strlen($boundedReport->body());
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function reportSentIn(BoundedTelemetryReport $boundedReport): array
    {
        $reportSent = json_decode($boundedReport->body(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($reportSent);

        return $reportSent;
    }

    /**
     * @return list<mixed>
     */
    private static function evaluationKeysSentIn(BoundedTelemetryReport $boundedReport): array
    {
        $reportSent = self::reportSentIn($boundedReport);
        self::assertIsArray($reportSent['aggregatedEvents']);
        self::assertIsArray($reportSent['aggregatedEvents']['evaluatedConfig']);

        return array_column(array_column($reportSent['aggregatedEvents']['evaluatedConfig'], 'event'), 'key');
    }

    /**
     * @return list<mixed>
     */
    private static function capturedContextIdentifiersSentIn(BoundedTelemetryReport $boundedReport): array
    {
        $reportSent = self::reportSentIn($boundedReport);
        self::assertIsArray($reportSent['discreteEvents']);
        self::assertIsArray($reportSent['discreteEvents']['capturedContexts']);

        return array_column($reportSent['discreteEvents']['capturedContexts'], 'id');
    }
}
