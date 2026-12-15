<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\LocalStore;

use ConfigDirector\Internal\LocalStore\LocalStore;
use ConfigDirector\Internal\LocalStore\PollingPause;
use ConfigDirector\Internal\LocalStore\RefreshLock;
use ConfigDirector\Internal\LocalStore\StoredPayload;
use ConfigDirector\Internal\LocalStore\UnfilledStore;
use ConfigDirector\Tests\Support\RecordingLogger;
use ConfigDirector\Tests\Support\TemporaryFolder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class LocalStoreTest extends TestCase
{
    private const string FOLDER_NAME_OF_SERVER_SDK_KEY
        = '99e826be50488bb9003379140b4378b7493a1f849da2b2422a755a7e89616fe08a37ed842c39f38a236e15eefba041de';

    private const string POLLING_PAUSE_FILE_NAME_OF_THE_POLLED_URL = 'polling-pause-'
        . '80e8c7b147fc0d992b372a223a401185edd387a4310bb17985d46a9096020cbfa21fba2df9c09e7e281484d2a78d1263'
        . '.json';

    private string $storagePath;

    #[\Override]
    protected function setUp(): void
    {
        $this->storagePath = TemporaryFolder::create();
    }

    #[\Override]
    protected function tearDown(): void
    {
        TemporaryFolder::remove($this->storagePath);
    }

    public function testANewStoreHoldsNoPayload(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());

        self::assertNull($store->storedPayload());
    }

    public function testReadingANewStoreLogsNoError(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);

        $store->storedPayload();

        self::assertSame([], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testAPayloadStoredUnderTheRefreshLockIsReadBackByAnotherStoreObject(): void
    {
        $writingStore = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $writingStore->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->replaceStoredPayload(new StoredPayload(
            [
                'payloadVersion' => 1,
                'kind' => 'full',
                'timestamp' => '2026-11-12T10:00:00.123Z',
                'configs' => [
                    'float-config' => [
                        'key' => 'float-config',
                        'target' => ['defaultValue' => '26.0', 'percentage' => 50.0, 'position' => 0],
                    ],
                    'greeting' => ['key' => 'greeting', 'target' => ['defaultValue' => 'héllo/wörld "quoted"']],
                ],
                'segments' => [],
            ],
            1_794_477_600_123,
            '0f8fad5b-d9cb-469f-a165-70867728950e',
        ));
        $refreshLock->release();

        $readingStore = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        self::assertEquals(
            new StoredPayload(
                [
                    'payloadVersion' => 1,
                    'kind' => 'full',
                    'timestamp' => '2026-11-12T10:00:00.123Z',
                    'configs' => [
                        'float-config' => [
                            'key' => 'float-config',
                            'target' => ['defaultValue' => '26.0', 'percentage' => 50.0, 'position' => 0],
                        ],
                        'greeting' => ['key' => 'greeting', 'target' => ['defaultValue' => 'héllo/wörld "quoted"']],
                    ],
                    'segments' => [],
                ],
                1_794_477_600_123,
                '0f8fad5b-d9cb-469f-a165-70867728950e',
            ),
            $readingStore->storedPayload(),
        );
    }

    public function testAWholeNumberedFloatInThePayloadIsReadBackAsAFloat(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['percentage' => 100.0]], 1, 'session-1'));

        self::assertSame(['configs' => ['percentage' => 100.0]], $store->storedPayload()?->payload);
    }

    public function testAStoredPayloadReplacesTheOneStoredBefore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['first' => []]], 1_000, 'session-1'));

        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['second' => []]], 2_000, 'session-1'));

        self::assertEquals(
            new StoredPayload(['configs' => ['second' => []]], 2_000, 'session-1'),
            $store->storedPayload(),
        );
    }

    public function testTheStoreIsAFolderNamedByTheSha384DigestOfTheServerSdkKeyInsideTheStoragePath(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => []], 1, 'session-1'));

        self::assertFileExists(
            $this->storagePath . '/' . self::FOLDER_NAME_OF_SERVER_SDK_KEY . '/payload.json',
        );
    }

    public function testTwoServerSdkKeysSharingAStoragePathKeepTheirOwnPayloads(): void
    {
        $firstStore = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $secondStore = LocalStore::ofServerSdkKey('another-server-sdk-key', $this->storagePath, new RecordingLogger());
        $firstRefreshLock = $firstStore->refreshLockAcquiredWithin(0);
        $secondRefreshLock = $secondStore->refreshLockAcquiredWithin(0);
        self::assertNotNull($firstRefreshLock);
        self::assertNotNull($secondRefreshLock);

        $firstRefreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['first' => []]], 1, 'session-1'));
        $secondRefreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['second' => []]], 2, 'session-2'));

        self::assertEquals(
            new StoredPayload(['configs' => ['first' => []]], 1, 'session-1'),
            $firstStore->storedPayload(),
        );
        self::assertEquals(
            new StoredPayload(['configs' => ['second' => []]], 2, 'session-2'),
            $secondStore->storedPayload(),
        );
    }

    public function testTheServerSdkKeyAppearsInNoFileNameAndNoFileContent(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key-kept-off-disk', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => []], 1, 'session-1'));
        $refreshLock->release();

        $namesAndContents = '';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $namesAndContents .= $file->getPathname() . "\n";
            $namesAndContents .= $file->isFile() ? file_get_contents($file->getPathname()) . "\n" : '';
        }
        self::assertStringContainsString('payload.json', $namesAndContents);
        self::assertStringNotContainsString('server-sdk-key-kept-off-disk', $namesAndContents);
    }

    public function testAPayloadFileThatIsNotJsonIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->payloadFilePath(), 'not json');

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileThatIsNotJsonLogsOneErrorNamingTheFileHoweverOftenItIsRead(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        file_put_contents($this->payloadFilePath(), 'not json');

        $store->storedPayload();
        $store->storedPayload();

        self::assertSame([['file' => $this->payloadFilePath()]], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testAPayloadFileCutShortIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->payloadFilePath(),
            '{"confirmedFreshAt":1794477600123,"sessionId":"session-1","payload":{"configs":{"float-con',
        );

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWithoutASessionIdIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->payloadFilePath(), '{"confirmedFreshAt":1794477600123,"payload":{"configs":{}}}');

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWithoutTheTimeItWasConfirmedFreshIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->payloadFilePath(), '{"sessionId":"session-1","payload":{"configs":{}}}');

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWithoutAPayloadIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->payloadFilePath(), '{"confirmedFreshAt":1794477600123,"sessionId":"session-1"}');

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWhoseJsonIsNotAnObjectIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->payloadFilePath(), '1794477600123');

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWithAnEmptySessionIdIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->payloadFilePath(),
            '{"confirmedFreshAt":1794477600123,"sessionId":"","payload":{"configs":{}}}',
        );

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWhoseTimeConfirmedFreshIsTextIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->payloadFilePath(),
            '{"confirmedFreshAt":"2026-11-12T10:00:00Z","sessionId":"session-1","payload":{"configs":{}}}',
        );

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWhosePayloadIsTextIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->payloadFilePath(),
            '{"confirmedFreshAt":1794477600123,"sessionId":"session-1","payload":"configs"}',
        );

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileWhosePayloadCarriesNoConfigsObjectIsReadAsAnEmptyStoreWithOneError(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        file_put_contents(
            $this->payloadFilePath(),
            '{"confirmedFreshAt":1794477600123,"sessionId":"session-1","payload":{"kind":"full"}}',
        );

        $storedPayload = $store->storedPayload();

        self::assertNull($storedPayload);
        self::assertSame([['file' => $this->payloadFilePath()]], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testADirectoryInPlaceOfThePayloadFileIsReadAsAnEmptyStoreWithOneError(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        mkdir($this->payloadFilePath());

        $storedPayload = $store->storedPayload();

        self::assertNull($storedPayload);
        self::assertSame([['file' => $this->payloadFilePath()]], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testFieldsOfThePayloadFileThatTheSdkDoesNotKnowAreIgnored(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->payloadFilePath(),
            '{"confirmedFreshAt":1794477600123,"sessionId":"session-1","addedLater":true,"payload":{"configs":{}}}',
        );

        self::assertEquals(
            new StoredPayload(['configs' => []], 1_794_477_600_123, 'session-1'),
            $store->storedPayload(),
        );
    }

    public function testAPayloadFileLargerThan32MebibytesIsReadAsAnEmptyStore(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $payloadFile = fopen($this->payloadFilePath(), 'wb');
        self::assertIsResource($payloadFile);
        fwrite($payloadFile, '{"confirmedFreshAt":1794477600123,"sessionId":"session-1","payload":{"configs":{}}}');
        for ($mebibyte = 1; $mebibyte <= 32; $mebibyte++) {
            fwrite($payloadFile, str_repeat(' ', 1024 * 1024));
        }
        fclose($payloadFile);

        self::assertNull($store->storedPayload());
    }

    public function testAPayloadFileOfExactly32MebibytesIsRead(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $json = '{"confirmedFreshAt":1794477600123,"sessionId":"session-1","payload":{"configs":{}}}';
        $payloadFile = fopen($this->payloadFilePath(), 'wb');
        self::assertIsResource($payloadFile);
        fwrite($payloadFile, $json);
        for ($mebibyte = 1; $mebibyte <= 31; $mebibyte++) {
            fwrite($payloadFile, str_repeat(' ', 1024 * 1024));
        }
        fwrite($payloadFile, str_repeat(' ', 1024 * 1024 - strlen($json)));
        fclose($payloadFile);

        self::assertEquals(
            new StoredPayload(['configs' => []], 1_794_477_600_123, 'session-1'),
            $store->storedPayload(),
        );
    }

    public function testAPayloadThatCannotBeWrittenLeavesTheStoredPayloadAndLogsOneErrorNamingTheFile(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['first' => []]], 1_000, 'session-1'));
        mkdir($this->payloadFilePath() . '.tmp');

        $isReplaced = $refreshLock->replaceStoredPayload(
            new StoredPayload(['configs' => ['second' => []]], 2_000, 'session-1'),
        );

        self::assertFalse($isReplaced);
        self::assertEquals(
            new StoredPayload(['configs' => ['first' => []]], 1_000, 'session-1'),
            $store->storedPayload(),
        );
        self::assertSame([['file' => $this->payloadFilePath()]], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testAPayloadThatCannotBeWrittenAsJsonLeavesTheStoredPayloadAndLogsOneErrorNamingTheFile(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['first' => []]], 1_000, 'session-1'));

        $isReplaced = $refreshLock->replaceStoredPayload(
            new StoredPayload(['configs' => ['second' => "not UTF-8: \xB1\x31"]], 2_000, 'session-1'),
        );

        self::assertFalse($isReplaced);
        self::assertEquals(
            new StoredPayload(['configs' => ['first' => []]], 1_000, 'session-1'),
            $store->storedPayload(),
        );
        self::assertSame([['file' => $this->payloadFilePath()]], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testASecondRefreshLockIsNotAcquiredWhileTheFirstIsHeld(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $heldRefreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($heldRefreshLock);

        $secondRefreshLock = $store->refreshLockAcquiredWithin(0);

        self::assertNull($secondRefreshLock);
    }

    public function testAcquiringTheRefreshLockWaitsForAHeldLockUpToTheTimeout(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $heldRefreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($heldRefreshLock);

        $startedAt = hrtime(true);
        $secondRefreshLock = $store->refreshLockAcquiredWithin(200);
        $waitedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;

        self::assertNull($secondRefreshLock);
        self::assertGreaterThanOrEqual(200, $waitedMilliseconds);
        self::assertLessThan(1_000, $waitedMilliseconds);
    }

    public function testAReleasedRefreshLockCanBeAcquiredAgain(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $firstRefreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($firstRefreshLock);

        $firstRefreshLock->release();

        self::assertNotNull($store->refreshLockAcquiredWithin(0));
    }

    public function testARefreshLockThatIsNoLongerReferencedCanBeAcquiredAgain(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $firstRefreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($firstRefreshLock);

        unset($firstRefreshLock);

        self::assertNotNull($store->refreshLockAcquiredWithin(0));
    }

    public function testAReleasedRefreshLockRefusesToReplaceTheStoredPayload(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->release();

        $this->expectException(\LogicException::class);

        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => []], 1, 'session-1'));
    }

    public function testANewStoreHoldsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseRecordedUnderTheRefreshLockIsReadBackByAnotherStoreObject(): void
    {
        $recordingStore = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $recordingStore->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $isRecorded = $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 3_601_000,
                pollFailed: true,
                statusOfTheFailedPoll: 401,
                rejectionsInARow: 3,
            ),
        );
        $refreshLock->release();

        self::assertTrue($isRecorded);
        self::assertEquals(
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 3_601_000,
                pollFailed: true,
                statusOfTheFailedPoll: 401,
                rejectionsInARow: 3,
            ),
            LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger())
                ->pollingPause('https://sdk.example.com/server/polling/v1'),
        );
    }

    public function testAPollingPauseRecordedBeforeAPollIsAnsweredIsReadBackWithoutTheStatusOfAFailedPoll(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: false,
                statusOfTheFailedPoll: null,
                rejectionsInARow: 0,
            ),
        );
        $refreshLock->release();

        self::assertEquals(
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: false,
                statusOfTheFailedPoll: null,
                rejectionsInARow: 0,
            ),
            $store->pollingPause('https://sdk.example.com/server/polling/v1'),
        );
    }

    public function testAPollingPauseIsKeptForTheUrlThatWasPolledOnly(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: true,
                statusOfTheFailedPoll: 503,
                rejectionsInARow: 0,
            ),
        );
        $refreshLock->release();

        self::assertNull($store->pollingPause('https://proxy.example.com/server/polling/v1'));
    }

    public function testThePollingPausesOfTwoUrlsAreKeptSideBySide(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 3_601_000,
                pollFailed: true,
                statusOfTheFailedPoll: 401,
                rejectionsInARow: 0,
            ),
        );

        $refreshLock->recordPollingPause(
            'https://proxy.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 2_000,
                untilEpochMilliseconds: 62_000,
                pollFailed: true,
                statusOfTheFailedPoll: 503,
                rejectionsInARow: 0,
            ),
        );
        $refreshLock->release();

        self::assertEquals(
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 3_601_000,
                pollFailed: true,
                statusOfTheFailedPoll: 401,
                rejectionsInARow: 0,
            ),
            $store->pollingPause('https://sdk.example.com/server/polling/v1'),
        );
        self::assertEquals(
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 2_000,
                untilEpochMilliseconds: 62_000,
                pollFailed: true,
                statusOfTheFailedPoll: 503,
                rejectionsInARow: 0,
            ),
            $store->pollingPause('https://proxy.example.com/server/polling/v1'),
        );
    }

    public function testAPollingPauseFileThatIsNotJsonIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->pollingPauseFilePath(), 'not json');

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWithoutASessionIdIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->pollingPauseFilePath(), '{"recordedAt":1000,"until":61000,"pollFailed":true,"rejectionsInARow":0}');

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWithAnEmptySessionIdIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->pollingPauseFilePath(),
            '{"sessionId":"","recordedAt":1000,"until":61000,"pollFailed":true,"rejectionsInARow":0}',
        );

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWithoutTheTimeItWasRecordedIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->pollingPauseFilePath(), '{"sessionId":"session-1","until":61000,"pollFailed":true,"rejectionsInARow":0}');

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWithoutTheTimeItEndsIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->pollingPauseFilePath(),
            '{"sessionId":"session-1","recordedAt":1000,"pollFailed":true,"rejectionsInARow":0}',
        );

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileThatDoesNotSayWhetherThePollFailedIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->pollingPauseFilePath(), '{"sessionId":"session-1","recordedAt":1000,"until":61000,"rejectionsInARow":0}');

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWhoseRefusalStatusIsTextIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->pollingPauseFilePath(),
            '{"sessionId":"session-1","recordedAt":1000,"until":61000,"pollFailed":true,"refusalStatus":"401","rejectionsInARow":0}',
        );

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWithoutTheRejectionsInARowIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->pollingPauseFilePath(),
            '{"sessionId":"session-1","recordedAt":1000,"until":61000,"pollFailed":true,"refusalStatus":401}',
        );

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWhoseRejectionsInARowAreTextIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->pollingPauseFilePath(),
            '{"sessionId":"session-1","recordedAt":1000,"until":61000,"pollFailed":true,"refusalStatus":401,'
            . '"rejectionsInARow":"2"}',
        );

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWithNegativeRejectionsInARowIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents(
            $this->pollingPauseFilePath(),
            '{"sessionId":"session-1","recordedAt":1000,"until":61000,"pollFailed":true,"refusalStatus":401,'
            . '"rejectionsInARow":-1}',
        );

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseFileWhoseJsonIsNotAnObjectIsReadAsNoPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        file_put_contents($this->pollingPauseFilePath(), '"paused"');

        self::assertNull($store->pollingPause('https://sdk.example.com/server/polling/v1'));
    }

    public function testAPollingPauseThatCannotBeRecordedLogsOneErrorNamingTheFile(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        mkdir($this->pollingPauseFilePath());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $isRecorded = $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: false,
                statusOfTheFailedPoll: null,
                rejectionsInARow: 0,
            ),
        );

        self::assertFalse($isRecorded);
        self::assertSame([['file' => $this->pollingPauseFilePath()]], $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testTheUrlThatWasPolledAppearsInNoFileName(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);

        $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: false,
                statusOfTheFailedPoll: null,
                rejectionsInARow: 0,
            ),
        );
        $refreshLock->release();

        self::assertSame(
            ['lock', self::POLLING_PAUSE_FILE_NAME_OF_THE_POLLED_URL],
            TemporaryFolder::entriesOf(dirname($this->pollingPauseFilePath())),
        );
    }

    public function testAReleasedRefreshLockRefusesToRecordAPollingPause(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->release();

        $this->expectException(\LogicException::class);

        $refreshLock->recordPollingPause(
            'https://sdk.example.com/server/polling/v1',
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: false,
                statusOfTheFailedPoll: null,
                rejectionsInARow: 0,
            ),
        );
    }

    public function testTheFetchOfAnEmptyStoreIsGivenTheRefreshLockItRunsUnder(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());

        $store->storedPayloadFilledWithin(
            3_000,
            static function (int $remainingMilliseconds, RefreshLock $refreshLock): null {
                $refreshLock->recordPollingPause(
                    'https://sdk.example.com/server/polling/v1',
                    new PollingPause(
                        sessionId: 'session-1',
                        recordedAtEpochMilliseconds: 1_000,
                        untilEpochMilliseconds: 61_000,
                        pollFailed: false,
                        statusOfTheFailedPoll: null,
                        rejectionsInARow: 0,
                    ),
                );

                return null;
            },
        );

        self::assertEquals(
            new PollingPause(
                sessionId: 'session-1',
                recordedAtEpochMilliseconds: 1_000,
                untilEpochMilliseconds: 61_000,
                pollFailed: false,
                statusOfTheFailedPoll: null,
                rejectionsInARow: 0,
            ),
            $store->pollingPause('https://sdk.example.com/server/polling/v1'),
        );
    }

    public function testAFetchedPayloadThatCannotBeStoredIsNotGivenToTheRequestThatFetchedIt(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        mkdir($this->payloadFilePath());

        $filledPayload = $store->storedPayloadFilledWithin(
            1_000,
            static fn(): StoredPayload => new StoredPayload(['configs' => ['fetched' => []]], 1_000, 'session-1'),
        );

        self::assertSame(UnfilledStore::UnusableAsItsErrorLineSays, $filledPayload);
    }

    public function testAnEmptyStoreIsFilledWithTheFetchedPayload(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());

        $filledPayload = $store->storedPayloadFilledWithin(
            1_000,
            static fn(): StoredPayload => new StoredPayload(['configs' => ['fetched' => []]], 1_000, 'session-1'),
        );

        self::assertEquals(new StoredPayload(['configs' => ['fetched' => []]], 1_000, 'session-1'), $filledPayload);
        self::assertEquals(
            new StoredPayload(['configs' => ['fetched' => []]], 1_000, 'session-1'),
            LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger())->storedPayload(),
        );
    }

    public function testTheFetchOfAnEmptyStoreIsGivenTheWholeTimeoutWhenNothingHoldsTheRefreshLock(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $remainingMillisecondsGiven = null;

        $store->storedPayloadFilledWithin(
            3_000,
            static function (int $remainingMilliseconds) use (&$remainingMillisecondsGiven): ?StoredPayload {
                $remainingMillisecondsGiven = $remainingMilliseconds;

                return null;
            },
        );

        self::assertGreaterThan(2_500, $remainingMillisecondsGiven);
        self::assertLessThanOrEqual(3_000, $remainingMillisecondsGiven);
    }

    public function testAStoreThatHoldsAPayloadIsNotFetchedAgain(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $refreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($refreshLock);
        $refreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['stored' => []]], 1_000, 'session-1'));
        $refreshLock->release();
        $fetches = 0;

        $filledPayload = $store->storedPayloadFilledWithin(
            1_000,
            static function () use (&$fetches): StoredPayload {
                $fetches++;

                return new StoredPayload(['configs' => ['fetched' => []]], 2_000, 'session-2');
            },
        );

        self::assertSame(0, $fetches);
        self::assertEquals(new StoredPayload(['configs' => ['stored' => []]], 1_000, 'session-1'), $filledPayload);
    }

    public function testAStoreThatHoldsAPayloadIsReadWithoutWaitingForTheRefreshLock(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $heldRefreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($heldRefreshLock);
        $heldRefreshLock->replaceStoredPayload(new StoredPayload(['configs' => ['stored' => []]], 1_000, 'session-1'));

        $startedAt = hrtime(true);
        $filledPayload = $store->storedPayloadFilledWithin(
            2_000,
            static fn(): StoredPayload => new StoredPayload(['configs' => ['fetched' => []]], 2_000, 'session-2'),
        );
        $waitedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;

        self::assertEquals(new StoredPayload(['configs' => ['stored' => []]], 1_000, 'session-1'), $filledPayload);
        self::assertLessThan(1_000, $waitedMilliseconds);
    }

    public function testAFetchThatBringsNothingLeavesTheStoreEmpty(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());

        $filledPayload = $store->storedPayloadFilledWithin(1_000, static fn(): ?StoredPayload => null);

        self::assertSame(UnfilledStore::NothingFetched, $filledPayload);
        self::assertNull($store->storedPayload());
    }

    public function testAnEmptyStoreIsNotFetchedWhileAnotherHolderKeepsTheRefreshLockPastTheTimeout(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());
        $heldRefreshLock = $store->refreshLockAcquiredWithin(0);
        self::assertNotNull($heldRefreshLock);
        $fetches = 0;

        $filledPayload = $store->storedPayloadFilledWithin(
            100,
            static function () use (&$fetches): StoredPayload {
                $fetches++;

                return new StoredPayload(['configs' => ['fetched' => []]], 1_000, 'session-1');
            },
        );

        self::assertSame(0, $fetches);
        self::assertSame(UnfilledStore::RefreshLockHeldPastTheTimeout, $filledPayload);
    }

    public function testAnEmptyStoreWhoseRefreshLockFileCannotBeOpenedIsNotFetchedAndLogsOneError(): void
    {
        $logger = new RecordingLogger();
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, $logger);
        mkdir(dirname($this->payloadFilePath()) . DIRECTORY_SEPARATOR . 'lock');
        $fetches = 0;

        $filledPayload = $store->storedPayloadFilledWithin(
            3_000,
            static function () use (&$fetches): StoredPayload {
                $fetches++;

                return new StoredPayload(['configs' => ['fetched' => []]], 1_000, 'session-1');
            },
        );

        self::assertSame(0, $fetches);
        self::assertSame(UnfilledStore::UnusableAsItsErrorLineSays, $filledPayload);
        self::assertCount(1, $logger->contextsLoggedAt(LogLevel::ERROR));
    }

    public function testFillingTheStoreReleasesTheRefreshLock(): void
    {
        $store = LocalStore::ofServerSdkKey('server-sdk-key', $this->storagePath, new RecordingLogger());

        $store->storedPayloadFilledWithin(
            1_000,
            static fn(): StoredPayload => new StoredPayload(['configs' => []], 1_000, 'session-1'),
        );

        self::assertNotNull($store->refreshLockAcquiredWithin(0));
    }

    private function pollingPauseFilePath(): string
    {
        return $this->storagePath
            . DIRECTORY_SEPARATOR . self::FOLDER_NAME_OF_SERVER_SDK_KEY
            . DIRECTORY_SEPARATOR . self::POLLING_PAUSE_FILE_NAME_OF_THE_POLLED_URL;
    }

    private function payloadFilePath(): string
    {
        return $this->storagePath
            . DIRECTORY_SEPARATOR . self::FOLDER_NAME_OF_SERVER_SDK_KEY
            . DIRECTORY_SEPARATOR . 'payload.json';
    }
}
