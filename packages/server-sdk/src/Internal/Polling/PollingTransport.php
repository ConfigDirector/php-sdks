<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Polling;

use ConfigDirector\ConfigDirectorConnectionException;
use ConfigDirector\Internal\Connection\RejectedAnswer;
use ConfigDirector\Internal\Connection\RejectionSchedule;
use ConfigDirector\Internal\Connection\RetryOfARejectedRequestKind;
use ConfigDirector\Internal\Connection\UndeliveredPayload;
use ConfigDirector\Internal\Identity\SessionId;
use ConfigDirector\Internal\LocalStore\LocalStore;
use ConfigDirector\Internal\LocalStore\PollingPause;
use ConfigDirector\Internal\LocalStore\RefreshLock;
use ConfigDirector\Internal\LocalStore\StoredPayload;
use ConfigDirector\Internal\LocalStore\UnfilledStore;
use ConfigDirector\Internal\Time\ClientLifetime;
use ConfigDirector\Internal\Time\Clock;
use Psr\Log\LoggerInterface;

final class PollingTransport
{
    private const int ONE_HOUR_MILLISECONDS = 3_600_000;

    private const int MILLISECONDS_BETWEEN_LOOKS_AT_THE_STORE = 1_000;

    private ?int $pollDueAtMonotonicMilliseconds = null;

    private ?int $lookedAtTheStoreAtMonotonicMilliseconds = null;

    private bool $isClosed = false;

    /**
     * @param \Closure(): float $randomFraction
     * @param \Closure(ConfigDirectorConnectionException): void $reportRejectedPoll
     * @param \Closure(StoredPayload): void $reportPayloadReceivedByAPoll
     */
    public function __construct(
        private readonly LocalStore $store,
        private readonly PollingEndpoint $endpoint,
        private readonly PollingInterval $pollingInterval,
        private readonly int $timeoutMilliseconds,
        private readonly ClientLifetime $clientLifetime,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly \Closure $randomFraction,
        private readonly \Closure $reportRejectedPoll,
        private readonly \Closure $reportPayloadReceivedByAPoll,
    ) {}

    public function storedPayloadForInitialization(): StoredPayload|UndeliveredPayload
    {
        $now = $this->clock->epochMilliseconds();
        $storedPayload = $this->store->storedPayload();
        $pollingPause = $storedPayload === null ? $this->store->pollingPause($this->endpoint->url) : null;
        $isPausedAfterAFailedPoll = $pollingPause !== null
            && $pollingPause->pollFailed
            && $now < $pollingPause->epochMillisecondsPollsAreHeldUntil($now);
        if ($storedPayload !== null || $isPausedAfterAFailedPoll) {
            $this->expectTheNextPollAt($this->epochMillisecondsThePollIsDue($storedPayload, $now));

            return $storedPayload ?? UndeliveredPayload::FailedPollOnRecord;
        }

        $pollAttempt = null;
        $filledStore = $this->store->storedPayloadFilledWithin(
            $this->timeoutMilliseconds,
            function (int $remainingMilliseconds, RefreshLock $refreshLock) use (&$pollAttempt): ?StoredPayload {
                $pollAttempt = $this->pollAttemptedUnder(
                    $refreshLock,
                    storedPayload: null,
                    timeLimitMilliseconds: $remainingMilliseconds,
                );

                return $pollAttempt->freshPayload;
            },
        );
        if ($pollAttempt instanceof PollAttempt) {
            $this->expectTheNextPollAt($pollAttempt->nextPollDueAtEpochMilliseconds);
            $this->logAndReportTheFailureOf($pollAttempt);
            $this->reportThePayloadTheServerSent(
                $pollAttempt,
                $filledStore instanceof StoredPayload ? $filledStore : null,
            );
        } else {
            $this->expectTheNextPollAt($this->epochMillisecondsThePollIsDue(
                $filledStore instanceof StoredPayload ? $filledStore : null,
                $this->clock->epochMilliseconds(),
            ));
        }
        if ($filledStore instanceof StoredPayload) {
            return $filledStore;
        }

        $pollWasUnsentBecause = $pollAttempt instanceof PollAttempt ? $pollAttempt->unsentBecause : null;

        return match ($filledStore) {
            UnfilledStore::RefreshLockHeldPastTheTimeout => UndeliveredPayload::WaitReachedTheTimeout,
            UnfilledStore::UnusableAsItsErrorLineSays => UndeliveredPayload::ReasonLoggedAsAnError,
            UnfilledStore::NothingFetched => match ($pollWasUnsentBecause) {
                UnsentPoll::NoTimeLeft => UndeliveredPayload::WaitReachedTheTimeout,
                UnsentPoll::NotDue => $this->reasonNoValuesAreDeliveredWhileThePollIsNotDue(),
                UnsentPoll::PollingPauseNotRecorded => UndeliveredPayload::ReasonLoggedAsAnError,
                null => UndeliveredPayload::ReasonLoggedAsAnError,
            },
        };
    }

