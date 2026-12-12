<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

enum BoundedTelemetryReportOutcome
{
    case Whole;
    case EntriesLeftOut;
}
