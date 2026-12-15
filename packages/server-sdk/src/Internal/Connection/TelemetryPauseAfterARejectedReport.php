<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Connection;

final readonly class TelemetryPauseAfterARejectedReport
{
    public function __construct(
        public int $rejectedReportsInARow,
        public int $pauseMilliseconds,
    ) {}
}