    public function storedPayloadFoundByAReadInALongRunningProcess(): ?StoredPayload
    {
        $nowMonotonicMilliseconds = $this->clock->monotonicMilliseconds();
        $hasLookedAtTheStoreRecently = $this->lookedAtTheStoreAtMonotonicMilliseconds !== null
            && $nowMonotonicMilliseconds - $this->lookedAtTheStoreAtMonotonicMilliseconds
                < self::MILLISECONDS_BETWEEN_LOOKS_AT_THE_STORE;
        $isInALongRunningProcess = $this->clientLifetime->showsALongRunningProcess();
        if ($this->isClosed || !$isInALongRunningProcess || $hasLookedAtTheStoreRecently) {
            return null;
        }

        $this->lookedAtTheStoreAtMonotonicMilliseconds = $nowMonotonicMilliseconds;
        $storedPayload = $this->store->storedPayload();
        $now = $this->clock->epochMilliseconds();
        $freshUntil = $storedPayload?->epochMillisecondsFreshUntil($this->pollingInterval->milliseconds(), $now) ?? 0;
        if ($now < $freshUntil) {
            $this->expectTheNextPollAt($freshUntil);
        }

        return $this->payloadStoredByThePollThatIsDue() ?? $storedPayload;
    }

    public function close(): void
    {
        $this->payloadStoredByThePollThatIsDue();
        $this->isClosed = true;
    }

    private function payloadStoredByThePollThatIsDue(): ?StoredPayload
    {
        $isDue = $this->pollDueAtMonotonicMilliseconds !== null
            && $this->clock->monotonicMilliseconds() >= $this->pollDueAtMonotonicMilliseconds;
        if ($this->isClosed || !$isDue) {
            return null;
        }

        $refreshLock = $this->store->refreshLockAcquiredWithin(timeoutMilliseconds: 0);
        if ($refreshLock === null) {
            $this->expectTheNextPollAt($this->clock->epochMilliseconds() + $this->pollingInterval->milliseconds());

            return null;
        }

        try {
            $pollAttempt = $this->pollAttemptedUnder(
                $refreshLock,
                $this->store->storedPayload(),
                $this->timeoutMilliseconds,
            );
            $payloadStored = $pollAttempt->freshPayload !== null
                && $refreshLock->replaceStoredPayload($pollAttempt->freshPayload)
                    ? $pollAttempt->freshPayload
                    : null;
        } finally {
            $refreshLock->release();
        }

        $this->expectTheNextPollAt($pollAttempt->nextPollDueAtEpochMilliseconds);
        $this->logAndReportTheFailureOf($pollAttempt);
        $this->reportThePayloadTheServerSent($pollAttempt, $payloadStored);

        return $payloadStored;
    }

    private function reasonNoValuesAreDeliveredWhileThePollIsNotDue(): UndeliveredPayload
    {
        $theLastPollFailed = $this->store->pollingPause($this->endpoint->url)->pollFailed ?? true;
        if ($theLastPollFailed) {
            return UndeliveredPayload::FailedPollOnRecord;
        }

        return $this->store->holdsAPayloadFile()
            ? UndeliveredPayload::ReasonLoggedAsAnError
            : UndeliveredPayload::LastPollLeftNoValues;
    }

    private function reportThePayloadTheServerSent(PollAttempt $pollAttempt, ?StoredPayload $payloadStored): void
    {
        if ($payloadStored !== null && $pollAttempt->freshPayloadCameFromTheServer) {
            ($this->reportPayloadReceivedByAPoll)($payloadStored);
        }
    }

    private function expectTheNextPollAt(int $epochMilliseconds): void
    {
        $this->pollDueAtMonotonicMilliseconds = $this->clock->monotonicMilliseconds()
            + $epochMilliseconds
            - $this->clock->epochMilliseconds();
    }

    private function epochMillisecondsThePollIsDue(?StoredPayload $storedPayload, int $now): int
    {
        $freshUntil = $storedPayload?->epochMillisecondsFreshUntil($this->pollingInterval->milliseconds(), $now) ?? 0;
        if ($now < $freshUntil) {
            return $freshUntil;
        }

        return $this->store->pollingPause($this->endpoint->url)?->epochMillisecondsPollsAreHeldUntil($now) ?? 0;
    }

