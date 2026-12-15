<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Streaming;

use ConfigDirector\Internal\Connection\RejectedAnswer;
use ConfigDirector\Internal\Connection\RejectionSchedule;

final readonly class StreamEnd
{
    private const int TOO_MANY_REQUESTS_STATUS = 429;

    private function __construct(
        public StreamEndKind $kind,
        public string $cause,
        public ?int $millisecondsTheServerAskedToWait = null,
    ) {}

    public static function unreachable(string $cause): self
    {
        return new self(StreamEndKind::Unreachable, $cause);
    }

    public static function withStatus(
        int $status,
        string $detail,
        ?int $millisecondsNamedByRetryAfter,
    ): self|RejectedAnswer {
        return match (true) {
            RejectionSchedule::isRejectionStatus($status) => new RejectedAnswer($status, $detail),
            $status === self::TOO_MANY_REQUESTS_STATUS => new self(
                StreamEndKind::Throttled,
                $detail,
                millisecondsTheServerAskedToWait: $millisecondsNamedByRetryAfter,
            ),
            default => new self(StreamEndKind::OtherErrorStatus, $detail),
        };
    }

    public static function dropped(string $cause, ?int $millisecondsNamedByTheStream): self
    {
        return new self(
            StreamEndKind::Dropped,
            $cause,
            millisecondsTheServerAskedToWait: $millisecondsNamedByTheStream,
        );
    }

    public static function payloadNotStored(): self
    {
        return new self(StreamEndKind::PayloadNotStored, 'a payload could not be written to the local store');
    }
}
