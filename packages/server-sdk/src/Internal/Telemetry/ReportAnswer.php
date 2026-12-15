<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

use ConfigDirector\Internal\Connection\RejectionSchedule;

final readonly class ReportAnswer
{
    private const int REPORT_TOO_LARGE_STATUS = 413;

    private function __construct(
        public ReportAnswerKind $kind,
        public ?int $status = null,
        public string $detail = '',
    ) {}

    public static function withStatus(int $status): self
    {
        $kind = match (true) {
            $status >= 200 && $status < 300 => ReportAnswerKind::Accepted,
            $status === self::REPORT_TOO_LARGE_STATUS => ReportAnswerKind::OtherErrorStatus,
            RejectionSchedule::isRejectionStatus($status) => ReportAnswerKind::Rejected,
            default => ReportAnswerKind::OtherErrorStatus,
        };

        return new self($kind, status: $status);
    }

    public static function unanswered(string $detail): self
    {
        return new self(ReportAnswerKind::Unanswered, detail: $detail);
    }
}
