<?php

declare(strict_types=1);

namespace ConfigDirector\Tests;

use ConfigDirector\ConfigDirector;
use ConfigDirector\ConfigDirectorClient;
use ConfigDirector\ConnectionErrorEvent;
use ConfigDirector\ConnectionOptions;
use ConfigDirector\Context;
use ConfigDirector\Metadata;
use ConfigDirector\TelemetryOptions;
use ConfigDirector\Tests\Support\RecordingLogger;
use ConfigDirector\Tests\Support\ScriptedSdkServer;
use ConfigDirector\Tests\Support\TemporaryFolder;
use ConfigDirector\Version;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * @phpstan-import-type ScriptedAnswer from ScriptedSdkServer
 * @phpstan-import-type RecordedRequest from \ConfigDirector\Tests\Support\RecordedRequests
 */
final class ClientTelemetryTest extends TestCase
{
    private const int MEMORY_TO_DECODE_A_REPORT_AT_THE_SIZE_LIMIT_BYTES = 256 * 1_048_576;

    private string $storagePath;

    private RecordingLogger $logger;

    private ?ScriptedSdkServer $server = null;

    private int $umaskBeforeTheTest;

    private string $memoryLimitBeforeTheTest;

    #[\Override]
    protected function setUp(): void
    {
        $this->storagePath = TemporaryFolder::create();
        $this->logger = new RecordingLogger();
        $this->umaskBeforeTheTest = umask();
        $this->memoryLimitBeforeTheTest = (string) ini_get('memory_limit');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->releaseCachedMemoryAndRestoreTheMemoryLimitBeforeTheTest();
        umask($this->umaskBeforeTheTest);
        $this->server?->stop();
        TemporaryFolder::remove($this->storagePath);
    }

    public function testAReadIsSentAsOneReportToTheTelemetryEndpoint(): void
    {
        $this->startSdkServerServing(['new-checkout' => self::booleanConfigServedByARollout()]);
        $client = $this->initializedClient(metadata: new Metadata(appName: 'storefront', appVersion: '2.1.0'));
        $client->getValue('new-checkout', false, new Context(id: 'user-42'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'storefront', appVersion: '2.1.0'));

        [$report] = $this->telemetryRequestsReceived();
        self::assertSame('POST', $report['method']);
        self::assertSame('application/json', $report['headers']['content-type']);
        self::assertSame('php-server-sdk/' . Version::CURRENT, $report['headers']['user-agent']);
        self::assertIsArray($report['body']);
        self::assertSame('server-sdk-key', $report['body']['serverSdkKey']);
        self::assertSame(
            [
                'sdkName' => 'php-server-sdk',
                'sdkVersion' => Version::CURRENT,
                'appName' => 'storefront',
                'appVersion' => '2.1.0',
            ],
            $report['body']['metaContext'],
        );
        self::assertSame(['evaluatedConfig' => 0, 'capturedContexts' => 0], $report['body']['droppedEvents']);
    }

    public function testReadsOfTwoClientsWithDifferentMetadataAreEachReportedUnderTheAppNameAndVersionOfTheirOwnClient(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront', appVersion: '4.2.0'));
        $storefront->getValue('unknown-flag', false);
        $storefront->dispose();
        $worker = $this->initializedClient(metadata: new Metadata(appName: 'storefront-worker', appVersion: '1.3.0'));
        $worker->getValue('unknown-banner', 'Welcome');
        $worker->dispose();

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job', appVersion: '0.9.0'));

        self::assertSame(
            ['storefront 4.2.0' => ['unknown-flag'], 'storefront-worker 1.3.0' => ['unknown-banner']],
            $this->evaluatedKeysOfTheReportsByAppNameAndVersion(),
        );
    }

    public function testATelemetryLineWrittenByVersion010WhichNamesNoClientIsReportedOnceUnderTheSdkAndAppOfTheProcessThatSendsIt(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        $client = $this->initializedClient(metadata: new Metadata(appName: 'storefront', appVersion: '4.2.0'));
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"evaluationCounts":{"{\"contextId\":\"user-42\",\"contextKind\":\"user\",'
            . '\"key\":\"unknown-banner\",\"defaultValue\":{\"value\":\"Welcome\"},\"requestedType\":\"string\",'
            . '\"evaluatedValue\":{\"value\":\"Welcome\"},\"usedDefault\":true,'
            . '\"evaluationReason\":\"config-state-missing\"}":4},"capturedContexts":{"user:user-42":'
            . '"{\"id\":\"user-42\",\"kind\":\"user\",\"anonymous\":false}"},"invalidContextCounts":[],'
            . '"invalidContextCountBeyondTheSampleLimit":0,"droppedEvaluations":0,"droppedCapturedContexts":0,'
            . '"trackedEvents":[]}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job', appVersion: '0.9.0'));

