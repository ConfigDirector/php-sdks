<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\Client;

use ConfigDirector\ConfigDirectorClient;
use ConfigDirector\Context;
use ConfigDirector\Internal\Client\DefaultConfigDirectorClient;
use ConfigDirector\Internal\Client\EventHandlers;
use ConfigDirector\Internal\Connection\ServerSdkPayload;
use ConfigDirector\Internal\Identity\SdkIdentity;
use ConfigDirector\Internal\LocalStore\FileLock;
use ConfigDirector\Internal\LocalStore\LocalStoreOpenedOnFirstUse;
use ConfigDirector\Internal\Telemetry\EventReporter;
use ConfigDirector\Internal\Telemetry\LocalStoreTelemetry;
use ConfigDirector\Internal\Telemetry\TelemetryEndpoint;
use ConfigDirector\Internal\Time\ClientLifetime;
use ConfigDirector\Metadata;
use ConfigDirector\Tests\Support\CloseCountingConnection;
use ConfigDirector\Tests\Support\RecordingLogger;
use ConfigDirector\Tests\Support\ScriptedSdkServer;
use ConfigDirector\Tests\Support\SettableClock;
use ConfigDirector\Tests\Support\TemporaryFolder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * @phpstan-import-type ScriptedAnswer from ScriptedSdkServer
 */
final class ClientTelemetryOverTimeTest extends TestCase
{
    private const int NOVEMBER_12_2026_AT_NOON = 1_794_484_800_000;

    private const int FLUSH_INTERVAL_MILLISECONDS = 30_000;

    private const float RANDOM_FRACTION_OF_THE_LONGEST_WAIT = 1 - PHP_FLOAT_EPSILON;

    private string $storagePath;

    private SettableClock $clock;

    private RecordingLogger $logger;

