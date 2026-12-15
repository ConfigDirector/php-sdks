<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Connection;

final readonly class RetryOfARejectedRequest
{
    public function __construct(
        public RetryOfARejectedRequestKind $kind,
        public int $rejectionsInARow,
        public int $waitMilliseconds,
    ) {}
}
