<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Polling;

use ConfigDirector\Internal\Connection\RejectedAnswer;
use ConfigDirector\Internal\Connection\RejectionSchedule;

final readonly class PollAnswer
{
    /**
     * @param array<array-key, mixed> $payload
     */
    private function __construct(
        public PollAnswerKind $kind,
        public array $payload = [],
        public ?int $status = null,
        public string $detail = '',
        public ?RetryAfterHeader $retryAfterHeader = null,
    ) {}

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function payload(array $payload): self
    {
        return new self(PollAnswerKind::Payload, $payload);
    }

    public static function unchanged(): self
    {
        return new self(PollAnswerKind::Unchanged);
    }

    public static function withStatus(
        int $status,
        string $detail,
        ?RetryAfterHeader $retryAfterHeader,
    ): self|RejectedAnswer {
        return match (true) {
            RejectionSchedule::isRejectionStatus($status) => new RejectedAnswer($status, $detail),
            $status === 429 => new self(
                PollAnswerKind::Throttled,
                status: $status,
                detail: $detail,
                retryAfterHeader: $retryAfterHeader,
            ),
            default => new self(
                PollAnswerKind::OtherErrorStatus,
                status: $status,
                detail: $detail,
                retryAfterHeader: $retryAfterHeader,
            ),
        };
    }

    public static function unanswered(string $detail): self
    {
        return new self(PollAnswerKind::Unanswered, detail: $detail);
    }

    public static function timedOut(string $detail): self
    {
        return new self(PollAnswerKind::TimedOut, detail: $detail);
    }

    public static function unreadable(string $detail): self
    {
        return new self(PollAnswerKind::Unreadable, detail: $detail);
    }
}