    private function pollAttemptedUnder(
        RefreshLock $refreshLock,
        ?StoredPayload $storedPayload,
        int $timeLimitMilliseconds,
    ): PollAttempt {
        $now = $this->clock->epochMilliseconds();
        $pollDueAt = $this->epochMillisecondsThePollIsDue($storedPayload, $now);
        if ($timeLimitMilliseconds < 1) {
            return PollAttempt::unsent(UnsentPoll::NoTimeLeft, $pollDueAt);
        }
        if ($now < $pollDueAt) {
            return PollAttempt::unsent(UnsentPoll::NotDue, $pollDueAt);
        }

        $pollingIntervalMilliseconds = $this->pollingInterval->milliseconds();
        $pollingPauseOnRecord = $this->store->pollingPause($this->endpoint->url);
        $sessionId = $storedPayload->sessionId ?? $pollingPauseOnRecord->sessionId ?? SessionId::newlyGenerated();
        $rejectionsInARow = $pollingPauseOnRecord->rejectionsInARow ?? 0;
        $pauseWhileThePollIsUnanswered = new PollingPause(
            sessionId: $sessionId,
            recordedAtEpochMilliseconds: $now,
            untilEpochMilliseconds: $now + $pollingIntervalMilliseconds,
            pollFailed: false,
            statusOfTheFailedPoll: null,
            rejectionsInARow: $rejectionsInARow,
        );
        if (!$refreshLock->recordPollingPause($this->endpoint->url, $pauseWhileThePollIsUnanswered)) {
            return PollAttempt::unsent(
                UnsentPoll::PollingPauseNotRecorded,
                $pauseWhileThePollIsUnanswered->untilEpochMilliseconds,
            );
        }

        $timestampOfTheStoredPayload = $storedPayload->payload['timestamp'] ?? null;
        $answer = $this->answerRetriedOnceWhenUnanswered(
            $sessionId,
            is_string($timestampOfTheStoredPayload) ? $timestampOfTheStoredPayload : null,
            $timeLimitMilliseconds,
        );
        $answeredAt = $this->clock->epochMilliseconds();
        if ($answer instanceof RejectedAnswer) {
            return $this->rejectedPollAttempt(
                $refreshLock,
                new PollRejection(
                    $answer,
                    RejectionSchedule::retryOfARejectedPoll(
                        $rejectionsInARow,
                        ($this->randomFraction)(),
                        $pollingIntervalMilliseconds,
                    ),
                ),
                $sessionId,
                $answeredAt,
            );
        }

        $pauseAfterTheFailedPollOf = static fn(int $pauseMilliseconds): PollingPause => new PollingPause(
            sessionId: $sessionId,
            recordedAtEpochMilliseconds: $answeredAt,
            untilEpochMilliseconds: $answeredAt + $pauseMilliseconds,
            pollFailed: true,
            statusOfTheFailedPoll: $answer->status,
            rejectionsInARow: $rejectionsInARow,
        );

        return match ($answer->kind) {
            PollAnswerKind::Payload => $this->afterEndingTheRunOfRejections(
                $refreshLock,
                $pauseWhileThePollIsUnanswered,
                PollAttempt::answeredWithAPayload(
                    new StoredPayload(
                        StoredPayload::payloadAfterReceiving($answer->payload, $storedPayload),
                        $answeredAt,
                        $sessionId,
                    ),
                    $answeredAt + $pollingIntervalMilliseconds,
                ),
            ),
            PollAnswerKind::Unchanged => $storedPayload === null
                ? $this->failedPollAttempt(
                    $refreshLock,
                    $pauseAfterTheFailedPollOf($pollingIntervalMilliseconds),
                    self::failureWithStatus(204),
                )
                : $this->afterEndingTheRunOfRejections(
                    $refreshLock,
                    $pauseWhileThePollIsUnanswered,
                    PollAttempt::answeredThatNothingChanged(
                        new StoredPayload($storedPayload->payload, $answeredAt, $sessionId),
                        $answeredAt + $pollingIntervalMilliseconds,
                    ),
                ),
            PollAnswerKind::Throttled => $this->failedPollAttempt(
                $refreshLock,
                $pauseAfterTheFailedPollOf(max(
                    $pollingIntervalMilliseconds,
                    min(self::retryAfterMillisecondsOf($answer, $answeredAt), self::ONE_HOUR_MILLISECONDS),
                )),
                self::failureWithStatus($answer->status),
            ),
            PollAnswerKind::OtherErrorStatus => $this->failedPollAttempt(
                $refreshLock,
                $pauseAfterTheFailedPollOf($pollingIntervalMilliseconds),
                self::failureWithStatus($answer->status),
            ),
            PollAnswerKind::Unanswered, PollAnswerKind::TimedOut => $this->failedPollAttempt(
                $refreshLock,
                $pauseAfterTheFailedPollOf($pollingIntervalMilliseconds),
                new ConfigDirectorConnectionException("Connection failed with error: {$answer->detail}."),
            ),
            PollAnswerKind::Unreadable => $this->failedPollAttempt(
                $refreshLock,
                $pauseAfterTheFailedPollOf($pollingIntervalMilliseconds),
                new ConfigDirectorConnectionException(
                    "Failed to parse the response from the server: {$answer->detail}",
                ),
            ),
        };
    }

