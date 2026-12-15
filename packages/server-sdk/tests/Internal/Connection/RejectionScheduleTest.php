<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\Connection;

use ConfigDirector\Internal\Connection\RejectionSchedule;
use ConfigDirector\Internal\Connection\RetryOfARejectedRequestKind;
use PHPUnit\Framework\TestCase;

final class RejectionScheduleTest extends TestCase
{
    private const float RANDOM_FRACTION_OF_THE_SHORTEST_WAIT = 0.0;

    private const float RANDOM_FRACTION_OF_THE_LONGEST_WAIT = 1 - PHP_FLOAT_EPSILON;

    public function testA400IsARejection(): void
    {
        self::assertTrue(RejectionSchedule::isRejectionStatus(400));
    }

    public function testA401IsARejection(): void
    {
        self::assertTrue(RejectionSchedule::isRejectionStatus(401));
    }

    public function testA404IsARejection(): void
    {
        self::assertTrue(RejectionSchedule::isRejectionStatus(404));
    }

    public function testA499IsARejection(): void
    {
        self::assertTrue(RejectionSchedule::isRejectionStatus(499));
    }

    public function testA429IsNotARejection(): void
    {
        self::assertFalse(RejectionSchedule::isRejectionStatus(429));
    }

    public function testA500IsNotARejection(): void
    {
        self::assertFalse(RejectionSchedule::isRejectionStatus(500));
    }

    public function testA200IsNotARejection(): void
    {
        self::assertFalse(RejectionSchedule::isRejectionStatus(200));
    }

    public function testTheWaitAfterTheFirstRejectionIsAtLeast30Seconds(): void
    {
        self::assertSame(30_000, self::waitAfterARejectedConnection(0, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT));
    }

    public function testTheWaitAfterTheFirstRejectionIsUnderOneMinute(): void
    {
        self::assertSame(59_999, self::waitAfterARejectedConnection(0, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT));
    }

    public function testTheWaitAfterTheSecondRejectionInARowIsAtLeastOneMinute(): void
    {
        self::assertSame(60_000, self::waitAfterARejectedConnection(1, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT));
    }

    public function testTheWaitAfterTheSecondRejectionInARowIsUnderTwoMinutes(): void
    {
        self::assertSame(119_999, self::waitAfterARejectedConnection(1, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT));
    }

    public function testTheWaitAfterTheThirdRejectionInARowIsAtLeastTwoMinutes(): void
    {
        self::assertSame(120_000, self::waitAfterARejectedConnection(2, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT));
    }

    public function testTheWaitAfterTheThirdRejectionInARowIsUnderFourMinutes(): void
    {
        self::assertSame(239_999, self::waitAfterARejectedConnection(2, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT));
    }

    public function testTheWaitAfterTheFourthRejectionInARowIsAtLeastFourMinutes(): void
    {
        self::assertSame(240_000, self::waitAfterARejectedConnection(3, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT));
    }

    public function testTheWaitAfterTheFourthRejectionInARowIsUnderEightMinutes(): void
    {
        self::assertSame(479_999, self::waitAfterARejectedConnection(3, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT));
    }

    public function testTheWaitAfterTheFifthRejectionInARowIsAtLeastEightMinutes(): void
    {
        self::assertSame(480_000, self::waitAfterARejectedConnection(4, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT));
    }

    public function testTheWaitAfterTheFifthRejectionInARowIsUnderSixteenMinutes(): void
    {
        self::assertSame(959_999, self::waitAfterARejectedConnection(4, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT));
    }

    public function testTheWaitAfterTheSixthRejectionInARowIsAtLeastSixteenMinutes(): void
    {
        self::assertSame(960_000, self::waitAfterARejectedConnection(5, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT));
    }

    public function testTheWaitAfterTheSixthRejectionInARowIsUnderThirtyTwoMinutes(): void
    {
        self::assertSame(
            1_919_999,
            self::waitAfterARejectedConnection(5, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT),
        );
    }

    public function testTheWaitAfterTheSeventhRejectionInARowIsAtLeastThirtyMinutes(): void
    {
        self::assertSame(
            1_800_000,
            self::waitAfterARejectedConnection(6, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT),
        );
    }

    public function testTheWaitAfterTheSeventhRejectionInARowIsUnderSixtyMinutes(): void
    {
        self::assertSame(
            3_599_999,
            self::waitAfterARejectedConnection(6, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT),
        );
    }

    public function testTheWaitAfterTheTwentiethRejectionInARowIsAtLeastThirtyMinutes(): void
    {
        self::assertSame(
            1_800_000,
            self::waitAfterARejectedConnection(19, self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT),
        );
    }

    public function testTheWaitAfterTheTwentiethRejectionInARowIsUnderSixtyMinutes(): void
    {
        self::assertSame(
            3_599_999,
            self::waitAfterARejectedConnection(19, self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT),
        );
    }

    public function testARejectedConnectionCountsInTheRun(): void
    {
        $retry = RejectionSchedule::retryOfARejectedConnection(
            rejectionsInARowBefore: 3,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
        );

        self::assertSame(4, $retry->rejectionsInARow);
    }

    public function testTheFirstRejectionOfARunIsReportedInFull(): void
    {
        $retry = RejectionSchedule::retryOfARejectedConnection(
            rejectionsInARowBefore: 0,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
        );

        self::assertSame(RetryOfARejectedRequestKind::RejectionReportedInFull, $retry->kind);
    }

