<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Connection;

enum RetryOfARejectedRequestKind
{
    case RejectionReportedInFull;
    case RejectionLoggedAsAWarning;
}
