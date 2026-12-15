<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Polling;

use ConfigDirector\Internal\Connection\RejectedAnswer;
use ConfigDirector\Internal\Connection\RetryOfARejectedRequest;

final readonly class PollRejection
{
    public function __construct(
        public RejectedAnswer $answer,
        public RetryOfARejectedRequest $retry,
    ) {}
}
