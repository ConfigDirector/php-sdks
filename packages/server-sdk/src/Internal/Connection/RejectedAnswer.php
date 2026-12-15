<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Connection;

final readonly class RejectedAnswer
{
    public function __construct(
        public int $status,
        public string $serverAnswer,
    ) {}
}
