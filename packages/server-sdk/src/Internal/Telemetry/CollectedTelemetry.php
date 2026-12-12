<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

use ConfigDirector\Internal\Identity\ServerSdkKey;
use ConfigDirector\Internal\LocalStore\StoredNumber;

final class CollectedTelemetry
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var NewestEntries<int> */
    private readonly NewestEntries $evaluationCountsByEventJson;

    /** @var NewestEntries<string> */
    private readonly NewestEntries $capturedContextJsonsByKindAndIdentifier;

    private readonly InvalidContextSubmissions $invalidContextSubmissions;

    private readonly TrackedEventQueue $trackedEventQueue;

    private int $droppedEvaluations = 0;

    private int $droppedCapturedContexts = 0;

    /**
     * @param array<string, string> $metaContext
     */
    public function __construct(
        int $eventQueueLimit,
        private int $collectingSinceEpochMilliseconds,
        private readonly array $metaContext,
    ) {
        $capturedContextLimit = intdiv($eventQueueLimit * 3, 10);
        $this->capturedContextJsonsByKindAndIdentifier = new NewestEntries($capturedContextLimit);
        $this->evaluationCountsByEventJson = new NewestEntries($eventQueueLimit - $capturedContextLimit);
        $this->invalidContextSubmissions = new InvalidContextSubmissions();
        $this->trackedEventQueue = new TrackedEventQueue();
    }

    public function countEvaluations(string $eventJson, int $count): void
    {
        $countSoFar = $this->evaluationCountsByEventJson->entryWithKey($eventJson) ?? 0;
        $this->droppedEvaluations += $this->evaluationCountsByEventJson->oldestEntryLeftOutByPutting(
            $eventJson,
            $countSoFar + $count,
        ) ?? 0;
    }

    public function captureContext(string $kindAndIdentifier, string $capturedContextJson): void
    {
        $contextLeftOut = $this->capturedContextJsonsByKindAndIdentifier->oldestEntryLeftOutByPutting(
            $kindAndIdentifier,
            $capturedContextJson,
        );
        if ($contextLeftOut !== null) {
            $this->droppedCapturedContexts++;
        }
    }

    public function countInvalidContexts(?string $kindSample, int $count): InvalidContextKindRecording
    {
        return $this->invalidContextSubmissions->countSubmissions($kindSample, $count);
    }

    public function countContextsOverASizeLimit(ContextSizeLimitReason $reason, int $count): void
    {
        $this->invalidContextSubmissions->countSubmissionsOverASizeLimit($reason, $count);
    }

    /**
     * @return list<TrackedEventWarning>
     */
    public function keepTrackedEvent(
        AdmittedTrackedEvent|DroppedTrackedEvent $admission,
        int $happenedAtEpochMilliseconds,
    ): array {
        return $this->trackedEventQueue->keepTrackedEvent($admission, $happenedAtEpochMilliseconds);
    }

    public function trackedEventsLeftOut(): int
    {
        return $this->trackedEventQueue->entriesLeftOut();
    }

    public function countAsDropped(int $evaluations, int $capturedContexts): void
    {
        $this->droppedEvaluations += $evaluations;
        $this->droppedCapturedContexts += $capturedContexts;
    }

    public function isEmpty(): bool
    {
        return $this->evaluationsCollected() === 0
            && $this->capturedContextsCollected() === 0
            && $this->invalidContextSubmissions->countsByKindSample() === []
            && $this->invalidContextSubmissions->countsBySizeLimitReason() === []
            && $this->trackedEventQueue->entryJsons() === [];
    }

    public function evaluationsCollected(): int
    {
        return array_sum($this->evaluationCountsByEventJson->entriesByKey()) + $this->droppedEvaluations;
    }

    public function capturedContextsCollected(): int
    {
        return count($this->capturedContextJsonsByKindAndIdentifier->entriesByKey())
            + $this->droppedCapturedContexts;
    }

    public function collectingSinceEpochMilliseconds(): int
    {
        return $this->collectingSinceEpochMilliseconds;
    }

    public function telemetryFileLine(): string
    {
        $invalidContextSubmissions = $this->invalidContextSubmissions;
        $storedTelemetry = [
            'collectingSince' => $this->collectingSinceEpochMilliseconds,
            'metaContext' => $this->metaContext,
            'evaluationCounts' => $this->evaluationCountsByEventJson->entriesByKey(),
            'capturedContexts' => $this->capturedContextJsonsByKindAndIdentifier->entriesByKey(),
            'invalidContextCounts' => $invalidContextSubmissions->countsByKindSample(),
            'invalidContextCountBeyondTheSampleLimit' => $invalidContextSubmissions->countBeyondTheSampleLimit(),
            'droppedEvaluations' => $this->droppedEvaluations,
            'droppedCapturedContexts' => $this->droppedCapturedContexts,
            'trackedEvents' => $this->trackedEventQueue->entryJsons(),
        ];
        $countsBySizeLimitReason = $invalidContextSubmissions->countsBySizeLimitReason();
        if ($countsBySizeLimitReason !== []) {
            $storedTelemetry['invalidContextCountsBySizeLimitReason'] = $countsBySizeLimitReason;
        }

        return json_encode($storedTelemetry, self::JSON_FLAGS);
    }

    /**
     * @param array<array-key, mixed> $telemetryOfAClient
     */
    public function addTelemetryOfAClient(int $collectingSinceEpochMilliseconds, array $telemetryOfAClient): void
    {
        $this->collectingSinceEpochMilliseconds = min(
            $this->collectingSinceEpochMilliseconds,
            $collectingSinceEpochMilliseconds,
        );
        foreach (self::countsIn($telemetryOfAClient['evaluationCounts'] ?? null) as $eventJson => $count) {
            if (self::isAJsonObject((string) $eventJson)) {
                $this->countEvaluations((string) $eventJson, $count);
            }
        }
        $capturedContexts = $telemetryOfAClient['capturedContexts'] ?? null;
        foreach (is_array($capturedContexts) ? $capturedContexts : [] as $kindAndIdentifier => $capturedContextJson) {
            if (is_string($capturedContextJson) && self::isAJsonObject($capturedContextJson)) {
                $this->captureContext((string) $kindAndIdentifier, $capturedContextJson);
            }
        }
        foreach (self::countsIn($telemetryOfAClient['invalidContextCounts'] ?? null) as $kindSample => $count) {
            $this->countInvalidContexts((string) $kindSample, $count);
        }
        $countBeyondTheSampleLimit = self::positiveCountOrZero(
            $telemetryOfAClient['invalidContextCountBeyondTheSampleLimit'] ?? null,
        );
        if ($countBeyondTheSampleLimit > 0) {
            $this->countInvalidContexts(kindSample: null, count: $countBeyondTheSampleLimit);
        }
        $countsBySizeLimitReason = self::countsIn($telemetryOfAClient['invalidContextCountsBySizeLimitReason'] ?? null);
        foreach ($countsBySizeLimitReason as $reason => $count) {
            $sizeLimitReason = ContextSizeLimitReason::tryFrom((string) $reason);
            if ($sizeLimitReason !== null) {
                $this->countContextsOverASizeLimit($sizeLimitReason, $count);
            }
        }
        $trackedEvents = $telemetryOfAClient['trackedEvents'] ?? null;
        foreach (is_array($trackedEvents) ? $trackedEvents : [] as $entryJson) {
            if (is_string($entryJson) && self::isAJsonObject($entryJson)) {
                $this->trackedEventQueue->keepEntryUnlessFull($entryJson);
            }
        }
        $this->countAsDropped(
            self::positiveCountOrZero($telemetryOfAClient['droppedEvaluations'] ?? null),
            self::positiveCountOrZero($telemetryOfAClient['droppedCapturedContexts'] ?? null),
        );
    }

    public function boundedReport(ServerSdkKey $serverSdkKey, int $reportedAtEpochMilliseconds): BoundedTelemetryReport
    {
        $startTime = ReportedTime::of($this->collectingSinceEpochMilliseconds);
        $endTime = ReportedTime::of($reportedAtEpochMilliseconds);
        $aggregatedEntryJson = static fn(int $count, string $eventJson): string => sprintf(
            '{"startTime":"%s","endTime":"%s","count":%d,"event":%s}',
            $startTime,
            $endTime,
            $count,
            $eventJson,
        );

        $evaluationEntryJsons = [];
        foreach ($this->evaluationCountsByEventJson->entriesByKey() as $eventJson => $count) {
            $evaluationEntryJsons[] = $aggregatedEntryJson($count, $eventJson);
        }
        $invalidContextEntryJsons = [];
        foreach ($this->invalidContextSubmissions->countsByKindSample() as $kindSample => $count) {
            $invalidContextEntryJsons[] = $aggregatedEntryJson($count, json_encode(
                ['reason' => 'invalid-context-kind', 'kindSample' => (string) $kindSample],
                self::JSON_FLAGS,
            ));
        }
        if ($this->invalidContextSubmissions->countBeyondTheSampleLimit() > 0) {
            $invalidContextEntryJsons[] = $aggregatedEntryJson(
                $this->invalidContextSubmissions->countBeyondTheSampleLimit(),
                '{"reason":"invalid-context-kind"}',
            );
        }
        foreach ($this->invalidContextSubmissions->countsBySizeLimitReason() as $reason => $count) {
            $invalidContextEntryJsons[] = $aggregatedEntryJson(
                $count,
                json_encode(['reason' => $reason], self::JSON_FLAGS),
            );
        }
        $metaContextJson = json_encode($this->metaContext, self::JSON_FLAGS);
        $trackedEventEntryJsons = $this->trackedEventQueue->entryJsons();

        return TelemetryReportSizeLimit::boundedReportOf(
            bodyHolding: static fn(
                array $evaluationEntryJsons,
                array $capturedContextJsons,
                int $droppedEvaluations,
                int $droppedCapturedContexts,
            ): string => sprintf(
                '{"serverSdkKey":%s,"metaContext":%s,"discreteEvents":{"capturedContexts":[%s],"trackedEvents":[%s]},'
                . '"aggregatedEvents":{"evaluatedConfig":[%s],"invalidContext":[%s]},'
                . '"droppedEvents":{"evaluatedConfig":%d,"capturedContexts":%d}}',
                json_encode($serverSdkKey->text(), self::JSON_FLAGS),
                $metaContextJson,
                implode(',', $capturedContextJsons),
                implode(',', $trackedEventEntryJsons),
                implode(',', $evaluationEntryJsons),
                implode(',', $invalidContextEntryJsons),
                $droppedEvaluations,
                $droppedCapturedContexts,
            ),
            evaluationEntryJsons: $evaluationEntryJsons,
            evaluationsOfEachEntry: array_values($this->evaluationCountsByEventJson->entriesByKey()),
            capturedContextJsons: array_values($this->capturedContextJsonsByKindAndIdentifier->entriesByKey()),
            evaluationsAlreadyDropped: $this->droppedEvaluations,
            capturedContextsAlreadyDropped: $this->droppedCapturedContexts,
        );
    }

    /**
     * @return array<array-key, int<1, max>>
     */
    private static function countsIn(mixed $countsByText): array
    {
        $counts = [];
        foreach (is_array($countsByText) ? $countsByText : [] as $text => $count) {
            if (StoredNumber::isCount($count) && $count > 0) {
                $counts[$text] = $count;
            }
        }

        return $counts;
    }

    /**
     * @return int<0, max>
     */
    private static function positiveCountOrZero(mixed $count): int
    {
        return StoredNumber::isCount($count) ? $count : 0;
    }

    private static function isAJsonObject(string $text): bool
    {
        return str_starts_with($text, '{') && json_validate($text);
    }
}