    /** @var list<ScriptedSdkServer> */
    private array $servers = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->storagePath = TemporaryFolder::create();
        $this->clock = new SettableClock(self::NOVEMBER_12_2026_AT_NOON);
        $this->logger = new RecordingLogger();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        TemporaryFolder::remove($this->storagePath);
    }

    public function testARequestThatEndsOneMillisecondBeforeTheFlushIntervalHasPassedSendsNothing(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS - 1;

        $this->aRequestEnds($server);

        self::assertSame([], $server->requestsReceived());
    }

    public function testTheFirstRequestToEndAFlushIntervalAfterTheFirstClientWasCreatedSendsTheReport(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame([['page-size']], self::keysReportedTo($server));
    }

    public function testEveryEntryOfAReportStartsWhenItsClientWasCreatedAndEndsWhenTheReportIsSent(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        [$report] = $server->requestsReceived();
        self::assertIsArray($report['body']);
        self::assertIsArray($report['body']['aggregatedEvents']);
        self::assertIsArray($report['body']['aggregatedEvents']['evaluatedConfig']);
        self::assertIsArray($report['body']['aggregatedEvents']['evaluatedConfig'][0]);
        self::assertSame(
            '2026-11-12T12:00:00.000Z',
            $report['body']['aggregatedEvents']['evaluatedConfig'][0]['startTime'],
        );
        self::assertSame(
            '2026-11-12T12:00:30.000Z',
            $report['body']['aggregatedEvents']['evaluatedConfig'][0]['endTime'],
        );
    }

    public function testAfterAReportTheNextOneIsSentAFlushIntervalLater(): void
    {
        $server = $this->serverAnswering([['status' => 200], ['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 1;
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS - 2;
        $this->aRequestEnds($server);
        $reportsSentBeforeTheSecondFlushIntervalPassed = count($server->requestsReceived());
        $this->clock->epochMilliseconds += 1;

        $this->aRequestEnds($server);

        self::assertSame(1, $reportsSentBeforeTheSecondFlushIntervalPassed);
        self::assertSame([['page-size'], ['banner']], self::keysReportedTo($server));
        self::assertSame(
            ['2026-11-12T12:00:00.000Z', '2026-11-12T12:00:30.001Z'],
            self::startTimesReportedTo($server),
        );
    }

    public function testARequestThatEndsWhenNothingWasCollectedSinceTheLastReportSendsNothing(): void
    {
        $server = $this->serverAnswering([['status' => 200], ['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertCount(1, $server->requestsReceived());
    }

    public function testAReadOfADisposedClientSendsNothing(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->dispose();
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;

        $client->getValue('banner', 'Welcome');

        self::assertSame([], $server->requestsReceived());
    }

    public function testARequestThatEndsLongAfterTheLastReportSendsItsOwnTelemetryAtOnce(): void
    {
        $server = $this->serverAnswering([['status' => 200], ['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 600_000;

        $this->aRequestReads('banner', $server);

        self::assertSame([['page-size'], ['banner']], self::keysReportedTo($server));
    }

    public function testAClientOlderThanTheFlushIntervalSendsItsEvaluationsInTheReadThatFindsThemDue(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += 1_000;
        $client->getValue('page-size', 10);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS - 999;

        $client->getValue('page-size', 10);

        [$report] = $server->requestsReceived();
        self::assertIsArray($report['body']);
        self::assertIsArray($report['body']['aggregatedEvents']);
        self::assertIsArray($report['body']['aggregatedEvents']['evaluatedConfig']);
        self::assertSame([2], array_column($report['body']['aggregatedEvents']['evaluatedConfig'], 'count'));
    }

    public function testAClientExactlyAsOldAsTheFlushIntervalSendsNothingInARead(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $client->getValue('page-size', 10);

        self::assertSame([], $server->requestsReceived());
    }

    public function testAClientOfALongRunningProcessSendsOneReportForEachFlushInterval(): void
    {
        $server = $this->serverAnswering([['status' => 200], ['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;
        $client->getValue('page-size', 10);
        $this->clock->epochMilliseconds += 15_000;
        $client->getValue('banner', 'Welcome');
        $this->clock->epochMilliseconds += 15_000;
        $client->getValue('banner', 'Welcome');
        $reportsSentBeforeTheSecondFlushIntervalPassed = count($server->requestsReceived());
        $this->clock->epochMilliseconds += 1;

        $client->getValue('theme', 'light');

        self::assertSame(1, $reportsSentBeforeTheSecondFlushIntervalPassed);
        self::assertSame([['page-size'], ['banner', 'theme']], self::keysReportedTo($server));
    }

    public function testTwoLongRunningProcessesOfOneHostSendOneReportForEachFlushIntervalBetweenThem(): void
    {
        $server = $this->serverAnswering([['status' => 200], ['status' => 200]]);
        $clientOfTheFirstProcess = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += 5_000;
        $clientOfTheSecondProcess = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += 25_001;
        $clientOfTheFirstProcess->getValue('page-size', 10);
        $this->clock->epochMilliseconds += 5_000;
        $clientOfTheSecondProcess->getValue('banner', 'Welcome');
        $reportsSentWhenTheSecondProcessFoundItsEvaluationsDue = count($server->requestsReceived());
        $this->clock->epochMilliseconds += 25_001;

        $clientOfTheFirstProcess->getValue('theme', 'light');

        self::assertSame(1, $reportsSentWhenTheSecondProcessFoundItsEvaluationsDue);
        self::assertSame([['page-size'], ['banner', 'theme']], self::keysReportedTo($server));
    }

    public function testDisposingAClientOlderThanTheFlushIntervalSendsWhatTheLocalStoreHoldsAtOnce(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $clientOfALongRunningProcess = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;
        $this->aRequestReads('page-size', $server);

        $clientOfALongRunningProcess->dispose();

        self::assertSame([['page-size']], self::keysReportedTo($server));
    }

    public function testDisposingAClientExactlyAsOldAsTheFlushIntervalSendsNothingBeforeTheReportIsDue(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestReads('page-size', $server);

        $client->dispose();

        self::assertSame([], $server->requestsReceived());
    }

    public function testDisposingSendsTheReportOnlyAfterTheConnectionWasClosed(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $reportsSentWhenTheConnectionWasClosed = null;
        $client = $this->clientThatOpenedTheLocalStore(
            $server,
            static function () use ($server, &$reportsSentWhenTheConnectionWasClosed): void {
                $reportsSentWhenTheConnectionWasClosed = count($server->requestsReceived());
            },
        );

        $client->dispose();

        self::assertSame(0, $reportsSentWhenTheConnectionWasClosed);
        self::assertCount(1, $server->requestsReceived());
    }

    public function testNothingIsSentUntilThePauseAfterARejectedReportHasPassed(): void
    {
        $server = $this->serverAnswering([['status' => 401], ['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 1_000;
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += 59_999 - 1_001;

        $this->aRequestEnds($server);

        self::assertCount(1, $server->requestsReceived());
    }

    public function testOnceThePauseAfterARejectedReportHasPassedTelemetryIsCollectedAgainWithoutWhatWasReadMeanwhile(): void
    {
        $server = $this->serverAnswering([['status' => 401], ['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 59_999 - 1;
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += 1;
        $this->aRequestReads('theme', $server);
        $reportsSentWhenThePauseHadJustPassed = count($server->requestsReceived());
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        [, $reportAfterThePause] = $server->requestsReceived();
        self::assertIsArray($reportAfterThePause['body']);
        self::assertSame(1, $reportsSentWhenThePauseHadJustPassed);
        self::assertSame([['page-size'], ['theme']], self::keysReportedTo($server));
        self::assertSame(
            ['evaluatedConfig' => 0, 'capturedContexts' => 0],
            $reportAfterThePause['body']['droppedEvents'],
        );
    }

    public function testARejectedReportLogsOneWarningNamingTheStatusAndThePause(): void
    {
        $server = $this->serverAnswering([['status' => 404]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame(
            [['status' => 404, 'pause' => '1 minute']],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
    }

    public function testAfterTheSecondRejectedReportInARowTelemetryIsCollectedAgainOnlyOnceItsPauseHasPassed(): void
    {
        $server = $this->serverAnswering([['status' => 404], ['status' => 404], ['status' => 200]]);
        $this->rejectTwoReportsInARow($server);
        $this->clock->epochMilliseconds += 119_998;
        $this->aRequestReads('theme', $server);
        $this->clock->epochMilliseconds += 1;
        $this->aRequestReads('footer', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame([['page-size'], ['banner'], ['footer']], self::keysReportedTo($server));
    }

    public function testTheSecondRejectedReportInARowLogsAWarningNamingThePauseOfTheSecondStep(): void
    {
        $server = $this->serverAnswering([['status' => 404], ['status' => 404]]);

        $this->rejectTwoReportsInARow($server);

        self::assertSame(
            [['status' => 404, 'pause' => '1 minute'], ['status' => 404, 'pause' => '2 minutes']],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
    }

    public function testAReportRejectedAfterAnAcceptedReportPausesTelemetryForTheFirstStepAgain(): void
    {
        $server = $this->serverAnswering([['status' => 404], ['status' => 200], ['status' => 404]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 59_999;
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->aRequestReads('theme', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame(
            [['status' => 404, 'pause' => '1 minute'], ['status' => 404, 'pause' => '1 minute']],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
    }

    public function testAReportAnsweredWithA503BetweenTwoRejectedReportsLeavesTheSecondRejectionInTheRun(): void
    {
        $server = $this->serverAnswering([['status' => 404], ['status' => 503], ['status' => 404]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 59_999;
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->aRequestReads('theme', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        $warnings = $this->logger->contextsLoggedAt(LogLevel::WARNING);
        self::assertCount(3, $server->requestsReceived());
        self::assertSame(['status' => 404, 'pause' => '2 minutes'], $warnings[2] ?? null);
    }

    public function testARejectionByOneUrlDoesNotStopTheTelemetrySentToAnotherUrl(): void
    {
        $serverThatRejects = $this->serverAnswering([['status' => 401]]);
        $anotherServer = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $serverThatRejects);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($serverThatRejects);
        $this->clock->epochMilliseconds += 1_000;
        $this->aRequestReads('banner', $anotherServer);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($anotherServer);

        self::assertSame([['banner']], self::keysReportedTo($anotherServer));
    }

    public function testATelemetryPauseRecordedByAClockThatWasSetBackSinceDoesNotStopTelemetry(): void
    {
        $server = $this->serverAnswering([['status' => 401], ['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->setTheWallClockBackBy(120_000);
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame([['page-size'], ['banner']], self::keysReportedTo($server));
    }

    public function testTelemetryStoredByAClockThatWasSetBackSinceIsSentAtOnce(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->setTheWallClockBackBy(60_000);

        $this->aRequestEnds($server);

        self::assertSame([['page-size']], self::keysReportedTo($server));
        self::assertSame(['2026-11-12T11:59:00.000Z'], self::startTimesReportedTo($server));
    }

    public function testAClientOfALongRunningProcessLogsAnInvalidKindAgainOnceItMovedItsTelemetryToTheLocalStore(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->getValue('page-size', 10, new Context(kind: 'Device'));
        $client->getValue('page-size', 10, new Context(kind: 'Device'));
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;
        $client->getValue('page-size', 10, new Context(kind: 'Device'));
        $errorsLoggedBeforeTheNextRead = $this->logger->contextsLoggedAt(LogLevel::ERROR);

        $client->getValue('page-size', 10, new Context(kind: 'Device'));
        $client->getValue('page-size', 10, new Context(kind: 'Device'));

        self::assertSame([['kindSample' => 'Device']], $errorsLoggedBeforeTheNextRead);
        self::assertSame(
            [['kindSample' => 'Device'], ['kindSample' => 'Device']],
            $this->logger->contextsLoggedAt(LogLevel::ERROR),
        );
    }

    public function testAClientWhoseTelemetryCannotBeWrittenLogsOneWarningHoweverOftenItTries(): void
    {
        $server = $this->serverAnswering([['status' => 200], ['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $telemetryFile = $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.jsonl';
        mkdir($telemetryFile);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;
        $client->getValue('page-size', 10);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;

        $client->getValue('page-size', 10);

        self::assertSame([['file' => $telemetryFile]], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testARequestThatFindsTheTelemetryLockedByAnotherProcessEndsWithoutItsTelemetryAndLogsOneWarning(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->getValue('page-size', 10);
        $lockOfAnotherProcess = FileLock::exclusiveAcquiredWithin(
            0,
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.lock',
        );
        self::assertInstanceOf(FileLock::class, $lockOfAnotherProcess);

        $disposalStartedAt = hrtime(true);
        $client->dispose();
        $millisecondsTheDisposalTook = intdiv(hrtime(true) - $disposalStartedAt, 1_000_000);
        $lockOfAnotherProcess->release();
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);

        self::assertSame([['banner']], self::keysReportedTo($server));
        self::assertSame(
            [['file' => $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.lock']],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
        self::assertLessThan(1_000, $millisecondsTheDisposalTook);
    }

    public function testARequestThatEndsWhileAnotherAddsItsTelemetryKeepsItsOwnWithoutWaitingAndLogsNothing(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->getValue('banner', 'in-code default value');
        $lockOfARequestAddingItsTelemetry = $this->telemetryLockHeldShared();

        $disposalStartedAt = hrtime(true);
        $client->dispose();
        $millisecondsTheDisposalTook = intdiv(hrtime(true) - $disposalStartedAt, 1_000_000);
        $lockOfARequestAddingItsTelemetry->release();
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);

        self::assertSame([['page-size', 'banner']], self::keysReportedTo($server));
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
        self::assertLessThan(250, $millisecondsTheDisposalTook);
    }

    public function testARequestThatFindsAReportDueWhileAnotherAddsItsTelemetryLeavesTheReportToTheNextRequest(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $lockOfARequestAddingItsTelemetry = $this->telemetryLockHeldShared();

        $requestStartedAt = hrtime(true);
        $this->aRequestReads('banner', $server);
        $millisecondsTheRequestTook = intdiv(hrtime(true) - $requestStartedAt, 1_000_000);
        $reportsSentWhileTheOtherRequestWasAdding = count($server->requestsReceived());
        $lockOfARequestAddingItsTelemetry->release();
        $this->aRequestEnds($server);

        self::assertSame(0, $reportsSentWhileTheOtherRequestWasAdding);
        self::assertSame([['page-size', 'banner']], self::keysReportedTo($server));
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
        self::assertLessThan(250, $millisecondsTheRequestTook);
    }

    public function testTelemetryAddedWhileAnotherRequestKeptTheTallyFromBeingStartedIsReportedOnceALaterRequestStartedIt(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->getValue('page-size', 10);
        $lockOfARequestAddingItsTelemetry = $this->telemetryLockHeldShared();
        $client->dispose();
        $lockOfARequestAddingItsTelemetry->release();
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestReads('banner', $server);
        $reportsSentBeforeAFlushIntervalPassedSinceTheTallyWasStarted = count($server->requestsReceived());
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame(0, $reportsSentBeforeAFlushIntervalPassedSinceTheTallyWasStarted);
        self::assertSame([['page-size', 'banner']], self::keysReportedTo($server));
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testDisposingAClientOlderThanTheFlushIntervalWaitsAQuarterOfASecondForRequestsThatAreAddingTheirTelemetry(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $clientOfALongRunningProcess = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;
        $this->aRequestReads('page-size', $server);
        $lockOfARequestAddingItsTelemetry = $this->telemetryLockHeldShared();

        $disposalStartedAt = hrtime(true);
        $clientOfALongRunningProcess->dispose();
        $millisecondsTheDisposalTook = intdiv(hrtime(true) - $disposalStartedAt, 1_000_000);
        $reportsSentWhileTheOtherRequestWasAdding = count($server->requestsReceived());
        $lockOfARequestAddingItsTelemetry->release();
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);

        self::assertGreaterThanOrEqual(250, $millisecondsTheDisposalTook);
        self::assertSame(0, $reportsSentWhileTheOtherRequestWasAdding);
        self::assertSame([['page-size']], self::keysReportedTo($server));
        self::assertSame([], $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    public function testATrackedEventIsReportedWithTheTimeItWasTracked(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $this->clock->epochMilliseconds += 1_234;
        $client->track('checkout-completed');
        $client->dispose();
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;

        $this->aRequestEnds($server);

        self::assertSame(
            [[['name' => 'checkout-completed', 'happenedAt' => '2026-11-12T12:00:01.234Z']]],
            self::trackedEventsReportedTo($server),
        );
    }

    public function testAClientOlderThanTheFlushIntervalSendsItsTrackedEventsInTheTrackThatFindsThemDue(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->track('checkout-started');
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;

        $client->track('checkout-completed');

        self::assertSame(
            [['checkout-started', 'checkout-completed']],
            array_map(
                static fn(array $trackedEvents): array => array_column($trackedEvents, 'name'),
                self::trackedEventsReportedTo($server),
            ),
        );
    }

    public function testAClientOfALongRunningProcessLogsATrackedEventWarningAgainOnceItMovedItsTelemetryToTheLocalStore(): void
    {
        $server = $this->serverAnswering([['status' => 200]]);
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->track('');
        $client->track('');
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS + 1;
        $client->getValue('page-size', 10);
        $warningsLoggedBeforeTheNextTrack = count($this->logger->contextsLoggedAt(LogLevel::WARNING));

        $client->track('');
        $client->track('');

        self::assertSame(1, $warningsLoggedBeforeTheNextTrack);
        self::assertCount(2, $this->logger->contextsLoggedAt(LogLevel::WARNING));
    }

    /**
     * @param list<ScriptedAnswer> $answersToReports
     */
    private function serverAnswering(array $answersToReports): ScriptedSdkServer
    {
        return $this->servers[] = ScriptedSdkServer::answering($answersToReports);
    }

    private function aRequestReads(string $configKey, ScriptedSdkServer $server): void
    {
        $client = $this->clientThatOpenedTheLocalStore($server);
        $client->getValue($configKey, 'in-code default value');
        $client->dispose();
    }

    private function aRequestEnds(ScriptedSdkServer $server): void
    {
        $this->clientThatOpenedTheLocalStore($server)->dispose();
    }

    private function rejectTwoReportsInARow(ScriptedSdkServer $server): void
    {
        $this->aRequestReads('page-size', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
        $this->clock->epochMilliseconds += 59_999;
        $this->aRequestReads('banner', $server);
        $this->clock->epochMilliseconds += self::FLUSH_INTERVAL_MILLISECONDS;
        $this->aRequestEnds($server);
    }

    /**
     * @param (\Closure(): void)|null $whileTheConnectionCloses
     */
    private function clientThatOpenedTheLocalStore(
        ScriptedSdkServer $server,
        ?\Closure $whileTheConnectionCloses = null,
    ): ConfigDirectorClient {
        $localStore = new LocalStoreOpenedOnFirstUse('server-sdk-key', $this->storagePath, $this->logger);
        $localStore->store();

        return new DefaultConfigDirectorClient(
            connection: new CloseCountingConnection(ServerSdkPayload::ofDefinitions([], []), $whileTheConnectionCloses),
            metadata: new Metadata(),
            timeoutMilliseconds: 3_000,
            logger: $this->logger,
            eventHandlers: new EventHandlers($this->logger),
            telemetry: new LocalStoreTelemetry(
                localStore: $localStore,
                eventReporter: new EventReporter(
                    endpoint: new TelemetryEndpoint(
                        $server->url,
                        'server-sdk-key',
                        new Metadata(),
                        SdkIdentity::ofTheServerSdk(),
                    ),
                    eventQueueLimit: 5_000,
                    clock: $this->clock,
                    randomFraction: static fn(): float => self::RANDOM_FRACTION_OF_THE_LONGEST_WAIT,
                    logger: $this->logger,
                ),
                flushIntervalMilliseconds: self::FLUSH_INTERVAL_MILLISECONDS,
                clientLifetime: new ClientLifetime($this->clock, self::FLUSH_INTERVAL_MILLISECONDS),
                clock: $this->clock,
                logger: $this->logger,
            ),
        );
    }

    private function telemetryLockHeldShared(): FileLock
    {
        $sharedLock = FileLock::sharedAcquiredWithin(
            0,
            $this->localStoreFolder() . DIRECTORY_SEPARATOR . 'telemetry.lock',
        );
        self::assertInstanceOf(FileLock::class, $sharedLock);

        return $sharedLock;
    }

    private function localStoreFolder(): string
    {
        return $this->storagePath . DIRECTORY_SEPARATOR . hash('sha384', 'server-sdk-key');
    }

    /**
     * @return list<mixed>
     */
    private static function startTimesReportedTo(ScriptedSdkServer $server): array
    {
        $startTimeOfEachReport = [];
        foreach ($server->requestsReceived() as $report) {
            self::assertIsArray($report['body']);
            self::assertIsArray($report['body']['aggregatedEvents']);
            self::assertIsArray($report['body']['aggregatedEvents']['evaluatedConfig']);
            self::assertIsArray($report['body']['aggregatedEvents']['evaluatedConfig'][0]);
            $startTimeOfEachReport[] = $report['body']['aggregatedEvents']['evaluatedConfig'][0]['startTime'];
        }

        return $startTimeOfEachReport;
    }

    /**
     * @return list<list<mixed>>
     */
    private static function trackedEventsReportedTo(ScriptedSdkServer $server): array
    {
        $trackedEventsOfEachReport = [];
        foreach ($server->requestsReceived() as $report) {
            self::assertIsArray($report['body']);
            self::assertIsArray($report['body']['discreteEvents']);
            self::assertIsArray($report['body']['discreteEvents']['trackedEvents']);
            $trackedEventsOfEachReport[] = array_values($report['body']['discreteEvents']['trackedEvents']);
        }

        return $trackedEventsOfEachReport;
    }

    /**
     * @return list<list<mixed>>
     */
    private static function keysReportedTo(ScriptedSdkServer $server): array
    {
        $keysOfEachReport = [];
        foreach ($server->requestsReceived() as $report) {
            self::assertIsArray($report['body']);
            self::assertIsArray($report['body']['aggregatedEvents']);
            self::assertIsArray($report['body']['aggregatedEvents']['evaluatedConfig']);
            $keysOfEachReport[] = array_column(
                array_column($report['body']['aggregatedEvents']['evaluatedConfig'], 'event'),
                'key',
            );
        }

        return $keysOfEachReport;
    }
}
