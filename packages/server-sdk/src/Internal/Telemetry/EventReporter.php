<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

use ConfigDirector\Internal\Connection\RejectionSchedule;
use ConfigDirector\Internal\Connection\TelemetryPauseAfterARejectedReport;
use ConfigDirector\Internal\LocalStore\ExclusiveTelemetryLock;
use ConfigDirector\Internal\LocalStore\LocalStore;
use ConfigDirector\Internal\LocalStore\SharedTelemetryLock;
use ConfigDirector\Internal\LocalStore\StoredTelemetry;
use ConfigDirector\Internal\LocalStore\TelemetrySendingPause;
use ConfigDirector\Internal\Time\Clock;
use Psr\Log\LoggerInterface;

final readonly class EventReporter
{
    private const int TIME_LIMIT_OF_THE_REPORTS_OF_ONE_SEND_MILLISECONDS = 5_000;

    /**
     * @param \Closure(): float $randomFraction
     */
    public function __construct(
        private TelemetryEndpoint $endpoint,
        private int $eventQueueLimit,
        private Clock $clock,
        private \Closure $randomFraction,
        private LoggerInterface $logger,
    ) {}

    public function emptyTelemetryCollectingSince(int $epochMilliseconds): CollectedTelemetry
    {
        return new CollectedTelemetry($this->eventQueueLimit, $epochMilliseconds, $this->endpoint->metaContext);
    }

    public function sendingIsPausedUnder(SharedTelemetryLock|ExclusiveTelemetryLock $telemetryLock): bool
    {
        $now = $this->clock->epochMilliseconds();
        $sendingPause = $telemetryLock->sendingPause($this->endpoint->url);

        return $sendingPause !== null && $now < $sendingPause->epochMillisecondsSendingIsHeldUntil($now);
    }

    public function send(StoredTelemetry $storedTelemetry, LocalStore $store): void
    {
        $now = $this->clock->epochMilliseconds();
        $reports = new ReportsPerMetaContext($this->endpoint->metaContext, $this->eventQueueLimit, $now);
        foreach ($storedTelemetry->telemetryFileLinesReadOnce() as $telemetryFileLine) {
            $reports->addTelemetryOfTheFileLine($telemetryFileLine);
        }
        $reports->countAsDroppedUnderTheSender($storedTelemetry->droppedCountsReadOnce());

        if ($reports->trackedEventsLeftOut() > 0) {
            $this->logger->warning(TrackedEventWarning::ReportAlreadyFull->messageOfTheFirstInABatch());
        }

        $reportsNotYetAnswered = $reports->reportsHoldingTelemetry();
        $timeLimitEndsAtMonotonicMilliseconds = $this->clock->monotonicMilliseconds()
            + self::TIME_LIMIT_OF_THE_REPORTS_OF_ONE_SEND_MILLISECONDS;
        while ($reportsNotYetAnswered !== []) {
            $boundedReport = $this->endpoint->boundedReportOf($reportsNotYetAnswered[0], $now);
            $this->logTheEntriesLeftOutOf($boundedReport);
            $millisecondsLeft = $timeLimitEndsAtMonotonicMilliseconds - $this->clock->monotonicMilliseconds();
            $answer = $this->endpoint->answerTo($boundedReport, max(1, $millisecondsLeft));
            $reportsNotYetAnswered = match ($answer->kind) {
                ReportAnswerKind::Accepted => $this->reportsLeftAfterTheFirstWasAccepted(
                    $reportsNotYetAnswered,
                    $store,
                ),
                ReportAnswerKind::OtherErrorStatus => $this->reportsLeftAfterDiscardingTheFirstAnsweredWith(
                    $answer,
                    $reportsNotYetAnswered,
                    $store,
                ),
                ReportAnswerKind::Rejected => $this->noReportsLeftAfterPausingTelemetryOnTheRejectionSchedule(
                    $answer,
                    $store,
                ),
                ReportAnswerKind::Unanswered => $this->noReportsLeftAfterDiscardingThoseLeftUnansweredBy(
                    $answer,
                    $reportsNotYetAnswered,
                    $store,
                ),
            };
        }
    }

    private function logTheEntriesLeftOutOf(BoundedTelemetryReport $boundedReport): void
    {
        match ($boundedReport->outcome) {
            BoundedTelemetryReportOutcome::Whole => null,
            BoundedTelemetryReportOutcome::EntriesLeftOut => $this->logger->warning(
                '[EventReporter] The telemetry report reached the telemetry report size limit of '
                . TelemetryReportSizeLimit::LIMIT_BYTES . ' bytes. {evaluations} evaluations and {capturedContexts} '
                . 'captured contexts were not reported.',
                [
                    'evaluations' => $boundedReport->evaluationsLeftOut,
                    'capturedContexts' => $boundedReport->capturedContextsLeftOut,
                ],
            ),
        };
    }

    /**
     * @param non-empty-list<CollectedTelemetry> $reports
     *
     * @return list<CollectedTelemetry>
     */
    private function reportsLeftAfterTheFirstWasAccepted(array $reports, LocalStore $store): array
    {
        $this->logger->debug('[EventReporter] Telemetry report successfully sent.');
        $this->endTheRunOfRejectedReports($store);

        return array_slice($reports, 1);
    }

    private function endTheRunOfRejectedReports(LocalStore $store): void
    {
        $store->whileHoldingTheTelemetryLockExclusive(function (ExclusiveTelemetryLock $telemetryLock): void {
            $sendingPause = $telemetryLock->sendingPause($this->endpoint->url);
            if ($sendingPause === null || $sendingPause->rejectedReportsInARow === 0) {
                return;
            }

            $telemetryLock->recordSendingPause($this->endpoint->url, $sendingPause->withTheRunOfRejectedReportsEnded());
        });
    }

    /**
     * @param non-empty-list<CollectedTelemetry> $reports
     *
     * @return list<CollectedTelemetry>
     */
    private function reportsLeftAfterDiscardingTheFirstAnsweredWith(
        ReportAnswer $answer,
        array $reports,
        LocalStore $store,
    ): array {
        $this->logger->warning(
            '[EventReporter] The telemetry endpoint responded with status {status}. The events in this report were '
            . 'discarded.',
            ['status' => $answer->status],
        );
        $this->countAsDropped([$reports[0]], $store);

        return array_slice($reports, 1);
    }

    /**
     * @param non-empty-list<CollectedTelemetry> $reports
     *
     * @return array{}
     */
    private function noReportsLeftAfterDiscardingThoseLeftUnansweredBy(
        ReportAnswer $answer,
        array $reports,
        LocalStore $store,
    ): array {
        $this->logger->warning(
            '[EventReporter] Error attempting to send telemetry data: {error}',
            ['error' => $answer->detail],
        );
        $this->countAsDropped($reports, $store);

        return [];
    }

    /**
     * @return array{}
     */
    private function noReportsLeftAfterPausingTelemetryOnTheRejectionSchedule(
        ReportAnswer $rejection,
        LocalStore $store,
    ): array {
        $pause = $store->whileHoldingTheTelemetryLockExclusive(
            function (ExclusiveTelemetryLock $telemetryLock) use ($rejection): TelemetryPauseAfterARejectedReport {
                $pause = RejectionSchedule::telemetryPauseAfterARejectedReport(
                    $telemetryLock->sendingPause($this->endpoint->url)->rejectedReportsInARow ?? 0,
                    ($this->randomFraction)(),
                );
                $now = $this->clock->epochMilliseconds();
                $telemetryLock->recordSendingPause(
                    $this->endpoint->url,
                    new TelemetrySendingPause(
                        recordedAtEpochMilliseconds: $now,
                        untilEpochMilliseconds: $now + $pause->pauseMilliseconds,
                        rejectionStatus: $rejection->status,
                        rejectedReportsInARow: $pause->rejectedReportsInARow,
                    ),
                );
                $telemetryLock->discardStoredTelemetry();

                return $pause;
            },
        );
        if ($pause === null) {
            return [];
        }

        $this->logger->warning(
            '[EventReporter] A telemetry report was rejected with status {status}. Telemetry is paused for {pause}.',
            ['status' => $rejection->status, 'pause' => RejectionSchedule::waitInWords($pause->pauseMilliseconds)],
        );

        return [];
    }

    /**
     * @param list<CollectedTelemetry> $unsentReports
     */
    private function countAsDropped(array $unsentReports, LocalStore $store): void
    {
        $evaluations = 0;
        $capturedContexts = 0;
        foreach ($unsentReports as $unsentReport) {
            $evaluations += $unsentReport->evaluationsCollected();
            $capturedContexts += $unsentReport->capturedContextsCollected();
        }

        $store->whileHoldingTheTelemetryLockShared(
            static function (SharedTelemetryLock $telemetryLock) use ($evaluations, $capturedContexts): void {
                $telemetryLock->countAsDropped($evaluations, $capturedContexts);
            },
        );
    }
}
