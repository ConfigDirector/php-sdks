<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

/**
 * @phpstan-type FittingPrefix array{entryJsons: list<string>, bytes: int}
 */
final class TelemetryReportSizeLimit
{
    public const int LIMIT_BYTES = 10_485_760;

    private const int ENTRY_SEPARATOR_BYTES = 1;

    /** @var FittingPrefix */
    private const array NO_ENTRIES = ['entryJsons' => [], 'bytes' => 0];

    private function __construct() {}

    /**
     * @param \Closure(list<string>, list<string>, int, int): string $bodyHolding
     * @param list<string> $evaluationEntryJsons
     * @param list<int> $evaluationsOfEachEntry
     * @param list<string> $capturedContextJsons
     */
    public static function boundedReportOf(
        \Closure $bodyHolding,
        array $evaluationEntryJsons,
        array $evaluationsOfEachEntry,
        array $capturedContextJsons,
        int $evaluationsAlreadyDropped,
        int $capturedContextsAlreadyDropped,
    ): BoundedTelemetryReport {
        $bytesAroundTheCounts = strlen($bodyHolding([], [], $evaluationsAlreadyDropped, $capturedContextsAlreadyDropped))
            - self::digitsOf($evaluationsAlreadyDropped)
            - self::digitsOf($capturedContextsAlreadyDropped);
        $digitsWithEveryCapturedContextDropped = self::digitsOf(
            $capturedContextsAlreadyDropped + count($capturedContextJsons),
        );

        $evaluationsFitting = self::longestPrefixFitting(
            $evaluationEntryJsons,
            $evaluationsOfEachEntry,
            static fn(int $evaluationsLeftOut): int => $bytesAroundTheCounts
                + self::digitsOf($evaluationsAlreadyDropped + $evaluationsLeftOut)
                + $digitsWithEveryCapturedContextDropped,
        );
        $evaluationsLeftOut = array_sum(array_slice($evaluationsOfEachEntry, count($evaluationsFitting['entryJsons'])));
        $capturedContextsFitting = $evaluationsLeftOut === 0
            ? self::longestPrefixFitting(
                $capturedContextJsons,
                array_fill(0, count($capturedContextJsons), 1),
                static fn(int $capturedContextsLeftOut): int => $bytesAroundTheCounts
                    + self::digitsOf($evaluationsAlreadyDropped)
                    + $evaluationsFitting['bytes']
                    + self::digitsOf($capturedContextsAlreadyDropped + $capturedContextsLeftOut),
            )
            : self::NO_ENTRIES;
        $capturedContextsLeftOut = count($capturedContextJsons) - count($capturedContextsFitting['entryJsons']);

        return BoundedTelemetryReport::of(
            $bodyHolding(
                $evaluationsFitting['entryJsons'],
                $capturedContextsFitting['entryJsons'],
                $evaluationsAlreadyDropped + $evaluationsLeftOut,
                $capturedContextsAlreadyDropped + $capturedContextsLeftOut,
            ),
            $evaluationsLeftOut,
            $capturedContextsLeftOut,
        );
    }

    /**
     * @param list<string> $entryJsons
     * @param list<int> $eventsStoodForByEachEntry
     * @param \Closure(int): int $bytesAroundThePrefix
     *
     * @return FittingPrefix
     */
    private static function longestPrefixFitting(
        array $entryJsons,
        array $eventsStoodForByEachEntry,
        \Closure $bytesAroundThePrefix,
    ): array {
        $prefix = self::NO_ENTRIES;
        $eventsStoodForByTheRest = array_sum($eventsStoodForByEachEntry);
        foreach ($entryJsons as $index => $entryJson) {
            $eventsStoodForByTheRest -= $eventsStoodForByEachEntry[$index];
            $separatorBytes = $prefix['entryJsons'] === [] ? 0 : self::ENTRY_SEPARATOR_BYTES;
            $prefixBytesWithTheEntry = $prefix['bytes'] + $separatorBytes + strlen($entryJson);
            if ($bytesAroundThePrefix($eventsStoodForByTheRest) + $prefixBytesWithTheEntry > self::LIMIT_BYTES) {
                break;
            }

            $prefix['entryJsons'][] = $entryJson;
            $prefix['bytes'] = $prefixBytesWithTheEntry;
        }

        return $prefix;
    }

    private static function digitsOf(int $count): int
    {
        return strlen((string) $count);
    }
}