        self::assertSame(
            ['nightly-job 0.9.0' => ['unknown-banner'], 'storefront 4.2.0' => ['unknown-flag']],
            $this->evaluatedKeysOfTheReportsByAppNameAndVersion(),
        );
        self::assertSame(
            ['nightly-job 0.9.0' => [4], 'storefront 4.2.0' => [1]],
            $this->evaluationCountsOfTheReportsByAppNameAndVersion(),
        );
        self::assertContains(
            [
                'sdkName' => 'php-server-sdk',
                'sdkVersion' => Version::CURRENT,
                'appName' => 'nightly-job',
                'appVersion' => '0.9.0',
            ],
            array_column($this->bodiesOfTheReports(), 'metaContext'),
        );
    }

    public function testATelemetryLineWhoseMetaContextNamesNoSdkIsReportedUnderTheSdkAndAppOfTheProcessThatSendsIt(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        $client = $this->initializedClient(metadata: new Metadata(appName: 'storefront', appVersion: '4.2.0'));
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"metaContext":{"sdkVersion":"0.1.1","appName":"storefront-worker"},'
            . '"evaluationCounts":{"{\"key\":\"unknown-banner\",\"defaultValue\":{\"value\":\"Welcome\"},'
            . '\"requestedType\":\"string\",\"evaluatedValue\":{\"value\":\"Welcome\"},\"usedDefault\":true,'
            . '\"evaluationReason\":\"config-state-missing\"}":1}}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job', appVersion: '0.9.0'));

        self::assertSame(
            ['nightly-job 0.9.0' => ['unknown-banner'], 'storefront 4.2.0' => ['unknown-flag']],
            $this->evaluatedKeysOfTheReportsByAppNameAndVersion(),
        );
    }

    public function testATelemetryLineWhoseMetaContextNamesNoSdkVersionIsReportedUnderTheSdkAndAppOfTheProcessThatSendsIt(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        $client = $this->initializedClient(metadata: new Metadata(appName: 'storefront', appVersion: '4.2.0'));
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"metaContext":{"sdkName":"php-server-sdk","appName":"storefront-worker"},'
            . '"evaluationCounts":{"{\"key\":\"unknown-banner\",\"defaultValue\":{\"value\":\"Welcome\"},'
            . '\"requestedType\":\"string\",\"evaluatedValue\":{\"value\":\"Welcome\"},\"usedDefault\":true,'
            . '\"evaluationReason\":\"config-state-missing\"}":1}}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job', appVersion: '0.9.0'));

        self::assertSame(
            ['nightly-job 0.9.0' => ['unknown-banner'], 'storefront 4.2.0' => ['unknown-flag']],
            $this->evaluatedKeysOfTheReportsByAppNameAndVersion(),
        );
    }

    public function testATelemetryLineWhoseMetaContextHoldsAnAppNameThatIsNotTextIsReportedUnderTheSdkAndAppOfTheProcessThatSendsIt(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        $client = $this->initializedClient(metadata: new Metadata(appName: 'storefront', appVersion: '4.2.0'));
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"metaContext":{"sdkName":"php-server-sdk","sdkVersion":"0.1.1",'
            . '"appName":42},"evaluationCounts":{"{\"key\":\"unknown-banner\",\"defaultValue\":{\"value\":\"Welcome\"},'
            . '\"requestedType\":\"string\",\"evaluatedValue\":{\"value\":\"Welcome\"},\"usedDefault\":true,'
            . '\"evaluationReason\":\"config-state-missing\"}":1}}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job', appVersion: '0.9.0'));

        self::assertSame(
            ['nightly-job 0.9.0' => ['unknown-banner'], 'storefront 4.2.0' => ['unknown-flag']],
            $this->evaluatedKeysOfTheReportsByAppNameAndVersion(),
        );
    }

    public function testReadsOfClientsBeyondTwentyDifferentMetaContextsAreReportedUnderTheSdkAndAppOfTheProcessThatSendsThem(): void
    {
        $this->startSdkServerServing([], array_fill(0, 21, ['status' => 200]));
        foreach (range(1, 22) as $number) {
            $client = $this->initializedClient(metadata: new Metadata(appName: "app-{$number}"));
            $client->getValue("unknown-flag-{$number}", false);
            $client->dispose();
        }

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job'));

        $evaluatedKeys = $this->evaluatedKeysOfTheReportsByAppNameAndVersion();
        self::assertCount(21, $this->telemetryRequestsReceived());
        self::assertSame(['unknown-flag-1'], $evaluatedKeys['app-1'] ?? null);
        self::assertSame(['unknown-flag-20'], $evaluatedKeys['app-20'] ?? null);
        self::assertSame(['unknown-flag-21', 'unknown-flag-22'], $evaluatedKeys['nightly-job'] ?? null);
    }

    public function testAReadOfAClientWhoseAppNameIsNotUtf8IsReportedOnceWithTheUnreadableBytesOfTheAppNameReplaced(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient(metadata: new Metadata(appName: "caf\xE9"));
        $client->getValue('unknown-flag', false);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: "caf\xE9"));

        self::assertSame(["caf\u{FFFD}" => ['unknown-flag']], $this->evaluatedKeysOfTheReportsByAppNameAndVersion());
    }

    public function testTrackedEventsOfClientsWithDifferentMetadataAreReportedUpToAThousandUnderEachAppNameAndTheRequestThatSendsThemLogsOneWarning(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        foreach (['storefront', 'storefront', 'storefront-worker', 'storefront-worker'] as $appName) {
            $client = $this->initializedClient(metadata: new Metadata(appName: $appName));
            foreach (range(1, 600) as $number) {
                $client->track("event-{$number}");
            }
            $client->dispose();
        }
        $warningsLoggedByTheClientsThatTracked = count($this->logger->contextsLoggedAt(LogLevel::WARNING));

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['storefront' => 1_000, 'storefront-worker' => 1_000],
            $this->trackedEventsReportedByAppNameAndVersion(),
        );
        self::assertSame(0, $warningsLoggedByTheClientsThatTracked);
        self::assertCount(1, $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAValueServedByAPercentageRolloutIsReportedWithItsRuleShareAndVariation(): void
    {
        $this->startSdkServerServing(['new-checkout' => self::booleanConfigServedByARollout()]);
        $client = $this->initializedClient();
        $client->getValue('new-checkout', false, new Context(id: 'user-42'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'count' => 1,
                    'event' => [
                        'contextId' => 'user-42',
                        'contextKind' => 'user',
                        'key' => 'new-checkout',
                        'type' => 'boolean',
                        'defaultValue' => ['value' => 'false'],
                        'requestedType' => 'bool',
                        'evaluatedValue' => ['value' => 'true'],
                        'evaluatedValueId' => 'value-checkout-on',
                        'usedDefault' => false,
                        'evaluationReason' => 'found-match',
                        'ruleId' => 'rule-checkout-rollout',
                        'shareId' => 'share-checkout-on',
                        'variationId' => 'variation-checkout-on',
                    ],
                ],
            ],
            $this->evaluationsOfTheOnlyReport(),
        );
    }

    public function testThreeReadsOfOneConfigForOneContextAreReportedAsOneEntryCountingThree(): void
    {
        $this->startSdkServerServing(['page-size' => self::configServingEveryContext('integer', '25', 'value-25')]);
        $client = $this->initializedClient();
        $client->getValue('page-size', 10, new Context(id: 'user-42'));
        $client->getValue('page-size', 10, new Context(id: 'user-42'));
        $client->getValue('page-size', 10, new Context(id: 'user-42'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'count' => 3,
                    'event' => [
                        'contextId' => 'user-42',
                        'contextKind' => 'user',
                        'key' => 'page-size',
                        'type' => 'integer',
                        'defaultValue' => ['value' => '10'],
                        'requestedType' => 'int',
                        'evaluatedValue' => ['value' => '25'],
                        'evaluatedValueId' => 'value-25',
                        'usedDefault' => false,
                        'evaluationReason' => 'found-match',
                    ],
                ],
            ],
            $this->evaluationsOfTheOnlyReport(),
        );
    }

    public function testReadsForDifferentContextsAreReportedAsSeparateEntries(): void
    {
        $this->startSdkServerServing(['page-size' => self::configServingEveryContext('integer', '25', 'value-25')]);
        $client = $this->initializedClient();
        $client->getValue('page-size', 10, new Context(id: 'user-42'));
        $client->getValue('page-size', 10, new Context(id: 'user-43'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        $evaluations = $this->evaluationsOfTheOnlyReport();
        self::assertSame([1, 1], array_column($evaluations, 'count'));
        self::assertSame(['user-42', 'user-43'], array_column(array_column($evaluations, 'event'), 'contextId'));
    }

    public function testAReadOfAConfigThatDoesNotExistIsReportedWithItsInCodeDefaultValueAndReason(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome');
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'count' => 1,
                    'event' => [
                        'key' => 'unknown-banner',
                        'defaultValue' => ['value' => 'Welcome'],
                        'requestedType' => 'string',
                        'evaluatedValue' => ['value' => 'Welcome'],
                        'usedDefault' => true,
                        'evaluationReason' => 'config-state-missing',
                    ],
                ],
            ],
            $this->evaluationsOfTheOnlyReport(),
        );
    }

    public function testAValueThatCannotBeReadAsTheRequestedTypeIsReportedAsTheInCodeDefaultValueWithoutItsVariation(): void
    {
        $config = self::booleanConfigServedByARollout();
        $this->startSdkServerServing(['new-checkout' => $config]);
        $client = $this->initializedClient();
        $client->getValue('new-checkout', 7, new Context(id: 'user-42'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'count' => 1,
                    'event' => [
                        'contextId' => 'user-42',
                        'contextKind' => 'user',
                        'key' => 'new-checkout',
                        'type' => 'boolean',
                        'defaultValue' => ['value' => '7'],
                        'requestedType' => 'int',
                        'evaluatedValue' => ['value' => '7'],
                        'usedDefault' => true,
                        'evaluationReason' => 'invalid-number',
                    ],
                ],
            ],
            $this->evaluationsOfTheOnlyReport(),
        );
    }

    public function testAJsonReadIsReportedByItsValueIdsWithTheRequestedTypeArray(): void
    {
        $this->startSdkServerServing([
            'theme' => self::configServingEveryContext('json', '{"color":"blue"}', 'value-theme-blue'),
        ]);
        $client = $this->initializedClient();
        $client->getValue('theme', ['fallback' => true]);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'count' => 1,
                    'event' => [
                        'key' => 'theme',
                        'type' => 'json',
                        'defaultValue' => ['valueId' => '71hfEaPR6qMO7pIEI7HOLp'],
                        'requestedType' => 'array',
                        'evaluatedValue' => ['valueId' => 'value-theme-blue'],
                        'evaluatedValueId' => 'value-theme-blue',
                        'usedDefault' => false,
                        'evaluationReason' => 'found-match',
                    ],
                ],
            ],
            $this->evaluationsOfTheOnlyReport(),
        );
    }

    public function testAnArrayInCodeDefaultValueReturnedForAMissingConfigIsReportedByTheValueIdOfItsCompactJson(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-theme', ['greeting' => 'hello', 'sizes' => [1, 2]]);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '7RM38HFBDDg0k4Ftjn2pUp'], $evaluation['event']['defaultValue']);
        self::assertSame(['valueId' => '7RM38HFBDDg0k4Ftjn2pUp'], $evaluation['event']['evaluatedValue']);
        self::assertSame('array', $evaluation['event']['requestedType']);
    }

    public function testAFloatReadIsReportedAsTheNumberTextEverySdkWrites(): void
    {
        $this->startSdkServerServing(['ratio' => self::configServingEveryContext('float', '26.0', 'value-ratio')]);
        $client = $this->initializedClient();
        $client->getValue('ratio', 1.5);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['value' => '1.5'], $evaluation['event']['defaultValue']);
        self::assertSame(['value' => '26'], $evaluation['event']['evaluatedValue']);
        self::assertSame('float', $evaluation['event']['requestedType']);
    }

    public function testAStringOfFiveHundredCharactersIsReportedAsText(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', str_repeat('é', 500));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['value' => str_repeat('é', 500)], $evaluation['event']['defaultValue']);
    }

    public function testAStringOfFiveHundredAndOneCharactersIsReportedByItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', str_repeat('a', 501));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '4qBYlOkVzYs4hAdnxcpwoJ'], $evaluation['event']['defaultValue']);
        self::assertSame(['valueId' => '4qBYlOkVzYs4hAdnxcpwoJ'], $evaluation['event']['evaluatedValue']);
    }

    public function testAStringOf250EmojiIs500Utf16CodeUnitsAndIsReportedAsText(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', str_repeat('😀', 250));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['value' => str_repeat('😀', 250)], $evaluation['event']['defaultValue']);
    }

    public function testAStringOf499XAndOneEmojiIs501Utf16CodeUnitsAndIsReportedByItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', str_repeat('x', 499) . '😀');
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '1vCVAH3XJ2eck5t7qIQbSE'], $evaluation['event']['defaultValue']);
    }

    public function testAStringOf501EAcuteIsReportedByItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', str_repeat('é', 501));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '2blrIABrK4BOH6Wsh0Etpf'], $evaluation['event']['defaultValue']);
    }

    public function testALongStringServedByConfigDirectorIsReportedByTheValueIdItCameWith(): void
    {
        $this->startSdkServerServing([
            'banner' => self::configServingEveryContext('string', str_repeat('a', 501), 'value-long-banner'),
        ]);
        $client = $this->initializedClient();
        $client->getValue('banner', 'Welcome');
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => 'value-long-banner'], $evaluation['event']['evaluatedValue']);
    }

    public function testAValueServedByARuleWithoutARolloutIsReportedWithItsVariationAndNoRule(): void
    {
        $this->startSdkServerServing(['page-size' => self::integerConfigServingFiftyToTheProPlan()]);
        $client = $this->initializedClient();
        $client->getValue('page-size', 10, new Context(id: 'user-42', traits: ['plan' => 'pro']));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'count' => 1,
                    'event' => [
                        'contextId' => 'user-42',
                        'contextKind' => 'user',
                        'key' => 'page-size',
                        'type' => 'integer',
                        'defaultValue' => ['value' => '10'],
                        'requestedType' => 'int',
                        'evaluatedValue' => ['value' => '50'],
                        'evaluatedValueId' => 'value-50',
                        'usedDefault' => false,
                        'evaluationReason' => 'found-match',
                        'variationId' => 'variation-50',
                    ],
                ],
            ],
            $this->evaluationsOfTheOnlyReport(),
        );
    }

    public function testEachWatchDeliveryIsReportedAsAnEvaluation(): void
    {
        $this->startSdkServerServing(['page-size' => self::configServingEveryContext('integer', '25', 'value-25')]);
        $client = $this->client(flushInterval: 60_000);
        $client->watch('page-size', 10, static function (): void {});
        $client->initialize();
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        $evaluations = $this->evaluationsOfTheOnlyReport();
        self::assertSame([1], array_column($evaluations, 'count'));
        self::assertSame(['page-size'], array_column(array_column($evaluations, 'event'), 'key'));
    }

    public function testAReadMadeByAConfigEvaluatedHandlerIsReported(): void
    {
        $this->startSdkServerServing([
            'page-size' => self::configServingEveryContext('integer', '25', 'value-25'),
            'banner' => self::configServingEveryContext('string', 'Sale', 'value-sale'),
        ]);
        $client = $this->initializedClient();
        $client->on('configEvaluated', static function () use ($client): void {
            $client->getValue('banner', 'No banner');
        });
        $client->getValue('page-size', 10);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['page-size', 'banner'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
        self::assertSame([1, 1], array_column($this->evaluationsOfTheOnlyReport(), 'count'));
    }

    public function testGetAllConfigsIsNotReported(): void
    {
        $this->startSdkServerServing(['page-size' => self::configServingEveryContext('integer', '25', 'value-25')]);
        $client = $this->initializedClient();
        $client->getAllConfigs(new Context(id: 'user-42'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame([], $this->telemetryRequestsReceived());
    }

    public function testAReadBeforeInitializeIsReportedAsClientNotReady(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->client(flushInterval: 60_000);
        $client->getValue('page-size', 10);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame('client-not-ready', $evaluation['event']['evaluationReason']);
        self::assertTrue($evaluation['event']['usedDefault']);
    }

    public function testAReadAfterDisposeIsNotReported(): void
    {
        $this->startSdkServerServing(['page-size' => self::configServingEveryContext('integer', '25', 'value-25')]);
        $client = $this->initializedClient();
        $client->getValue('page-size', 10);
        $client->dispose();
        $client->getValue('page-size', 10);
        $client->getValue('page-size', 10);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame([1], array_column($this->evaluationsOfTheOnlyReport(), 'count'));
    }

    public function testEveryEntryOfAReportCarriesWhenItsCollectingStartedAndWhenItWasSent(): void
    {
        $this->startSdkServerServing([]);
        $startedAt = new \DateTimeImmutable();
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome');
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        $body = $this->bodyOfTheOnlyReport();
        self::assertIsArray($body['aggregatedEvents']);
        self::assertIsArray($body['aggregatedEvents']['evaluatedConfig']);
        self::assertIsArray($body['aggregatedEvents']['evaluatedConfig'][0]);
        $entry = $body['aggregatedEvents']['evaluatedConfig'][0];
        self::assertIsString($entry['startTime']);
        self::assertIsString($entry['endTime']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $entry['startTime']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $entry['endTime']);
        $startTime = new \DateTimeImmutable($entry['startTime']);
        $endTime = new \DateTimeImmutable($entry['endTime']);
        self::assertGreaterThanOrEqual($startedAt->modify('-1 second'), $startTime);
        self::assertGreaterThanOrEqual($startTime, $endTime);
        self::assertLessThanOrEqual(new \DateTimeImmutable(), $endTime);
    }

    public function testAnIdentifiedContextIsCapturedOnceWithItsKindNameAndTraits(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $context = new Context(id: 'user-42', name: 'Ada', traits: ['plan' => 'pro', 'seats' => 5]);
        $client->getValue('unknown-banner', 'Welcome', $context);
        $client->getValue('unknown-page-size', 10, $context);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                [
                    'id' => 'user-42',
                    'kind' => 'user',
                    'name' => 'Ada',
                    'traits' => ['plan' => 'pro', 'seats' => 5],
                    'anonymous' => false,
                ],
            ],
            $this->capturedContextsOfTheOnlyReport(),
        );
    }

    public function testAContextOfACustomKindIsCapturedAndNamedOnItsEvaluationUnderThatKind(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome', new Context(id: 'device-7', kind: 'device'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [['id' => 'device-7', 'kind' => 'device', 'anonymous' => false]],
            $this->capturedContextsOfTheOnlyReport(),
        );
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame('device-7', $evaluation['event']['contextId']);
        self::assertSame('device', $evaluation['event']['contextKind']);
    }

    public function testTwoContextsOfDifferentKindsWithTheSameIdentifierAreBothCaptured(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome', new Context(id: '7', kind: 'device'));
        $client->getValue('unknown-banner', 'Welcome', new Context(id: '7', kind: 'tenant'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [
                ['id' => '7', 'kind' => 'device', 'anonymous' => false],
                ['id' => '7', 'kind' => 'tenant', 'anonymous' => false],
            ],
            $this->capturedContextsOfTheOnlyReport(),
        );
    }

    public function testAnAnonymousContextIsNeverCapturedAndItsEvaluationNamesNoContext(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome', new Context(id: 'visitor-9', name: 'Visitor', anonymous: true));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertArrayNotHasKey('contextId', $evaluation['event']);
        self::assertArrayNotHasKey('contextKind', $evaluation['event']);
        self::assertStringNotContainsString('visitor-9', json_encode($this->bodyOfTheOnlyReport(), JSON_THROW_ON_ERROR));
    }

    public function testAContextWithoutAnIdentifierIsNotCapturedAndItsEvaluationNamesNoContext(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome', new Context(kind: 'device', traits: ['os' => 'linux']));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertArrayNotHasKey('contextId', $evaluation['event']);
        self::assertArrayNotHasKey('contextKind', $evaluation['event']);
    }

    public function testAContextWithAnInvalidKindIsCountedWithItsKindSampleAndNothingElseOfIt(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $context = new Context(
            id: 'device-7',
            kind: 'Device',
            name: 'Kitchen tablet',
            traits: ['owner' => 'ada@example.com'],
        );
        $client->getValue('unknown-banner', 'Welcome', $context);
        $client->getValue('unknown-banner', 'Welcome', $context);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [['count' => 2, 'event' => ['reason' => 'invalid-context-kind', 'kindSample' => 'Device']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        $reportJson = json_encode($this->bodyOfTheOnlyReport(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('device-7', $reportJson);
        self::assertStringNotContainsString('Kitchen tablet', $reportJson);
        self::assertStringNotContainsString('ada@example.com', $reportJson);
    }

    public function testInvalidKindsBeyondTwentyDifferentOnesAreCountedTogetherWithoutAKindSample(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        foreach (range(1, 20) as $number) {
            $client->getValue('unknown-banner', 'Welcome', new Context(kind: 'Kind' . $number));
        }
        $client->getValue('unknown-banner', 'Welcome', new Context(kind: 'Kind21'));
        $client->getValue('unknown-banner', 'Welcome', new Context(kind: 'Kind22'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        $invalidContexts = $this->invalidContextsOfTheOnlyReport();
        self::assertCount(21, $invalidContexts);
        self::assertSame(
            ['count' => 1, 'event' => ['reason' => 'invalid-context-kind', 'kindSample' => 'Kind20']],
            $invalidContexts[19],
        );
        self::assertSame(['count' => 2, 'event' => ['reason' => 'invalid-context-kind']], $invalidContexts[20]);
    }

    public function testAContextAtTheIdentifierNameAndTraitsSizeLimitsIsCapturedWhole(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $identifier = str_repeat('é', 256);
        $name = str_repeat('ñ', 256);
        $traits = self::proPlanTraitsOfJsonBytes(65_536);

        $client->getValue('unknown-page-size', 10, new Context(id: $identifier, name: $name, traits: $traits));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();
        self::assertSame(
            [['id' => $identifier, 'kind' => 'user', 'name' => $name, 'traits' => $traits, 'anonymous' => false]],
            $this->capturedContextsOfTheOnlyReport(),
        );
        self::assertSame([], $this->invalidContextsOfTheOnlyReport());
    }

    public function testAnIdentifierThatIsNotUtf8IsCountedInTheCharactersItIsReportedWithAndIsCapturedAt256OfThem(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();

        $client->getValue('unknown-page-size', 10, new Context(id: str_repeat('é', 255) . "\xFF"));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();
        self::assertSame(
            [['id' => str_repeat('é', 255) . "\u{FFFD}", 'kind' => 'user', 'anonymous' => false]],
            $this->capturedContextsOfTheOnlyReport(),
        );
        self::assertSame([], $this->invalidContextsOfTheOnlyReport());
    }

    public function testAnIdentifierThatIsNotUtf8AndIsReportedWith257CharactersIsCountedAsIdentifierTooLong(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();

        $client->getValue('unknown-page-size', 10, new Context(id: str_repeat('é', 256) . "\xFF"));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        self::assertSame(
            [['count' => 1, 'event' => ['reason' => 'identifier-too-long']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
    }

    public function testAContextOverTheIdentifierNameAndTraitsSizeLimitsIsCountedAsIdentifierTooLong(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $context = new Context(
            id: str_repeat('7', 257),
            name: str_repeat('n', 257),
            traits: self::proPlanTraitsOfJsonBytes(65_537),
        );

        $client->getValue('unknown-page-size', 10, $context);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();
        self::assertSame(
            [['count' => 1, 'event' => ['reason' => 'identifier-too-long']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
    }

    public function testAContextOverTheNameAndTheTraitsSizeLimitsIsCountedAsNameTooLong(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $context = new Context(id: 'user-42', name: str_repeat('n', 257), traits: self::proPlanTraitsOfJsonBytes(65_537));

        $client->getValue('unknown-page-size', 10, $context);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();
        self::assertSame(
            [['count' => 1, 'event' => ['reason' => 'name-too-long']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
    }

    public function testAContextWithAnIdentifierOf257CharactersIsEvaluatedWithButNotCapturedAndEachReadIsCountedAsIdentifierTooLong(): void
    {
        $this->startSdkServerServing(['page-size' => self::integerConfigServingFiftyToTheProPlan()]);
        $client = $this->initializedClient();
        $identifier = str_repeat('7', 257);
        $context = new Context(id: $identifier, traits: ['plan' => 'pro']);

        $pageSizes = [$client->getValue('page-size', 10, $context), $client->getValue('page-size', 10, $context)];
        $client->dispose();

        self::assertSame([50, 50], $pageSizes);
        self::assertSame([], $this->capturedContextsKeptInTheLocalStore());
        $this->endARequestAfterTheFlushInterval();
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        self::assertSame(
            [['count' => 2, 'event' => ['reason' => 'identifier-too-long']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertSame(2, $evaluation['count']);
        self::assertIsArray($evaluation['event']);
        self::assertSame($identifier, $evaluation['event']['contextId']);
        self::assertSame(['value' => '50'], $evaluation['event']['evaluatedValue']);
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testAContextWithANameOf257CharactersIsEvaluatedWithButNotCapturedAndIsCountedAsNameTooLong(): void
    {
        $this->startSdkServerServing(['page-size' => self::integerConfigServingFiftyToTheProPlan()]);
        $client = $this->initializedClient();
        $context = new Context(id: 'user-42', name: str_repeat('n', 257), traits: ['plan' => 'pro']);

        $pageSize = $client->getValue('page-size', 10, $context);
        $client->dispose();

        self::assertSame(50, $pageSize);
        self::assertSame([], $this->capturedContextsKeptInTheLocalStore());
        $this->endARequestAfterTheFlushInterval();
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        self::assertSame(
            [['count' => 1, 'event' => ['reason' => 'name-too-long']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame('user-42', $evaluation['event']['contextId']);
        self::assertSame(['value' => '50'], $evaluation['event']['evaluatedValue']);
    }

    public function testAContextWithTraitsOf65537BytesOfJsonIsEvaluatedWithButNotCapturedAndIsCountedAsTraitsTooLarge(): void
    {
        $this->startSdkServerServing(['page-size' => self::integerConfigServingFiftyToTheProPlan()]);
        $client = $this->initializedClient();
        $context = new Context(id: 'user-42', traits: self::proPlanTraitsOfJsonBytes(65_537));

        $pageSize = $client->getValue('page-size', 10, $context);
        $client->dispose();

        self::assertSame(50, $pageSize);
        self::assertSame([], $this->capturedContextsKeptInTheLocalStore());
        $this->endARequestAfterTheFlushInterval();
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        self::assertSame(
            [['count' => 1, 'event' => ['reason' => 'traits-too-large']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame('user-42', $evaluation['event']['contextId']);
        self::assertSame(['value' => '50'], $evaluation['event']['evaluatedValue']);
    }

    public function testSeventyPercentOfTheEventQueueLimitIsKeptForEvaluationsAndTheOldestOverItAreReportedAsDropped(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient(eventQueueLimit: 100);
        $client->getValue('unknown-flag-1', false);
        $client->getValue('unknown-flag-1', false);
        foreach (range(2, 72) as $number) {
            $client->getValue("unknown-flag-{$number}", false);
        }
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        $keysReported = array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key');
        self::assertCount(70, $keysReported);
        self::assertSame('unknown-flag-3', $keysReported[0]);
        self::assertSame('unknown-flag-72', $keysReported[69]);
        self::assertSame(
            ['evaluatedConfig' => 3, 'capturedContexts' => 0],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testTheEvaluationShareOfTheEventQueueLimitIsRoundedUp(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient(eventQueueLimit: 101);
        foreach (range(1, 72) as $number) {
            $client->getValue("unknown-flag-{$number}", false);
        }
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertCount(71, $this->evaluationsOfTheOnlyReport());
        self::assertSame(
            ['evaluatedConfig' => 1, 'capturedContexts' => 0],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testThirtyPercentOfTheEventQueueLimitIsKeptForContextsAndTheOldestOverItAreReportedAsDropped(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient(eventQueueLimit: 100);
        foreach (range(1, 31) as $number) {
            $client->getValue('unknown-flag', false, new Context(id: "user-{$number}"));
        }
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        $identifiersCaptured = array_column($this->capturedContextsOfTheOnlyReport(), 'id');
        self::assertCount(30, $identifiersCaptured);
        self::assertSame('user-2', $identifiersCaptured[0]);
        self::assertSame('user-31', $identifiersCaptured[29]);
        self::assertSame(
            ['evaluatedConfig' => 0, 'capturedContexts' => 1],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testTheContextShareOfTheEventQueueLimitIsRoundedDown(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient(eventQueueLimit: 109);
        foreach (range(1, 33) as $number) {
            $client->getValue('unknown-flag', false, new Context(id: "user-{$number}"));
        }
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertCount(32, $this->capturedContextsOfTheOnlyReport());
        self::assertSame(
            ['evaluatedConfig' => 0, 'capturedContexts' => 1],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testAReportOfSeveralClientsHoldsNoMoreThanTheEventQueueLimitAndReportsTheRestAsDropped(): void
    {
        $this->startSdkServerServing([]);
        $firstClient = $this->initializedClient();
        foreach (range(1, 40) as $number) {
            $firstClient->getValue("unknown-flag-{$number}", false);
        }
        $firstClient->dispose();
        $secondClient = $this->initializedClient();
        foreach (range(41, 80) as $number) {
            $secondClient->getValue("unknown-flag-{$number}", false);
        }
        $secondClient->dispose();

        $this->endARequestAfterTheFlushInterval(eventQueueLimit: 100);

        $keysReported = array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key');
        self::assertCount(70, $keysReported);
        self::assertSame('unknown-flag-11', $keysReported[0]);
        self::assertSame('unknown-flag-80', $keysReported[69]);
        self::assertSame(
            ['evaluatedConfig' => 10, 'capturedContexts' => 0],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testTheReportOfEachAppNameHoldsUpToTheEventQueueLimitAndReportsWhatItLeftOutAsDropped(): void
    {
        $this->startSdkServerServing([], [['status' => 200], ['status' => 200]]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront'));
        foreach (range(1, 80) as $number) {
            $storefront->getValue("unknown-flag-{$number}", false);
        }
        $storefront->dispose();
        $worker = $this->initializedClient(metadata: new Metadata(appName: 'storefront-worker'));
        foreach (range(1, 75) as $number) {
            $worker->getValue("unknown-banner-{$number}", 'Welcome');
        }
        $worker->dispose();

        $this->endARequestAfterTheFlushInterval(eventQueueLimit: 100);

        $evaluatedKeys = $this->evaluatedKeysOfTheReportsByAppNameAndVersion();
        self::assertCount(70, $evaluatedKeys['storefront'] ?? []);
        self::assertSame('unknown-flag-11', $evaluatedKeys['storefront'][0] ?? null);
        self::assertCount(70, $evaluatedKeys['storefront-worker'] ?? []);
        self::assertSame('unknown-banner-6', $evaluatedKeys['storefront-worker'][0] ?? null);
        self::assertSame(
            ['storefront' => 10, 'storefront-worker' => 5],
            $this->droppedEvaluationsReportedByAppNameAndVersion(),
        );
    }

    public function testTelemetryThatWouldTakeTheStoredTelemetryPastEightMebibytesIsReportedAsDropped(): void
    {
        $this->startSdkServerServing([]);
        foreach (range(1, 8) as $number) {
            $client = $this->initializedClient();
            foreach (range(1, 17) as $contextNumber) {
                $client->getValue(
                    'unknown-flag',
                    false,
                    new Context(id: "user-{$number}-{$contextNumber}", traits: self::biographyAtTheTraitsSizeLimit()),
                );
            }
            $client->dispose();
        }
        $clientWhoseTelemetryStillFits = $this->initializedClient();
        $clientWhoseTelemetryStillFits->getValue('unknown-flag', false, new Context(id: 'user-9'));
        $clientWhoseTelemetryStillFits->dispose();

        $this->endARequestAfterTheFlushInterval();

        $identifiersCaptured = array_column($this->capturedContextsOfTheOnlyReport(), 'id');
        self::assertCount(120, $identifiersCaptured);
        self::assertSame(['user-1-1', 'user-7-17', 'user-9'], [
            $identifiersCaptured[0],
            ...array_slice($identifiersCaptured, -2),
        ]);
        self::assertSame(
            ['evaluatedConfig' => 17, 'capturedContexts' => 17],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testAReportThatWouldBeOverTheTelemetryReportSizeLimitKeepsItsTrackedEventsAndOldestEvaluationsAndCountsTheRestAsDroppedWithOneWarning(): void
    {
        $this->startSdkServerServing([]);
        $clientThatTracksAndReadsForAContext = $this->initializedClient(eventQueueLimit: 100_000);
        $clientThatTracksAndReadsForAContext->track('checkout-completed');
        $clientThatTracksAndReadsForAContext->getValue('unknown-flag', false, new Context(id: 'user-42'));
        $clientThatTracksAndReadsForAContext->dispose();
        foreach (range(0, 40) as $clientNumber) {
            $client = $this->initializedClient(eventQueueLimit: 100_000);
            foreach (range(1, 1_000) as $readNumber) {
                $client->getValue('plan', (string) ($clientNumber * 1_000 + $readNumber));
            }
            $client->dispose();
        }
        ini_set('memory_limit', (string) (memory_get_usage() + self::MEMORY_TO_DECODE_A_REPORT_AT_THE_SIZE_LIMIT_BYTES));

        $this->endARequestAfterTheFlushInterval(eventQueueLimit: 100_000);

        $reports = $this->telemetryRequestsReceived();
        self::assertCount(1, $reports);
        self::assertLessThanOrEqual(10_485_760, (int) $reports[0]['headers']['content-length']);
        self::assertGreaterThan(10_485_000, (int) $reports[0]['headers']['content-length']);
        $body = $reports[0]['body'];
        self::assertIsArray($body);
        self::assertIsArray($body['discreteEvents']);
        $eventsSent = array_column(self::evaluationsReportedIn($body), 'event');
        $evaluationsLeftOut = 41_001 - count($eventsSent);
        self::assertSame(
            ['user-42', ['value' => (string) (count($eventsSent) - 1)]],
            [
                array_column($eventsSent, 'contextId')[0] ?? null,
                array_column($eventsSent, 'defaultValue')[count($eventsSent) - 1] ?? null,
            ],
        );
        self::assertIsArray($body['discreteEvents']['trackedEvents']);
        self::assertSame(['checkout-completed'], array_column($body['discreteEvents']['trackedEvents'], 'name'));
        self::assertSame([], $body['discreteEvents']['capturedContexts']);
        self::assertSame(['evaluatedConfig' => $evaluationsLeftOut, 'capturedContexts' => 1], $body['droppedEvents']);
        self::assertSame(
            [['evaluations' => $evaluationsLeftOut, 'capturedContexts' => 1]],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
    }

    public function testAnAcceptedReportLogsNoWarning(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertCount(1, $this->telemetryRequestsReceived());
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testAReportRejectedWithA401PausesTheTelemetryOfTheRequestsThatFollow(): void
    {
        $this->startSdkServerServing([], [['status' => 401], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-flag', false);
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        $warnings = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        self::assertCount(1, $this->telemetryRequestsReceived());
        self::assertCount(1, $warnings);
        self::assertSame(401, $warnings[0]['status'] ?? null);
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testARejectedReportFiresNoConnectionError(): void
    {
        $this->startSdkServerServing([], [['status' => 401]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $clientThatSends = $this->client(flushInterval: 1);
        $connectionErrors = [];
        $clientThatSends->on('connectionError', static function (ConnectionErrorEvent $event) use (&$connectionErrors): void {
            $connectionErrors[] = $event;
        });
        $clientThatSends->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();

        $clientThatSends->dispose();

        self::assertCount(1, $this->telemetryRequestsReceived());
        self::assertSame([], $connectionErrors);
    }

    public function testAReportAnsweredWithA413IsDiscardedAndTheNextReportCountsWhatItHeldAsDropped(): void
    {
        $this->startSdkServerServing([], [['status' => 413], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false, new Context(id: 'user-42'));
        $client->getValue('unknown-flag', false, new Context(id: 'user-42'));
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        [, $laterReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($laterReport['body']);
        self::assertIsArray($laterReport['body']['aggregatedEvents']);
        self::assertIsArray($laterReport['body']['aggregatedEvents']['evaluatedConfig']);
        self::assertSame(
            ['unknown-banner'],
            array_column(array_column($laterReport['body']['aggregatedEvents']['evaluatedConfig'], 'event'), 'key'),
        );
        self::assertSame(['evaluatedConfig' => 2, 'capturedContexts' => 1], $laterReport['body']['droppedEvents']);
        self::assertSame([['status' => 413]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAReportAnsweredWithA500IsDiscardedAndTheNextReportCountsWhatItHeldAsDropped(): void
    {
        $this->startSdkServerServing([], [['status' => 500], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        [, $laterReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($laterReport['body']);
        self::assertSame(['evaluatedConfig' => 1, 'capturedContexts' => 0], $laterReport['body']['droppedEvents']);
        self::assertSame([['status' => 500]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAReportAnsweredWithA429IsDiscardedAndTheNextReportIsSent(): void
    {
        $this->startSdkServerServing([], [['status' => 429], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        self::assertCount(2, $this->telemetryRequestsReceived());
        self::assertSame([['status' => 429]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAReportThatGetsNoAnswerIsDroppedAndTheNextReportCountsWhatItHeldAsDropped(): void
    {
        $this->startSdkServerServing([], [['closes' => 'before-answering'], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false, new Context(id: 'user-42'));
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        [, $laterReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($laterReport['body']);
        self::assertSame(['evaluatedConfig' => 1, 'capturedContexts' => 1], $laterReport['body']['droppedEvents']);
        $warnings = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        self::assertCount(1, $warnings);
        self::assertIsString($warnings[0]['error']);
        self::assertNotSame('', $warnings[0]['error']);
    }

    public function testAfterAReportThatGetsNoAnswerTheOtherReportsOfThatTelemetryAreNotSentAndTheNextReportCountsWhatTheyHeldAsDropped(): void
    {
        $this->startSdkServerServing([], [['closes' => 'before-answering'], ['status' => 200]]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront'));
        $storefront->getValue('unknown-flag', false, new Context(id: 'user-42'));
        $storefront->dispose();
        $worker = $this->initializedClient(metadata: new Metadata(appName: 'storefront-worker'));
        $worker->getValue('unknown-banner', 'Welcome');
        $worker->dispose();
        $this->endARequestAfterTheFlushInterval();
        $reportsSentOfTheTelemetryOfBothClients = count($this->telemetryRequestsReceived());

        $this->endARequestAfterTheFlushInterval();

        [, $laterReport] = $this->telemetryRequestsReceived();
        self::assertSame(1, $reportsSentOfTheTelemetryOfBothClients);
        self::assertIsArray($laterReport['body']);
        self::assertSame(['evaluatedConfig' => 2, 'capturedContexts' => 1], $laterReport['body']['droppedEvents']);
        self::assertCount(1, $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAfterAReportRejectedWithA401TheOtherReportsOfThatTelemetryAreNotSent(): void
    {
        $this->startSdkServerServing([], [['status' => 401], ['status' => 200]]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront'));
        $storefront->getValue('unknown-flag', false);
        $storefront->dispose();
        $worker = $this->initializedClient(metadata: new Metadata(appName: 'storefront-worker'));
        $worker->getValue('unknown-banner', 'Welcome');
        $worker->dispose();

        $this->endARequestAfterTheFlushInterval();

        $warnings = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        self::assertCount(1, $this->telemetryRequestsReceived());
        self::assertCount(1, $warnings);
        self::assertSame(401, $warnings[0]['status'] ?? null);
    }

    public function testAfterAReportAnsweredWithA500TheOtherReportOfThatTelemetryIsStillSentAndTheNextReportCountsOnlyTheOneAnsweredWithA500AsDropped(): void
    {
        $this->startSdkServerServing([], [['status' => 500], ['status' => 200], ['status' => 200]]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront'));
        $storefront->getValue('unknown-flag', false);
        $storefront->dispose();
        $worker = $this->initializedClient(metadata: new Metadata(appName: 'storefront-worker'));
        $worker->getValue('unknown-banner', 'Welcome');
        $worker->dispose();
        $this->endARequestAfterTheFlushInterval();
        $reportsSentOfTheTelemetryOfBothClients = count($this->telemetryRequestsReceived());

        $this->endARequestAfterTheFlushInterval();

        [, , $laterReport] = $this->telemetryRequestsReceived();
        self::assertSame(2, $reportsSentOfTheTelemetryOfBothClients);
        self::assertIsArray($laterReport['body']);
        self::assertSame(['evaluatedConfig' => 1, 'capturedContexts' => 0], $laterReport['body']['droppedEvents']);
        self::assertSame([['status' => 500]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testWhatAFailedReportOfAnotherClientHeldIsCountedAsDroppedUnderTheSdkAndAppOfTheProcessThatSendsTheNextReport(): void
    {
        $this->startSdkServerServing([], [['status' => 500], ['status' => 200]]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront'));
        $storefront->getValue('unknown-flag', false);
        $storefront->dispose();
        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job'));

        $this->endARequestAfterTheFlushInterval(new Metadata(appName: 'nightly-job'));

        [, $laterReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($laterReport['body']);
        self::assertSame(
            ['sdkName' => 'php-server-sdk', 'sdkVersion' => Version::CURRENT, 'appName' => 'nightly-job'],
            $laterReport['body']['metaContext'],
        );
        self::assertSame(['evaluatedConfig' => 1, 'capturedContexts' => 0], $laterReport['body']['droppedEvents']);
    }

    public function testAReportWaitsFiveSecondsForItsAnswer(): void
    {
        $this->startSdkServerServing([], [['status' => 200, 'delayMilliseconds' => 7_000]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $clientThatSends = $this->client(flushInterval: 1);
        $clientThatSends->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();

        $startedAt = hrtime(true);
        $clientThatSends->dispose();
        $millisecondsWaited = intdiv(hrtime(true) - $startedAt, 1_000_000);

        self::assertGreaterThanOrEqual(4_900, $millisecondsWaited);
        self::assertLessThan(6_500, $millisecondsWaited);
        self::assertCount(1, $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testTheReportsOfTwoAppNamesTogetherWaitFiveSecondsForTheirAnswersAndTheOneLeftUnansweredIsCountedAsDropped(): void
    {
        $this->startSdkServerServing([], [
            ['status' => 200, 'delayMilliseconds' => 3_500],
            ['status' => 200, 'delayMilliseconds' => 3_500],
            ['status' => 200],
        ]);
        $storefront = $this->initializedClient(metadata: new Metadata(appName: 'storefront'));
        $storefront->getValue('unknown-flag', false);
        $storefront->dispose();
        $worker = $this->initializedClient(metadata: new Metadata(appName: 'storefront-worker'));
        $worker->getValue('unknown-banner', 'Welcome');
        $worker->dispose();
        $clientThatSends = $this->client(flushInterval: 1);
        $clientThatSends->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();

        $startedAt = hrtime(true);
        $clientThatSends->dispose();
        $millisecondsWaited = intdiv(hrtime(true) - $startedAt, 1_000_000);
        $this->endARequestAfterTheFlushInterval();

        [, , $laterReport] = $this->telemetryRequestsReceived();
        self::assertGreaterThanOrEqual(4_900, $millisecondsWaited);
        self::assertLessThan(6_500, $millisecondsWaited);
        self::assertIsArray($laterReport['body']);
        self::assertSame(['evaluatedConfig' => 1, 'capturedContexts' => 0], $laterReport['body']['droppedEvents']);
        self::assertCount(1, $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testTelemetryThatCannotBeWrittenToItsFileLogsOneWarningForEachClientAndIsCountedAsDropped(): void
    {
        $this->startSdkServerServing([]);
        $firstClient = $this->initializedClient();
        $firstClient->getValue('unknown-flag', false);
        $secondClient = $this->initializedClient();
        $secondClient->getValue('unknown-flag', false, new Context(id: 'user-42'));
        $telemetryFile = $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl';
        mkdir($telemetryFile);
        $firstClient->dispose();
        $secondClient->dispose();
        rmdir($telemetryFile);

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [['file' => $telemetryFile], ['file' => $telemetryFile]],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
        self::assertSame(
            ['evaluatedConfig' => 2, 'capturedContexts' => 1],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testTelemetryWhoseLockFileCannotBeUsedLogsOneWarningNamingTheFile(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $lockFile = $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.lock';
        mkdir($lockFile);

        $client->dispose();

        self::assertSame([['file' => $lockFile]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAClientThatWasNeverInitializedAndReadNothingCreatesNoLocalStore(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->client(flushInterval: 1);
        self::letTheStoredTelemetryAgePastOneMillisecond();

        $client->dispose();

        self::assertSame([], TemporaryFolder::entriesOf($this->storagePath));
        self::assertSame([], $this->server?->requestsReceived());
    }

    public function testTelemetryStoredAfterALineThatAKilledProcessLeftUnfinishedIsStillReported(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"evaluationCounts":{"{\\"key\\":\\"unfin',
            FILE_APPEND,
        );
        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['unknown-flag', 'unknown-banner'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
    }

    public function testEntriesOfTheStoredTelemetryThatAreNotJsonAreLeftOutOfTheReport(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"evaluationCounts":{"not an event":4},'
            . '"capturedContexts":{"user:user-42":"not a context"}}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['unknown-flag'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
    }

    public function testAReadForAContextThatCannotBeWrittenAsJsonReturnsItsValueAndIsNotReported(): void
    {
        $this->startSdkServerServing(['page-size' => self::configServingEveryContext('integer', '25', 'value-25')]);
        $client = $this->initializedClient();
        $traitThatCannotBeWrittenAsJson = new class implements \JsonSerializable {
            #[\Override]
            public function jsonSerialize(): never
            {
                throw new \RuntimeException('This trait cannot be written as JSON.');
            }
        };
        $pageSize = $client->getValue(
            'page-size',
            10,
            new Context(id: 'user-42', traits: ['session' => $traitThatCannotBeWrittenAsJson]),
        );
        $client->getValue('unknown-banner', 'Welcome');
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(25, $pageSize);
        self::assertSame(
            ['unknown-banner'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
    }

    public function testAContextWithAnInvalidKindGivenToGetAllConfigsIsCounted(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getAllConfigs(new Context(id: 'device-7', kind: 'Device'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [['count' => 1, 'event' => ['reason' => 'invalid-context-kind', 'kindSample' => 'Device']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
        self::assertSame([], $this->evaluationsOfTheOnlyReport());
    }

    public function testAContextWithAnEmptyIdentifierIsNotCapturedAndItsEvaluationNamesNoContext(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', 'Welcome', new Context(id: '', name: 'Nobody'));
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertArrayNotHasKey('contextId', $evaluation['event']);
        self::assertArrayNotHasKey('contextKind', $evaluation['event']);
    }

    public function testAnInCodeDefaultValueThatIsNotUtf8IsReportedWithItsUnreadableBytesReplaced(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', "Caf\xE9");
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['value' => "Caf\u{FFFD}"], $evaluation['event']['defaultValue']);
    }

    public function testABaseUrlThatEndsWithASlashReachesTheSameTelemetryEndpoint(): void
    {
        $this->startSdkServerServing([]);
        $client = ConfigDirector::createClient(
            serverSdkKey: 'server-sdk-key',
            connection: new ConnectionOptions(url: $this->server?->url . '/', storagePath: $this->storagePath),
            logger: $this->logger,
            telemetry: new TelemetryOptions(flushInterval: 1),
        );
        $client->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();
        $client->getValue('unknown-flag', false);

        $client->dispose();

        self::assertSame(
            ['/server/polling/v1', '/server/telemetry/v1'],
            array_column($this->server?->requestsReceived() ?? [], 'path'),
        );
    }

    public function testAReportAnsweredWithA204IsAccepted(): void
    {
        $this->startSdkServerServing([], [['status' => 204], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        [, $laterReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($laterReport['body']);
        self::assertSame(['evaluatedConfig' => 0, 'capturedContexts' => 0], $laterReport['body']['droppedEvents']);
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAReportRejectedWithA400PausesTheTelemetryOfTheRequestsThatFollow(): void
    {
        $this->startSdkServerServing([], [['status' => 400], ['status' => 200]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $this->endARequestAfterTheFlushInterval();

        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-flag', false);
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        $warnings = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        self::assertCount(1, $this->telemetryRequestsReceived());
        self::assertCount(1, $warnings);
        self::assertSame(400, $warnings[0]['status'] ?? null);
    }

    public function testARedirectIsNotFollowedAndItsReportIsDiscarded(): void
    {
        $this->startSdkServerServing(
            [],
            [['status' => 302, 'headers' => ['Location' => '/server/telemetry/v1']], ['status' => 200]],
        );
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        self::assertCount(1, $this->telemetryRequestsReceived());
        self::assertSame([['status' => 302]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testWhatTwoFailedReportsHeldIsCountedAsDroppedByTheNextReport(): void
    {
        $this->startSdkServerServing([], [['status' => 500], ['status' => 500], ['status' => 200]]);
        foreach (['unknown-flag', 'unknown-banner', 'unknown-theme'] as $configKey) {
            $client = $this->initializedClient();
            $client->getValue($configKey, false, new Context(id: "user-reading-{$configKey}"));
            $client->dispose();
            $this->endARequestAfterTheFlushInterval();
        }

        [, , $thirdReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($thirdReport['body']);
        self::assertSame(['evaluatedConfig' => 2, 'capturedContexts' => 2], $thirdReport['body']['droppedEvents']);
    }

    public function testWhatAFailedReportHeldIsCountedAsDroppedOnce(): void
    {
        $this->startSdkServerServing([], [['status' => 500], ['status' => 200], ['status' => 200]]);
        foreach (['unknown-flag', 'unknown-banner', 'unknown-theme'] as $configKey) {
            $client = $this->initializedClient();
            $client->getValue($configKey, false);
            $client->dispose();
            $this->endARequestAfterTheFlushInterval();
        }

        [, , $thirdReport] = $this->telemetryRequestsReceived();
        self::assertIsArray($thirdReport['body']);
        self::assertSame(['evaluatedConfig' => 0, 'capturedContexts' => 0], $thirdReport['body']['droppedEvents']);
    }

    #[RequiresOperatingSystem('Linux|Darwin')]
    public function testEveryTelemetryFileOfTheLocalStoreIsReadableByItsOwnerOnly(): void
    {
        umask(0);
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);

        $client->dispose();

        $modes = [];
        foreach (TemporaryFolder::entriesOf($this->localStoreFolder()) as $fileName) {
            $modes[$fileName] = fileperms($this->localStoreFolder() . '/' . $fileName) & 0o777;
        }
        self::assertSame(0o600, $modes['telemetry.jsonl']);
        self::assertSame(0o600, $modes['telemetry.lock']);
        self::assertSame(0o600, $modes['telemetry-tally.json']);
    }

    public function testAClientWhoseLocalStoreCannotBeUsedSendsNoTelemetry(): void
    {
        $this->startSdkServerServing([]);
        $fileInTheWayOfTheLocalStore = $this->storagePath . DIRECTORY_SEPARATOR . 'a-file';
        touch($fileInTheWayOfTheLocalStore);
        $client = ConfigDirector::createClient(
            serverSdkKey: 'server-sdk-key',
            connection: new ConnectionOptions(
                url: $this->server->url ?? '',
                storagePath: $fileInTheWayOfTheLocalStore . DIRECTORY_SEPARATOR . 'local-stores',
            ),
            logger: $this->logger,
            telemetry: new TelemetryOptions(flushInterval: 1),
        );
        $client->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();
        $client->getValue('unknown-flag', false);

        $client->dispose();

        self::assertSame([], $this->server?->requestsReceived());
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testAJsonConfigReadAsAStringIsReportedByItsValueIds(): void
    {
        $this->startSdkServerServing([
            'theme' => self::configServingEveryContext('json', '{"color":"blue"}', 'value-theme-blue'),
        ]);
        $client = $this->initializedClient();
        $client->getValue('theme', 'fallback');
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '6WgNbpxBk4IFW1nWDd36Mf'], $evaluation['event']['defaultValue']);
        self::assertSame(['valueId' => 'value-theme-blue'], $evaluation['event']['evaluatedValue']);
        self::assertSame('string', $evaluation['event']['requestedType']);
    }

    public function testStoredTelemetryThatHoldsOnlyACapturedContextIsReported(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"capturedContexts":{"user:user-42":"{\\"id\\":\\"user-42\\"}"}}' . "\n",
        );
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-tally.json',
            '{"collectingSince":1794484800000}',
        );

        $this->endARequestAfterTheFlushInterval();

        self::assertSame([['id' => 'user-42']], $this->capturedContextsOfTheOnlyReport());
    }

    public function testStoredTelemetryThatHoldsOnlyCountsOfContextsOverASizeLimitIsReported(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"invalidContextCountsBySizeLimitReason":{"traits-too-large":3}}' . "\n",
        );
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-tally.json',
            '{"collectingSince":1794484800000}',
        );

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [['count' => 3, 'event' => ['reason' => 'traits-too-large']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
    }

    public function testStoredCountsOfContextsOverASizeLimitWhoseReasonThisVersionDoesNotKnowAreLeftOutOfTheReport(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,'
            . '"invalidContextCountsBySizeLimitReason":{"kind-too-long":4,"name-too-long":2}}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            [['count' => 2, 'event' => ['reason' => 'name-too-long']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
    }

    public function testALargeReportIsSentAtOnceWithoutAskingTheServerWhetherToContinue(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        foreach (range(1, 17) as $contextNumber) {
            $client->getValue(
                'unknown-flag',
                false,
                new Context(id: "user-{$contextNumber}", traits: self::biographyAtTheTraitsSizeLimit()),
            );
        }
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$report] = $this->telemetryRequestsReceived();
        self::assertGreaterThan(1_100_000, (int) $report['headers']['content-length']);
        self::assertArrayNotHasKey('expect', $report['headers']);
    }

    public function testFloatsInsideAnArrayInCodeDefaultValueAreWrittenAsEverySdkWritesThemForItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue(
            'unknown-rates',
            ['rate' => 0.00001, 'tiny' => 1e-7, 'large' => 1.5e25, 'whole' => 2.0, 'count' => 3],
        );
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '0umYCq0u2xyu4N57SsBrAR'], $evaluation['event']['defaultValue']);
    }

    public function testNestedArraysNullsAndTextInsideAnArrayInCodeDefaultValueAreWrittenAsCompactJsonForItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue(
            'unknown-layout',
            ['nested' => ['empty' => null, 'list' => [true, false, 'x/y', 'é "quoted"']], 'items' => []],
        );
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '0xZXm0BCprxhBFfrr3IXHK'], $evaluation['event']['defaultValue']);
    }

    public function testAListInCodeDefaultValueIsWrittenAsAJsonArrayForItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-sizes', [1.0, 2.5, 'a']);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '5piPYyL9eymfwTTUL2qztz'], $evaluation['event']['defaultValue']);
    }

    public function testFloatsThatAreNotFiniteInsideAnArrayInCodeDefaultValueAreWrittenAsNullForItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-limits', ['limit' => INF, 'ratio' => NAN]);
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '6wiDog8y2NfySIk7YqeuNW'], $evaluation['event']['defaultValue']);
    }

    public function testAStringOfFiveHundredCharactersAndALineBreakIsReportedByItsValueId(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-banner', str_repeat('a', 500) . "\n");
        $client->dispose();

        $this->endARequestAfterTheFlushInterval();

        [$evaluation] = $this->evaluationsOfTheOnlyReport();
        self::assertIsArray($evaluation['event']);
        self::assertSame(['valueId' => '6xje4V3bfYLZMK2Cu6xJ9R'], $evaluation['event']['defaultValue']);
    }

    public function testEntriesOfTheStoredTelemetryThatAreNumbersAreLeftOutOfTheReport(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            '{"collectingSince":1794484800000,"evaluationCounts":{"7":4},"capturedContexts":{"7":"7"},'
            . '"invalidContextCounts":{"7":2}}' . "\n",
            FILE_APPEND,
        );

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['unknown-flag'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
        self::assertSame([], $this->capturedContextsOfTheOnlyReport());
        self::assertSame(
            [['count' => 2, 'event' => ['reason' => 'invalid-context-kind', 'kindSample' => '7']]],
            $this->invalidContextsOfTheOnlyReport(),
        );
    }

    public function testTelemetryWhoseTallyCannotBeWrittenLogsOneWarningNamingTheFileAndIsReportedOnceTheTallyCanBeWritten(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $tallyFile = $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-tally.json';
        mkdir($tallyFile);

        $client->dispose();
        $warningsLoggedWhileTheTallyCouldNotBeWritten = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        $this->endARequestAfterTheFlushInterval();
        $requestsReceivedWhileTheTallyCouldNotBeWritten = $this->telemetryRequestsReceived();
        rmdir($tallyFile);
        $laterClient = $this->initializedClient();
        $laterClient->getValue('unknown-banner', 'Welcome');
        $laterClient->dispose();
        $this->endARequestAfterTheFlushInterval();

        self::assertSame([['file' => $tallyFile]], $warningsLoggedWhileTheTallyCouldNotBeWritten);
        self::assertSame([], $requestsReceivedWhileTheTallyCouldNotBeWritten);
        self::assertSame(
            ['unknown-flag', 'unknown-banner'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
    }

    public function testTelemetryThatAKilledProcessHadTakenForAReportIsRemovedByTheNextReportAndNotSent(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl.taken-0123456789abcdef',
            '{"collectingSince":1794484800000,"evaluationCounts":{"{\\"key\\":\\"taken-by-a-killed-process\\"}":4}}'
            . "\n",
        );
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-dropped.jsonl.taken-0123456789abcdef',
            '{"droppedEvaluations":5,"droppedCapturedContexts":5}' . "\n",
        );

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['unknown-flag'],
            array_column(array_column($this->evaluationsOfTheOnlyReport(), 'event'), 'key'),
        );
        self::assertSame(
            ['evaluatedConfig' => 0, 'capturedContexts' => 0],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
        self::assertSame(
            [],
            array_values(array_filter(
                TemporaryFolder::entriesOf($this->localStoreFolder()),
                static fn(string $fileName): bool => str_contains($fileName, '.taken-'),
            )),
        );
    }

    #[RequiresOperatingSystem('Linux|Darwin')]
    public function testTheFileOfDroppedCountsIsReadableByItsOwnerOnly(): void
    {
        umask(0);
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        mkdir($this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl');

        $client->dispose();

        self::assertSame(
            0o600,
            fileperms($this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-dropped.jsonl') & 0o777,
        );
    }

    public function testDroppedCountsBeyondOneMebibyteOfThemAreLeftOutOfTheReport(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $telemetryFile = $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl';
        mkdir($telemetryFile);
        file_put_contents(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-dropped.jsonl',
            str_repeat('{"droppedEvaluations":1,"droppedCapturedContexts":0}' . "\n", 19_784),
        );
        $client->dispose();
        rmdir($telemetryFile);

        $this->endARequestAfterTheFlushInterval();

        self::assertSame(
            ['evaluatedConfig' => 19_784, 'capturedContexts' => 0],
            $this->bodyOfTheOnlyReport()['droppedEvents'],
        );
    }

    public function testARejectionThatCannotBeRecordedLogsAWarningNamingTheFile(): void
    {
        $this->startSdkServerServing([], [['status' => 401]]);
        $client = $this->initializedClient();
        $client->getValue('unknown-flag', false);
        $client->dispose();
        $fileOfTheSendingPause = $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry-pause-'
            . hash('sha384', $this->server?->url . '/server/telemetry/v1') . '.json';
        mkdir($fileOfTheSendingPause);

        $this->endARequestAfterTheFlushInterval();

        $warnings = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        self::assertCount(2, $warnings);
        self::assertSame(['file' => $fileOfTheSendingPause], $warnings[0]);
        self::assertSame(401, $warnings[1]['status'] ?? null);
    }

    public function testARequestThatReadNothingAddsNothingToTheTelemetryOfTheLocalStore(): void
    {
        $this->startSdkServerServing([]);
        $client = $this->initializedClient();

        $client->dispose();

        self::assertNotContains('telemetry.jsonl', TemporaryFolder::entriesOf($this->localStoreFolder()));
        self::assertNotContains('telemetry-tally.json', TemporaryFolder::entriesOf($this->localStoreFolder()));
    }

    /**
     * @param array<string, array<string, mixed>> $configs
     * @param list<ScriptedAnswer> $answersToReports
     */
    private function startSdkServerServing(array $configs, array $answersToReports = [['status' => 200]]): void
    {
        $this->server = ScriptedSdkServer::answering([
            ['status' => 200, 'body' => self::serverSdkPayloadOf($configs)],
            ...$answersToReports,
        ]);
    }

    private function client(
        int $flushInterval,
        ?Metadata $metadata = null,
        int $eventQueueLimit = 5_000,
    ): ConfigDirectorClient {
        if ($this->server === null) {
            throw new \LogicException('The test starts the SDK server before it creates a client.');
        }

        return ConfigDirector::createClient(
            serverSdkKey: 'server-sdk-key',
            metadata: $metadata,
            connection: new ConnectionOptions(url: $this->server->url, storagePath: $this->storagePath),
            logger: $this->logger,
            telemetry: new TelemetryOptions(eventQueueLimit: $eventQueueLimit, flushInterval: $flushInterval),
        );
    }

    private function initializedClient(int $eventQueueLimit = 5_000, ?Metadata $metadata = null): ConfigDirectorClient
    {
        $client = $this->client(flushInterval: 60_000, metadata: $metadata, eventQueueLimit: $eventQueueLimit);
        $client->initialize();

        return $client;
    }

    private function endARequestAfterTheFlushInterval(?Metadata $metadata = null, int $eventQueueLimit = 5_000): void
    {
        $client = $this->client(flushInterval: 1, metadata: $metadata, eventQueueLimit: $eventQueueLimit);
        $client->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();

        $client->dispose();
    }

    private function releaseCachedMemoryAndRestoreTheMemoryLimitBeforeTheTest(): void
    {
        gc_mem_caches();
        ini_set('memory_limit', $this->memoryLimitBeforeTheTest);
    }

    private static function letTheStoredTelemetryAgePastOneMillisecond(): void
    {
        $deadline = hrtime(true) + 3_000_000;
        while (hrtime(true) < $deadline) {
            usleep(500);
        }
    }

    private function localStoreFolder(): string
    {
        return $this->storagePath . DIRECTORY_SEPARATOR . hash('sha384', 'server-sdk-key');
    }

    /**
     * @return list<mixed>
     */
    private function capturedContextsKeptInTheLocalStore(): array
    {
        $telemetryFileLines = file(
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl',
            FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES,
        );
        self::assertIsArray($telemetryFileLines);

        $capturedContexts = [];
        foreach ($telemetryFileLines as $telemetryFileLine) {
            $telemetryOfAClient = json_decode($telemetryFileLine, associative: true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($telemetryOfAClient);
            self::assertIsArray($telemetryOfAClient['capturedContexts']);
            $capturedContexts = [...$capturedContexts, ...array_values($telemetryOfAClient['capturedContexts'])];
        }

        return $capturedContexts;
    }

    /**
     * @return list<RecordedRequest>
     */
    private function telemetryRequestsReceived(): array
    {
        return array_values(array_filter(
            $this->server?->requestsReceived() ?? [],
            static fn(array $request): bool => $request['path'] === '/server/telemetry/v1',
        ));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function bodiesOfTheReports(): array
    {
        $bodies = [];
        foreach ($this->telemetryRequestsReceived() as $report) {
            self::assertIsArray($report['body']);
            $bodies[] = $report['body'];
        }

        return $bodies;
    }

    /**
     * @param array<array-key, mixed> $bodyOfAReport
     */
    private static function appNameAndVersionReportedIn(array $bodyOfAReport): string
    {
        self::assertIsArray($bodyOfAReport['metaContext']);
        $appName = $bodyOfAReport['metaContext']['appName'] ?? '';
        $appVersion = $bodyOfAReport['metaContext']['appVersion'] ?? '';
        self::assertIsString($appName);
        self::assertIsString($appVersion);

        return rtrim("{$appName} {$appVersion}");
    }

    /**
     * @param array<array-key, mixed> $bodyOfAReport
     *
     * @return list<mixed>
     */
    private static function evaluationsReportedIn(array $bodyOfAReport): array
    {
        self::assertIsArray($bodyOfAReport['aggregatedEvents']);
        self::assertIsArray($bodyOfAReport['aggregatedEvents']['evaluatedConfig']);

        return array_values($bodyOfAReport['aggregatedEvents']['evaluatedConfig']);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function evaluatedKeysOfTheReportsByAppNameAndVersion(): array
    {
        $evaluatedKeys = [];
        foreach ($this->bodiesOfTheReports() as $body) {
            $appNameAndVersion = self::appNameAndVersionReportedIn($body);
            $evaluatedKeys[$appNameAndVersion] = [
                ...$evaluatedKeys[$appNameAndVersion] ?? [],
                ...array_column(array_column(self::evaluationsReportedIn($body), 'event'), 'key'),
            ];
        }
        ksort($evaluatedKeys);

        return $evaluatedKeys;
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function evaluationCountsOfTheReportsByAppNameAndVersion(): array
    {
        $evaluationCounts = [];
        foreach ($this->bodiesOfTheReports() as $body) {
            $appNameAndVersion = self::appNameAndVersionReportedIn($body);
            $evaluationCounts[$appNameAndVersion] = [
                ...$evaluationCounts[$appNameAndVersion] ?? [],
                ...array_column(self::evaluationsReportedIn($body), 'count'),
            ];
        }
        ksort($evaluationCounts);

        return $evaluationCounts;
    }

    /**
     * @return array<string, int>
     */
    private function trackedEventsReportedByAppNameAndVersion(): array
    {
        $trackedEvents = [];
        foreach ($this->bodiesOfTheReports() as $body) {
            self::assertIsArray($body['discreteEvents']);
            self::assertIsArray($body['discreteEvents']['trackedEvents']);
            $appNameAndVersion = self::appNameAndVersionReportedIn($body);
            $trackedEvents[$appNameAndVersion] = ($trackedEvents[$appNameAndVersion] ?? 0)
                + count($body['discreteEvents']['trackedEvents']);
        }
        ksort($trackedEvents);

        return $trackedEvents;
    }

    /**
     * @return array<string, mixed>
     */
    private function droppedEvaluationsReportedByAppNameAndVersion(): array
    {
        $droppedEvaluations = [];
        foreach ($this->bodiesOfTheReports() as $body) {
            self::assertIsArray($body['droppedEvents']);
            $droppedEvaluations[self::appNameAndVersionReportedIn($body)] = $body['droppedEvents']['evaluatedConfig'];
        }
        ksort($droppedEvaluations);

        return $droppedEvaluations;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function bodyOfTheOnlyReport(): array
    {
        $reports = $this->telemetryRequestsReceived();
        self::assertCount(1, $reports);
        self::assertIsArray($reports[0]['body']);

        return $reports[0]['body'];
    }

    /**
     * @return list<array{count: mixed, event: mixed}>
     */
    private function evaluationsOfTheOnlyReport(): array
    {
        $body = $this->bodyOfTheOnlyReport();
        self::assertIsArray($body['aggregatedEvents']);
        self::assertIsArray($body['aggregatedEvents']['evaluatedConfig']);

        $evaluations = [];
        foreach ($body['aggregatedEvents']['evaluatedConfig'] as $entry) {
            self::assertIsArray($entry);
            $evaluations[] = ['count' => $entry['count'], 'event' => $entry['event']];
        }

        return $evaluations;
    }

    /**
     * @return list<mixed>
     */
    private function capturedContextsOfTheOnlyReport(): array
    {
        $body = $this->bodyOfTheOnlyReport();
        self::assertIsArray($body['discreteEvents']);
        self::assertIsArray($body['discreteEvents']['capturedContexts']);

        return array_values($body['discreteEvents']['capturedContexts']);
    }

    /**
     * @return list<array{count: mixed, event: mixed}>
     */
    private function invalidContextsOfTheOnlyReport(): array
    {
        $body = $this->bodyOfTheOnlyReport();
        self::assertIsArray($body['aggregatedEvents']);
        self::assertIsArray($body['aggregatedEvents']['invalidContext']);

        $invalidContexts = [];
        foreach ($body['aggregatedEvents']['invalidContext'] as $entry) {
            self::assertIsArray($entry);
            $invalidContexts[] = ['count' => $entry['count'], 'event' => $entry['event']];
        }

        return $invalidContexts;
    }

    /**
     * @param array<string, array<string, mixed>> $configs
     *
     * @return array<string, mixed>
     */
    private static function serverSdkPayloadOf(array $configs): array
    {
        return [
            'payloadVersion' => 1,
            'environmentId' => 'environment-1',
            'projectId' => 'project-1',
            'configs' => $configs === [] ? new \stdClass() : $configs,
            'segments' => new \stdClass(),
            'kind' => 'full',
            'timestamp' => '2026-11-13T12:00:00.000000Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function configServingEveryContext(string $type, string $value, string $valueId): array
    {
        return [
            'id' => "config-{$valueId}",
            'key' => "key-of-{$valueId}",
            'type' => $type,
            'variations' => [],
            'target' => ['rules' => [], 'defaultValue' => $value, 'defaultValueId' => $valueId],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function integerConfigServingFiftyToTheProPlan(): array
    {
        return [
            'id' => 'config-page-size',
            'key' => 'page-size',
            'type' => 'integer',
            'variations' => [
                ['id' => 'variation-50', 'name' => 'Large', 'value' => '50'],
                ['id' => 'variation-25', 'name' => 'Regular', 'value' => '25'],
            ],
            'target' => [
                'rules' => [
                    [
                        'id' => 'rule-pro-plan',
                        'order' => 0,
                        'type' => 'conditional',
                        'target' => 'value',
                        'percentages' => null,
                        'value' => '50',
                        'valueId' => 'value-50',
                        'variationId' => 'variation-50',
                        'conditions' => [
                            [
                                'kind' => 'attribute',
                                'id' => 'condition-pro-plan',
                                'attribute' => 'traits',
                                'trait' => '/plan',
                                'operator' => 'equals',
                                'targetType' => 'text',
                                'targetValues' => ['pro'],
                            ],
                        ],
                    ],
                ],
                'defaultValue' => '25',
                'defaultValueId' => 'value-25',
                'defaultVariationId' => 'variation-25',
            ],
        ];
    }

    /**
     * @return array{biography: string}
     */
    private static function biographyAtTheTraitsSizeLimit(): array
    {
        return ['biography' => str_repeat('a', 65_536 - strlen('{"biography":""}'))];
    }

    /**
     * @return array{plan: string, note: string}
     */
    private static function proPlanTraitsOfJsonBytes(int $bytes): array
    {
        $noteBytes = $bytes - strlen('{"plan":"pro","note":""}');

        return ['plan' => 'pro', 'note' => str_repeat('x', $noteBytes % 2) . str_repeat('é', intdiv($noteBytes, 2))];
    }

    /**
     * @return array<string, mixed>
     */
    private static function booleanConfigServedByARollout(): array
    {
        return [
            'id' => 'config-new-checkout',
            'key' => 'new-checkout',
            'type' => 'boolean',
            'variations' => [
                ['id' => 'variation-checkout-on', 'name' => 'On', 'value' => 'true'],
                ['id' => 'variation-checkout-off', 'name' => 'Off', 'value' => 'false'],
            ],
            'target' => [
                'rules' => [
                    [
                        'id' => 'rule-checkout-rollout',
                        'order' => 0,
                        'type' => 'percentage',
                        'target' => 'percentage',
                        'percentages' => [
                            [
                                'id' => 'share-checkout-on',
                                'percentage' => 100.0,
                                'value' => 'true',
                                'valueId' => 'value-checkout-on',
                                'variationId' => 'variation-checkout-on',
                            ],
                        ],
                        'value' => null,
                        'valueId' => null,
                        'conditions' => null,
                    ],
                ],
                'defaultValue' => 'false',
                'defaultValueId' => 'value-checkout-off',
                'defaultVariationId' => 'variation-checkout-off',
            ],
        ];
    }
}