    private function answerRetriedOnceWhenUnanswered(
        string $sessionId,
        ?string $lastUpdateTimestamp,
        int $timeLimitMilliseconds,
    ): PollAnswer|RejectedAnswer {
        $startedAt = hrtime(true);
        $answer = $this->endpoint->answerToAPoll($sessionId, $lastUpdateTimestamp, $timeLimitMilliseconds);
        $remainingMilliseconds = $timeLimitMilliseconds - intdiv(hrtime(true) - $startedAt, 1_000_000);
        $isUnanswered = $answer instanceof PollAnswer && $answer->kind === PollAnswerKind::Unanswered;
        if (!$isUnanswered || $remainingMilliseconds < 1) {
            return $answer;
        }

        $this->logger->debug(
            '[PollingTransport] The poll got no answer and is sent again at once',
            ['cause' => $answer->detail],
        );

        return $this->endpoint->answerToAPoll($sessionId, $lastUpdateTimestamp, $remainingMilliseconds);
    }

    private function afterEndingTheRunOfRejections(
        RefreshLock $refreshLock,
        PollingPause $pauseWhileThePollWasUnanswered,
        PollAttempt $acceptedPollAttempt,
    ): PollAttempt {
        if ($pauseWhileThePollWasUnanswered->rejectionsInARow > 0) {
            $refreshLock->recordPollingPause(
                $this->endpoint->url,
                $pauseWhileThePollWasUnanswered->withTheRunOfRejectionsEnded(),
            );
        }

        return $acceptedPollAttempt;
    }

    private function rejectedPollAttempt(
        RefreshLock $refreshLock,
        PollRejection $rejection,
        string $sessionId,
        int $answeredAt,
    ): PollAttempt {
        $pauseAfterTheRejection = new PollingPause(
            sessionId: $sessionId,
            recordedAtEpochMilliseconds: $answeredAt,
            untilEpochMilliseconds: $answeredAt + $rejection->retry->waitMilliseconds,
            pollFailed: true,
            statusOfTheFailedPoll: $rejection->answer->status,
            rejectionsInARow: $rejection->retry->rejectionsInARow,
        );
        $refreshLock->recordPollingPause($this->endpoint->url, $pauseAfterTheRejection);

        return PollAttempt::rejected($rejection, $pauseAfterTheRejection->untilEpochMilliseconds);
    }

    private function failedPollAttempt(
        RefreshLock $refreshLock,
        PollingPause $pollingPause,
        ConfigDirectorConnectionException $failure,
    ): PollAttempt {
        $refreshLock->recordPollingPause($this->endpoint->url, $pollingPause);

        return PollAttempt::failed($failure, $pollingPause->untilEpochMilliseconds);
    }

    private function logAndReportTheFailureOf(PollAttempt $pollAttempt): void
    {
        $failure = $pollAttempt->failure;
        match (true) {
            $failure === null => null,
            $failure instanceof PollRejection => $this->logAndReportThe($failure),
            default => $this->logger->error('[PollingTransport] Error during polling:', ['exception' => $failure]),
        };
    }

    private function logAndReportThe(PollRejection $rejection): void
    {
        match ($rejection->retry->kind) {
            RetryOfARejectedRequestKind::RejectionReportedInFull => $this->reportTheRejectionInFull($rejection),
            RetryOfARejectedRequestKind::RejectionLoggedAsAWarning => $this->logger->warning(
                '[PollingTransport] ' . RejectionSchedule::warningOfALaterRejection(
                    $rejection->answer,
                    $rejection->retry->waitMilliseconds,
                ),
                [
                    'status' => $rejection->answer->status,
                    'wait' => RejectionSchedule::waitInWords($rejection->retry->waitMilliseconds),
                ],
            ),
        };
    }

    private function reportTheRejectionInFull(PollRejection $rejection): void
    {
        $error = RejectionSchedule::errorOfTheFirstRejection($rejection->answer, $rejection->retry->waitMilliseconds);
        $this->logger->error('[PollingTransport] The connection was rejected.', ['exception' => $error]);
        ($this->reportRejectedPoll)($error);
    }

    private static function failureWithStatus(?int $status): ConfigDirectorConnectionException
    {
        return new ConfigDirectorConnectionException("Connection failed with status: {$status}", $status);
    }

    private static function retryAfterMillisecondsOf(PollAnswer $answer, int $nowEpochMilliseconds): int
    {
        return ($answer->retryAfterHeader?->secondsToWaitFrom($nowEpochMilliseconds) ?? 0) * 1_000;
    }
}
