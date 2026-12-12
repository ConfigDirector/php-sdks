<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

final readonly class BoundedTelemetryReport
{
    /** @var \SensitiveParameterValue<string> */
    private \SensitiveParameterValue $bodyKeptOutOfDumps;

    private function __construct(
        public BoundedTelemetryReportOutcome $outcome,
        #[\SensitiveParameter]
        string $body,
        public int $evaluationsLeftOut,
        public int $capturedContextsLeftOut,
    ) {
        $this->bodyKeptOutOfDumps = new \SensitiveParameterValue($body);
    }

    public static function of(
        #[\SensitiveParameter]
        string $body,
        int $evaluationsLeftOut,
        int $capturedContextsLeftOut,
    ): self {
        $outcome = $evaluationsLeftOut === 0 && $capturedContextsLeftOut === 0
            ? BoundedTelemetryReportOutcome::Whole
            : BoundedTelemetryReportOutcome::EntriesLeftOut;

        return new self($outcome, $body, $evaluationsLeftOut, $capturedContextsLeftOut);
    }

    public function body(): string
    {
        return $this->bodyKeptOutOfDumps->getValue();
    }
}
