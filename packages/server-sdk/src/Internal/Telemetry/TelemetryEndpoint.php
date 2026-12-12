<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

use ConfigDirector\Internal\Connection\JsonPostRequest;
use ConfigDirector\Internal\Identity\SdkIdentity;
use ConfigDirector\Internal\Identity\ServerSdkKey;
use ConfigDirector\Metadata;

final readonly class TelemetryEndpoint
{
    /** @var non-empty-string */
    public string $url;

    /** @var array<string, string> */
    public array $metaContext;

    private ServerSdkKey $serverSdkKey;

    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter]
        string $serverSdkKey,
        Metadata $metadata,
        private SdkIdentity $sdkIdentity,
    ) {
        $this->url = rtrim($baseUrl, '/') . '/server/telemetry/v1';
        $this->metaContext = $sdkIdentity->metaContextOfAnApplicationWith($metadata);
        $this->serverSdkKey = new ServerSdkKey($serverSdkKey);
    }

    public function boundedReportOf(
        CollectedTelemetry $telemetry,
        int $reportedAtEpochMilliseconds,
    ): BoundedTelemetryReport {
        return $telemetry->boundedReport($this->serverSdkKey, $reportedAtEpochMilliseconds);
    }

    /**
     * @param int<1, max> $timeLimitMilliseconds
     */
    public function answerTo(BoundedTelemetryReport $boundedReport, int $timeLimitMilliseconds): ReportAnswer
    {
        $request = JsonPostRequest::to($this->url, $boundedReport->body(), $this->sdkIdentity);
        curl_setopt_array($request, [
            CURLOPT_TIMEOUT_MS => $timeLimitMilliseconds,
            CURLOPT_CONNECTTIMEOUT_MS => $timeLimitMilliseconds,
            CURLOPT_WRITEFUNCTION => static fn(\CurlHandle $request, string $chunk): int => strlen($chunk),
        ]);

        return curl_exec($request) === false
            ? ReportAnswer::unanswered(curl_error($request))
            : ReportAnswer::withStatus(curl_getinfo($request, CURLINFO_RESPONSE_CODE));
    }
}
