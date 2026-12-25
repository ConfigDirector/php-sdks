<?php

declare(strict_types=1);

namespace ConfigDirector\Tests;

use ConfigDirector\ConfigDirector;
use ConfigDirector\ConfigDirectorClient;
use ConfigDirector\ConfigEvaluatedEvent;
use ConfigDirector\ConfigEvaluation;
use ConfigDirector\ConfigState;
use ConfigDirector\ConnectionOptions;
use ConfigDirector\Context;
use ConfigDirector\EvaluationReason;
use ConfigDirector\TelemetryOptions;
use ConfigDirector\Tests\Support\RecordingLogger;
use ConfigDirector\Tests\Support\ScriptedSdkServer;
use ConfigDirector\Tests\Support\TemporaryFolder;
use ConfigDirector\Variation;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * @phpstan-type WireConfig array{
 *     id: string,
 *     key: string,
 *     type: string,
 *     variations: list<array<string, string>>,
 *     target: array<string, mixed>,
 * }
 */
final class ClientPrerequisitesTest extends TestCase
{
    private string $storagePath;

    private RecordingLogger $logger;

    private ?ScriptedSdkServer $server = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->storagePath = TemporaryFolder::create();
        $this->logger = new RecordingLogger();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->server?->stop();
        TemporaryFolder::remove($this->storagePath);
    }

    public function testAContextThatMeetsThePrerequisiteIsServedTheValueOfTheRuleItMatches(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', false, self::ana());

        self::assertEquals(
            new ConfigEvaluation(
                key: 'express-pay',
                value: true,
                valueId: 'value-express-pay-on',
                variation: null,
                isDefaultValue: false,
                reason: EvaluationReason::FoundMatch,
                context: self::ana(),
            ),
            $evaluation,
        );
    }

    public function testAContextThatMeetsThePrerequisiteAndMatchesNoRuleIsServedTheDefaultTargetingRuleValue(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', true, self::ben());

        self::assertFalse($evaluation->value);
        self::assertSame('value-express-pay-off', $evaluation->valueId);
        self::assertSame(EvaluationReason::FoundMatch, $evaluation->reason);
    }

    public function testAContextThatFailsThePrerequisiteIsServedTheNotMetValueAndNotTheInCodeDefaultValue(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', true, self::cleo());

        self::assertEquals(
            new ConfigEvaluation(
                key: 'express-pay',
                value: false,
                valueId: 'value-express-pay-not-met',
                variation: null,
                isDefaultValue: false,
                reason: EvaluationReason::PrerequisiteNotMet,
                context: self::cleo(),
            ),
            $evaluation,
        );
    }

    public function testAContextInASegmentOfTheConfigsOwnRulesThatFailsThePrerequisiteIsServedTheNotMetValue(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', true, self::dev());

        self::assertFalse($evaluation->value);
        self::assertSame(EvaluationReason::PrerequisiteNotMet, $evaluation->reason);
    }

    public function testGetValueReturnsTheNotMetValue(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        self::assertFalse($client->getValue('express-pay', true, self::cleo()));
    }

    public function testTheReasonOfTheNotMetValueHasTheTextEverySdkUses(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', true, self::cleo());

        self::assertSame('prerequisite-not-met', $evaluation->reason->value);
    }

    public function testTheNotMetValueCarriesTheVariationItNames(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::checkoutCopyWithARolloutAndANotMetVariation()]);

        $evaluation = $client->evaluate('checkout-copy', 'none', self::cleo());

        self::assertSame('Buy', $evaluation->value);
        self::assertEquals(new Variation('variation-holdout', 'Holdout'), $evaluation->variation);
    }

    public function testTheNotMetValueIsServedWhenThePayloadDoesNotHoldThePrerequisiteConfig(): void
    {
        $client = $this->clientHolding([self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', true, self::ana());

        self::assertFalse($evaluation->value);
        self::assertSame(EvaluationReason::PrerequisiteNotMet, $evaluation->reason);
    }

    public function testTheNotMetValueIsServedWhenThePrerequisiteConfigCannotBeRead(): void
    {
        $newCheckoutWithoutAType = self::newCheckout();
        $newCheckoutWithoutAType['type'] = '';
        $client = $this->clientHolding([$newCheckoutWithoutAType, self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', true, self::ana());

        self::assertFalse($evaluation->value);
        self::assertSame(EvaluationReason::PrerequisiteNotMet, $evaluation->reason);
    }

    public function testAChainOfFiveConfigsIsMet(): void
    {
        $client = $this->clientHolding(self::chainOfConfigs(5));

        $evaluation = $client->evaluate('config-1', 'none');

        self::assertSame('on', $evaluation->value);
        self::assertSame(EvaluationReason::FoundMatch, $evaluation->reason);
    }

    public function testTheSixthConfigOfAChainIsNotEvaluatedSoTheNotMetValueIsServed(): void
    {
        $client = $this->clientHolding(self::chainOfConfigs(6));

        $evaluation = $client->evaluate('config-1', 'none');

        self::assertSame('not-met', $evaluation->value);
        self::assertSame(EvaluationReason::PrerequisiteNotMet, $evaluation->reason);
    }

    public function testANotMetValueThatCannotBeReadAsTheRequestedTypeReturnsTheInCodeDefaultValue(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $evaluation = $client->evaluate('express-pay', 'none', self::cleo());

        self::assertSame('none', $evaluation->value);
        self::assertTrue($evaluation->isDefaultValue);
        self::assertSame(EvaluationReason::TypeMismatch, $evaluation->reason);
    }

    public function testANotMetValueThatIsAJsonNumberIsReadAsItsText(): void
    {
        $columns = self::withPrerequisites(
            self::configServing('columns', '4', 'integer'),
            [self::prerequisiteOn('page-size', 'is one of', ['50'])],
            '',
        );
        $columns['target']['prerequisitesNotMetValue'] = 2;
        $client = $this->clientHolding([self::configServing('page-size', '25', 'integer'), $columns]);

        self::assertSame(2, $client->getValue('columns', 0));
    }

    public function testATargetValueThatIsAJsonNumberIsComparedByItsText(): void
    {
        $rows = self::withPrerequisites(
            self::configServing('rows', '8', 'integer'),
            [self::prerequisiteOn('page-size', 'is one of', [25])],
            '1',
        );
        $client = $this->clientHolding([self::configServing('page-size', '25', 'integer'), $rows]);

        self::assertSame(8, $client->getValue('rows', 0));
    }

    public function testAConfigWithAnEmptyListOfPrerequisitesRunsItsTargetingRules(): void
    {
        $client = $this->clientHolding([self::withPrerequisites(self::configServing('theme', 'dark'), [], 'light')]);

        $evaluation = $client->evaluate('theme', 'none');

        self::assertSame('dark', $evaluation->value);
        self::assertSame(EvaluationReason::FoundMatch, $evaluation->reason);
    }

    public function testAConfigWithAPrerequisiteWithoutAConfigIdIsSkipped(): void
    {
        $this->assertThemeIsSkippedFor(
            ['operator' => 'is one of', 'targetValues' => ['true']],
            'a prerequisite has no configId',
        );
    }

    public function testAConfigWithAPrerequisiteWithoutAnOperatorIsSkipped(): void
    {
        $this->assertThemeIsSkippedFor(
            ['configId' => 'id-of-new-checkout', 'targetValues' => ['true']],
            'a prerequisite has no operator',
        );
    }

    public function testAConfigWithAPrerequisiteWhoseTargetValueIsAnObjectIsSkipped(): void
    {
        $this->assertThemeIsSkippedFor(
            self::prerequisiteOn('new-checkout', 'is one of', [['value' => 'true']]),
            'a prerequisite has a target value that is not text',
        );
    }

    public function testAConfigWithAPrerequisiteThatIsNotAnObjectIsSkipped(): void
    {
        $this->assertThemeIsSkippedFor('new-checkout', 'a prerequisite is not an object');
    }

    public function testConfigEvaluatedFiresOnceForTheConfigThatWasReadAndNotForThePrerequisiteConfig(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);
        $evaluations = [];
        $client->on('configEvaluated', static function (ConfigEvaluatedEvent $event) use (&$evaluations): void {
            $evaluations[] = $event->evaluation;
        });

        $client->getValue('express-pay', true, self::cleo());

        self::assertEquals(
            [
                new ConfigEvaluation(
                    key: 'express-pay',
                    value: false,
                    valueId: 'value-express-pay-not-met',
                    variation: null,
                    isDefaultValue: false,
                    reason: EvaluationReason::PrerequisiteNotMet,
                    context: self::cleo(),
                ),
            ],
            $evaluations,
        );
    }

    public function testTelemetryReportsTheConfigThatWasReadAndNothingForThePrerequisiteConfig(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);
        $client->getValue('express-pay', true, self::cleo());

        $evaluations = $this->evaluationsReportedAfterDisposing($client);

        self::assertSame(
            [
                [
                    'contextId' => 'cleo',
                    'contextKind' => 'user',
                    'key' => 'express-pay',
                    'type' => 'boolean',
                    'defaultValue' => ['value' => 'true'],
                    'requestedType' => 'bool',
                    'evaluatedValue' => ['value' => 'false'],
                    'evaluatedValueId' => 'value-express-pay-not-met',
                    'usedDefault' => false,
                    'evaluationReason' => 'prerequisite-not-met',
                ],
            ],
            $evaluations,
        );
    }

    public function testTelemetryReportsTheNotMetVariationAndNoRuleOrShareOfTheRolloutNeverReached(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::checkoutCopyWithARolloutAndANotMetVariation()]);
        $client->getValue('checkout-copy', 'none', self::cleo());

        $evaluations = $this->evaluationsReportedAfterDisposing($client);

        self::assertCount(1, $evaluations);
        self::assertSame('variation-holdout', $evaluations[0]['variationId'] ?? null);
        self::assertArrayNotHasKey('ruleId', $evaluations[0]);
        self::assertArrayNotHasKey('shareId', $evaluations[0]);
    }

    public function testTelemetryReportsTheRuleShareAndVariationOfTheRolloutThatServedWhenThePrerequisiteIsMet(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::checkoutCopyWithARolloutAndANotMetVariation()]);
        $client->getValue('checkout-copy', 'none', self::ana());

        $evaluations = $this->evaluationsReportedAfterDisposing($client);

        self::assertCount(1, $evaluations);
        self::assertSame('variation-treatment', $evaluations[0]['variationId'] ?? null);
        self::assertSame('rule-checkout-copy-rollout', $evaluations[0]['ruleId'] ?? null);
        self::assertSame('share-treatment', $evaluations[0]['shareId'] ?? null);
        self::assertSame('found-match', $evaluations[0]['evaluationReason'] ?? null);
    }

    public function testGetAllConfigsReturnsTheNotMetValueWithItsVariationAndNoRuleOrShare(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::checkoutCopyWithARolloutAndANotMetVariation()]);

        $states = $client->getAllConfigs(self::cleo());

        self::assertEquals(
            new ConfigState(
                id: 'id-of-checkout-copy',
                key: 'checkout-copy',
                type: 'string',
                value: 'Buy',
                valueId: 'value-checkout-copy-not-met',
                variation: new Variation('variation-holdout', 'Holdout'),
                ruleId: null,
                shareId: null,
            ),
            $states['checkout-copy'],
        );
    }

    public function testGetAllConfigsChecksAPrerequisiteConfigThatTheRequestedKeysLeaveOut(): void
    {
        $client = $this->clientHolding([self::newCheckout(), self::expressPay()]);

        $states = $client->getAllConfigs(self::ana(), ['express-pay']);

        self::assertSame(['express-pay'], array_keys($states));
        self::assertSame('true', $states['express-pay']->value);
    }

    private function assertThemeIsSkippedFor(mixed $wirePrerequisite, string $cause): void
    {
        $theme = self::withPrerequisites(self::configServing('theme', 'dark'), [$wirePrerequisite], 'light');
        $client = $this->clientHolding([self::newCheckout(), $theme]);

        self::assertSame(EvaluationReason::ConfigStateMissing, $client->evaluate('theme', 'none')->reason);
        self::assertSame(
            [['configKey' => 'theme', 'cause' => $cause]],
            $this->logger->contextsLoggedAt(LogLevel::WARNING),
        );
    }

    private static function ana(): Context
    {
        return new Context(id: 'ana', traits: ['betaTester' => 'true', 'plan' => 'team']);
    }

    private static function ben(): Context
    {
        return new Context(id: 'ben', traits: ['betaTester' => 'true', 'plan' => 'free']);
    }

    private static function cleo(): Context
    {
        return new Context(id: 'cleo', traits: ['plan' => 'team']);
    }

    private static function dev(): Context
    {
        return new Context(id: 'dev', traits: ['staff' => 'true']);
    }

    /**
     * @return WireConfig
     */
    private static function newCheckout(): array
    {
        $config = self::configServing('new-checkout', 'false', 'boolean');
        $config['target']['rules'] = [
            self::ruleOnTheSegment('segment-beta-testers', 'true', 'value-new-checkout-on'),
        ];

        return $config;
    }

    /**
     * @return WireConfig
     */
    private static function expressPay(): array
    {
        $config = self::configServing('express-pay', 'false', 'boolean');
        $config['target']['defaultValueId'] = 'value-express-pay-off';
        $config['target']['rules'] = [
            self::ruleOnTheSegment('segment-team-plan', 'true', 'value-express-pay-on'),
            ['order' => 1] + self::ruleOnTheSegment('segment-internal-staff', 'true', 'value-express-pay-on'),
        ];

        return self::withPrerequisites(
            $config,
            [self::prerequisiteOn('new-checkout', 'is one of', ['true'])],
            'false',
        );
    }

    /**
     * @return WireConfig
     */
    private static function checkoutCopyWithARolloutAndANotMetVariation(): array
    {
        $config = self::configServing('checkout-copy', 'Order');
        $config['variations'] = [
            ['id' => 'variation-treatment', 'name' => 'Treatment', 'value' => 'Pay now'],
            ['id' => 'variation-holdout', 'name' => 'Holdout', 'value' => 'Buy'],
        ];
        $config['target']['rules'] = [
            [
                'id' => 'rule-checkout-copy-rollout',
                'order' => 0,
                'type' => 'percentage',
                'target' => 'percentage',
                'percentages' => [
                    [
                        'id' => 'share-treatment',
                        'percentage' => 100,
                        'value' => 'Pay now',
                        'valueId' => 'value-pay-now',
                        'variationId' => 'variation-treatment',
                    ],
                ],
            ],
        ];
        $config['target']['prerequisitesNotMetVariationId'] = 'variation-holdout';

        return self::withPrerequisites(
            $config,
            [self::prerequisiteOn('new-checkout', 'is one of', ['true'])],
            'Buy',
        );
    }

    /**
     * @return list<WireConfig>
     */
    private static function chainOfConfigs(int $length): array
    {
        $configs = [self::configServing("config-{$length}", 'on')];
        for ($position = $length - 1; $position >= 1; $position--) {
            $configs[] = self::withPrerequisites(
                self::configServing("config-{$position}", 'on'),
                [self::prerequisiteOn('config-' . ($position + 1), 'is one of', ['on'])],
                'not-met',
            );
        }

        return $configs;
    }

    /**
     * @return WireConfig
     */
    private static function configServing(
        string $configKey,
        string $defaultTargetingRuleValue,
        string $type = 'string',
    ): array {
        return [
            'id' => "id-of-{$configKey}",
            'key' => $configKey,
            'type' => $type,
            'variations' => [],
            'target' => [
                'rules' => [],
                'defaultValue' => $defaultTargetingRuleValue,
                'defaultValueId' => "value-id-of-{$configKey}",
            ],
        ];
    }

    /**
     * @param WireConfig $config
     * @param list<mixed> $prerequisites
     *
     * @return WireConfig
     */
    private static function withPrerequisites(array $config, array $prerequisites, string $notMetValue): array
    {
        $config['target']['prerequisites'] = $prerequisites;
        $config['target']['prerequisitesNotMetValue'] = $notMetValue;
        $config['target']['prerequisitesNotMetValueId'] = "value-{$config['key']}-not-met";

        return $config;
    }

    /**
     * @param list<mixed> $targetValues
     *
     * @return array{configId: string, operator: string, targetValues: list<mixed>}
     */
    private static function prerequisiteOn(string $configKey, string $operator, array $targetValues): array
    {
        return ['configId' => "id-of-{$configKey}", 'operator' => $operator, 'targetValues' => $targetValues];
    }

    /**
     * @return array<string, mixed>
     */
    private static function ruleOnTheSegment(string $segmentId, string $value, string $valueId): array
    {
        return [
            'id' => "rule-{$segmentId}",
            'order' => 0,
            'type' => 'conditional',
            'target' => 'value',
            'value' => $value,
            'valueId' => $valueId,
            'conditions' => [['kind' => 'segment', 'operator' => 'in', 'segmentId' => $segmentId]],
        ];
    }

    /**
     * @return array{groups: list<list<array<string, mixed>>>}
     */
    private static function segmentOfTheTrait(string $traitPointer, string $text): array
    {
        return [
            'groups' => [
                [
                    [
                        'kind' => 'attribute',
                        'attribute' => 'traits',
                        'trait' => $traitPointer,
                        'operator' => 'equals',
                        'targetType' => 'text',
                        'targetValues' => [$text],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param list<WireConfig> $configs
     */
    private function clientHolding(array $configs): ConfigDirectorClient
    {
        $this->server = ScriptedSdkServer::answering([
            [
                'status' => 200,
                'body' => [
                    'payloadVersion' => 1,
                    'configs' => array_column($configs, null, 'key'),
                    'segments' => [
                        'segment-beta-testers' => self::segmentOfTheTrait('/betaTester', 'true'),
                        'segment-team-plan' => self::segmentOfTheTrait('/plan', 'team'),
                        'segment-internal-staff' => self::segmentOfTheTrait('/staff', 'true'),
                    ],
                    'kind' => 'full',
                    'timestamp' => '2026-12-25T12:00:00.000000Z',
                ],
            ],
            ['status' => 200],
        ]);
        $client = $this->client(flushInterval: 60_000);
        $client->initialize();

        return $client;
    }

    private function client(int $flushInterval): ConfigDirectorClient
    {
        if ($this->server === null) {
            throw new \LogicException('The test starts the SDK server before it creates a client.');
        }

        return ConfigDirector::createClient(
            serverSdkKey: 'server-sdk-key',
            connection: new ConnectionOptions(url: $this->server->url, storagePath: $this->storagePath),
            logger: $this->logger,
            telemetry: new TelemetryOptions(flushInterval: $flushInterval),
        );
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function evaluationsReportedAfterDisposing(ConfigDirectorClient $client): array
    {
        $client->dispose();
        $clientThatSendsTheReport = $this->client(flushInterval: 1);
        $clientThatSendsTheReport->initialize();
        self::letTheStoredTelemetryAgePastOneMillisecond();
        $clientThatSendsTheReport->dispose();

        $reports = array_values(array_filter(
            $this->server?->requestsReceived() ?? [],
            static fn(array $request): bool => $request['path'] === '/server/telemetry/v1',
        ));
        self::assertCount(1, $reports);
        $report = $reports[0]['body'];
        self::assertIsArray($report);
        self::assertIsArray($report['aggregatedEvents']);
        self::assertIsArray($report['aggregatedEvents']['evaluatedConfig']);
        $evaluations = [];
        foreach ($report['aggregatedEvents']['evaluatedConfig'] as $entry) {
            self::assertIsArray($entry);
            self::assertSame(1, $entry['count']);
            self::assertIsArray($entry['event']);
            $evaluations[] = $entry['event'];
        }

        return $evaluations;
    }

    private static function letTheStoredTelemetryAgePastOneMillisecond(): void
    {
        $deadline = hrtime(true) + 3_000_000;
        while (hrtime(true) < $deadline) {
            usleep(500);
        }
    }
}
