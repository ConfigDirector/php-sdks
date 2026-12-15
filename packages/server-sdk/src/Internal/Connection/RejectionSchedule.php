<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Connection;

use ConfigDirector\ConfigDirectorConnectionException;

final class RejectionSchedule
{
    private const int MILLISECONDS_PER_SECOND = 1_000;

    private const int MILLISECONDS_PER_MINUTE = 60_000;

    private const int SECONDS_PER_MINUTE = 60;

    private const array DOUBLING_REJECTION_STEPS_MINUTES = [1, 2, 4, 8, 16, 32];

    private const int LONGEST_REJECTION_STEP_MINUTES = 60;

    private const int TOO_MANY_REQUESTS_STATUS = 429;

    private function __construct() {}

    public static function isRejectionStatus(int $status): bool
    {
        return $status >= 400 && $status < 500 && $status !== self::TOO_MANY_REQUESTS_STATUS;
    }

    public static function retryOfARejectedConnection(
        int $rejectionsInARowBefore,
        float $randomFraction,
    ): RetryOfARejectedRequest {
        return self::retryOfARejectedRequest($rejectionsInARowBefore, $randomFraction);
    }

    public static function retryOfARejectedPoll(
        int $rejectionsInARowBefore,
        float $randomFraction,
        int $pollingIntervalMilliseconds,
    ): RetryOfARejectedRequest {
        $retry = self::retryOfARejectedRequest($rejectionsInARowBefore, $randomFraction);

        return new RetryOfARejectedRequest(
            $retry->kind,
            $retry->rejectionsInARow,
            max($pollingIntervalMilliseconds, $retry->waitMilliseconds),
        );
    }

    public static function telemetryPauseAfterARejectedReport(
        int $rejectedReportsInARowBefore,
        float $randomFraction,
    ): TelemetryPauseAfterARejectedReport {
        $rejectedReportsInARow = $rejectedReportsInARowBefore + 1;

        return new TelemetryPauseAfterARejectedReport(
            $rejectedReportsInARow,
            self::waitSpreadOverStep(self::rejectionStepMilliseconds($rejectedReportsInARow), $randomFraction),
        );
    }

    public static function waitInWords(int $waitMilliseconds): string
    {
        $wholeSeconds = (int) round($waitMilliseconds / self::MILLISECONDS_PER_SECOND);
        if ($wholeSeconds < self::SECONDS_PER_MINUTE) {
            return self::countInWords($wholeSeconds, 'second');
        }

        return self::countInWords((int) round($waitMilliseconds / self::MILLISECONDS_PER_MINUTE), 'minute');
    }

    public static function errorOfTheFirstRejection(
        RejectedAnswer $answer,
        int $waitMilliseconds,
    ): ConfigDirectorConnectionException {
        return new ConfigDirectorConnectionException(
            sprintf(
                '%s. The client will try again in %s.',
                self::rejectionInWords($answer),
                self::waitInWords($waitMilliseconds),
            ),
            $answer->status,
        );
    }

    public static function warningOfALaterRejection(RejectedAnswer $answer, int $waitMilliseconds): string
    {
        return sprintf(
            '%s again. The client will try again in %s.',
            self::rejectionInWords($answer),
            self::waitInWords($waitMilliseconds),
        );
    }

    private static function rejectionInWords(RejectedAnswer $answer): string
    {
        return $answer->serverAnswer === ''
            ? sprintf('Connection failed with status: %d', $answer->status)
            : sprintf('Connection failed with status: %d (%s)', $answer->status, $answer->serverAnswer);
    }

    private static function retryOfARejectedRequest(
        int $rejectionsInARowBefore,
        float $randomFraction,
    ): RetryOfARejectedRequest {
        $rejectionsInARow = $rejectionsInARowBefore + 1;
        $firstRejectionOfTheRun = $rejectionsInARowBefore === 0;

        return new RetryOfARejectedRequest(
            $firstRejectionOfTheRun
                ? RetryOfARejectedRequestKind::RejectionReportedInFull
                : RetryOfARejectedRequestKind::RejectionLoggedAsAWarning,
            $rejectionsInARow,
            self::waitSpreadOverStep(self::rejectionStepMilliseconds($rejectionsInARow), $randomFraction),
        );
    }

    private static function rejectionStepMilliseconds(int $rejectionsInARow): int
    {
        $stepMinutes = self::DOUBLING_REJECTION_STEPS_MINUTES[$rejectionsInARow - 1]
            ?? self::LONGEST_REJECTION_STEP_MINUTES;

        return $stepMinutes * self::MILLISECONDS_PER_MINUTE;
    }

    private static function waitSpreadOverStep(int $stepMilliseconds, float $randomFraction): int
    {
        $fixedHalfMilliseconds = intdiv($stepMilliseconds, 2);

        return (int) floor($fixedHalfMilliseconds + $randomFraction * $fixedHalfMilliseconds);
    }

    private static function countInWords(int $count, string $unit): string
    {
        return $count === 1 ? "{$count} {$unit}" : "{$count} {$unit}s";
    }
}
