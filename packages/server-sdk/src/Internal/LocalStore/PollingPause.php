<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\LocalStore;

final readonly class PollingPause
{
    public function __construct(
        public string $sessionId,
        public int $recordedAtEpochMilliseconds,
        public int $untilEpochMilliseconds,
        public bool $pollFailed,
        public ?int $statusOfTheFailedPoll,
        public int $rejectionsInARow,
    ) {}

    public function withTheRunOfRejectionsEnded(): self
    {
        return new self(
            $this->sessionId,
            $this->recordedAtEpochMilliseconds,
            $this->untilEpochMilliseconds,
            $this->pollFailed,
            $this->statusOfTheFailedPoll,
            0,
        );
    }

    public function epochMillisecondsPollsAreHeldUntil(int $nowEpochMilliseconds): int
    {
        $wasRecordedByAClockSetBackSince = $this->recordedAtEpochMilliseconds > $nowEpochMilliseconds;

        return $wasRecordedByAClockSetBackSince ? 0 : $this->untilEpochMilliseconds;
    }

    public function toJson(): string
    {
        return json_encode(
            [
                'sessionId' => $this->sessionId,
                'recordedAt' => $this->recordedAtEpochMilliseconds,
                'until' => $this->untilEpochMilliseconds,
                'pollFailed' => $this->pollFailed,
                'refusalStatus' => $this->statusOfTheFailedPoll,
                'rejectionsInARow' => $this->rejectionsInARow,
            ],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    public static function fromJson(string $json): ?self
    {
        $fileContents = json_decode($json, associative: true);
        if (!is_array($fileContents)) {
            return null;
        }

        $sessionId = $fileContents['sessionId'] ?? null;
        $recordedAt = $fileContents['recordedAt'] ?? null;
        $until = $fileContents['until'] ?? null;
        $pollFailed = $fileContents['pollFailed'] ?? null;
        $statusOfTheFailedPoll = $fileContents['refusalStatus'] ?? null;
        $rejectionsInARow = $fileContents['rejectionsInARow'] ?? null;
        $hasEveryField = is_string($sessionId)
            && $sessionId !== ''
            && StoredNumber::isEpochMilliseconds($recordedAt)
            && StoredNumber::isEpochMilliseconds($until)
            && is_bool($pollFailed)
            && ($statusOfTheFailedPoll === null || is_int($statusOfTheFailedPoll))
            && is_int($rejectionsInARow)
            && $rejectionsInARow >= 0;

        return $hasEveryField
            ? new self($sessionId, $recordedAt, $until, $pollFailed, $statusOfTheFailedPoll, $rejectionsInARow)
            : null;
    }
}
