<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\LocalStore;

final readonly class TelemetrySendingPause
{
    public function __construct(
        private int $recordedAtEpochMilliseconds,
        private int $untilEpochMilliseconds,
        private ?int $rejectionStatus,
        public int $rejectedReportsInARow,
    ) {}

    public function epochMillisecondsSendingIsHeldUntil(int $nowEpochMilliseconds): int
    {
        $wasRecordedByAClockSetBackSince = $this->recordedAtEpochMilliseconds > $nowEpochMilliseconds;

        return $wasRecordedByAClockSetBackSince ? 0 : $this->untilEpochMilliseconds;
    }

    public function withTheRunOfRejectedReportsEnded(): self
    {
        return new self($this->recordedAtEpochMilliseconds, $this->untilEpochMilliseconds, $this->rejectionStatus, 0);
    }

    public function toJson(): string
    {
        return json_encode(
            [
                'recordedAt' => $this->recordedAtEpochMilliseconds,
                'until' => $this->untilEpochMilliseconds,
                'refusalStatus' => $this->rejectionStatus,
                'rejectedReportsInARow' => $this->rejectedReportsInARow,
            ],
            JSON_THROW_ON_ERROR,
        );
    }

    public static function fromJson(string $json): ?self
    {
        $fileContents = json_decode($json, associative: true);
        if (!is_array($fileContents)) {
            return null;
        }

        $recordedAt = $fileContents['recordedAt'] ?? null;
        $until = $fileContents['until'] ?? null;
        $rejectionStatus = $fileContents['refusalStatus'] ?? null;
        $rejectedReportsInARow = $fileContents['rejectedReportsInARow'] ?? null;

        $isWhatTheSdkStores = StoredNumber::isEpochMilliseconds($recordedAt)
            && StoredNumber::isEpochMilliseconds($until)
            && ($rejectionStatus === null || is_int($rejectionStatus))
            && is_int($rejectedReportsInARow)
            && $rejectedReportsInARow >= 0;

        return $isWhatTheSdkStores
            ? new self($recordedAt, $until, $rejectionStatus, $rejectedReportsInARow)
            : null;
    }
}