    public function testALaterRejectionOfARunIsLoggedAsAWarning(): void
    {
        $retry = RejectionSchedule::retryOfARejectedConnection(
            rejectionsInARowBefore: 1,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
        );

        self::assertSame(RetryOfARejectedRequestKind::RejectionLoggedAsAWarning, $retry->kind);
    }

    public function testTheSecondRejectedPollInARowWaitsOutTheRejectionWaitWhenItIsLongerThanThePollingInterval(): void
    {
        $retry = RejectionSchedule::retryOfARejectedPoll(
            rejectionsInARowBefore: 1,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
            pollingIntervalMilliseconds: 30_000,
        );

        self::assertSame(60_000, $retry->waitMilliseconds);
    }

    public function testARejectedPollWaitsOutThePollingIntervalWhenItIsLongerThanTheRejectionWait(): void
    {
        $retry = RejectionSchedule::retryOfARejectedPoll(
            rejectionsInARowBefore: 0,
            randomFraction: self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT,
            pollingIntervalMilliseconds: 300_000,
        );

        self::assertSame(300_000, $retry->waitMilliseconds);
    }

    public function testTheSeventhRejectedPollInARowWaitsUpToSixtyMinutes(): void
    {
        $retry = RejectionSchedule::retryOfARejectedPoll(
            rejectionsInARowBefore: 6,
            randomFraction: self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT,
            pollingIntervalMilliseconds: 300_000,
        );

        self::assertSame(3_599_999, $retry->waitMilliseconds);
    }

    public function testARejectedPollAddsOneToTheRejectionsInARow(): void
    {
        $retry = RejectionSchedule::retryOfARejectedPoll(
            rejectionsInARowBefore: 2,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
            pollingIntervalMilliseconds: 30_000,
        );

        self::assertSame(3, $retry->rejectionsInARow);
    }

    public function testTheFirstRejectedPollOfARunIsReportedInFull(): void
    {
        $retry = RejectionSchedule::retryOfARejectedPoll(
            rejectionsInARowBefore: 0,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
            pollingIntervalMilliseconds: 30_000,
        );

        self::assertSame(RetryOfARejectedRequestKind::RejectionReportedInFull, $retry->kind);
    }

    public function testALaterRejectedPollOfARunIsLoggedAsAWarning(): void
    {
        $retry = RejectionSchedule::retryOfARejectedPoll(
            rejectionsInARowBefore: 1,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
            pollingIntervalMilliseconds: 30_000,
        );

        self::assertSame(RetryOfARejectedRequestKind::RejectionLoggedAsAWarning, $retry->kind);
    }

    public function testTheTelemetryPauseAfterTheFirstRejectedReportIsAtLeast30Seconds(): void
    {
        $pause = RejectionSchedule::telemetryPauseAfterARejectedReport(
            rejectedReportsInARowBefore: 0,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
        );

        self::assertSame(30_000, $pause->pauseMilliseconds);
    }

    public function testTheTelemetryPauseAfterTheFirstRejectedReportIsUnderOneMinute(): void
    {
        $pause = RejectionSchedule::telemetryPauseAfterARejectedReport(
            rejectedReportsInARowBefore: 0,
            randomFraction: self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT,
        );

        self::assertSame(59_999, $pause->pauseMilliseconds);
    }

    public function testTheTelemetryPauseAfterTheThirdRejectedReportInARowIsAtLeastTwoMinutes(): void
    {
        $pause = RejectionSchedule::telemetryPauseAfterARejectedReport(
            rejectedReportsInARowBefore: 2,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
        );

        self::assertSame(120_000, $pause->pauseMilliseconds);
    }

    public function testTheTelemetryPauseAfterTheTwentiethRejectedReportInARowIsUnderSixtyMinutes(): void
    {
        $pause = RejectionSchedule::telemetryPauseAfterARejectedReport(
            rejectedReportsInARowBefore: 19,
            randomFraction: self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT,
        );

        self::assertSame(3_599_999, $pause->pauseMilliseconds);
    }

    public function testARejectedReportCountsInItsRun(): void
    {
        $pause = RejectionSchedule::telemetryPauseAfterARejectedReport(
            rejectedReportsInARowBefore: 2,
            randomFraction: self::RANDOM_FRACTION_OF_THE_SHORTEST_WAIT,
        );

        self::assertSame(3, $pause->rejectedReportsInARow);
    }

    public function testAWaitUnderAMinuteIsNamedInWholeSeconds(): void
    {
        self::assertSame('43 seconds', RejectionSchedule::waitInWords(43_200));
    }

    public function testAWaitOfOneSecondIsNamedInTheSingular(): void
    {
        self::assertSame('1 second', RejectionSchedule::waitInWords(1_000));
    }

    public function testAWaitThatRoundsUpToSixtySecondsIsNamedAsAMinute(): void
    {
        self::assertSame('1 minute', RejectionSchedule::waitInWords(59_999));
    }

    public function testAWaitOfAMinuteIsNamedInTheSingular(): void
    {
        self::assertSame('1 minute', RejectionSchedule::waitInWords(60_000));
    }

    public function testALongerWaitIsNamedInWholeMinutes(): void
    {
        self::assertSame('45 minutes', RejectionSchedule::waitInWords(2_700_000));
    }

    private static function waitAfterARejectedConnection(int $rejectionsInARowBefore, float $randomFraction): int
    {
        return RejectionSchedule::retryOfARejectedConnection($rejectionsInARowBefore, $randomFraction)
            ->waitMilliseconds;
    }
}
