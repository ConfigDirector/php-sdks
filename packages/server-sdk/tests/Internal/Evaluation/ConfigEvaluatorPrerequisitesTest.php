<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\Evaluation;

use ConfigDirector\Internal\Evaluation\AttributeCondition;
use ConfigDirector\Internal\Evaluation\ConfigEvaluator;
use ConfigDirector\Internal\Evaluation\EvaluationContext;
use ConfigDirector\Internal\Evaluation\Prerequisite;
use ConfigDirector\Internal\Evaluation\RolloutShare;
use ConfigDirector\Internal\Evaluation\Rule;
use ConfigDirector\Internal\Evaluation\Segment;
use ConfigDirector\Internal\Evaluation\SegmentCondition;
use ConfigDirector\Internal\Evaluation\ServedBy;
use ConfigDirector\Internal\Evaluation\ServedValue;
use ConfigDirector\Internal\Evaluation\Share;
use ConfigDirector\Internal\Evaluation\TargetingRules;
use PHPUnit\Framework\TestCase;

final class ConfigEvaluatorPrerequisitesTest extends TestCase
{
    private const string NEW_CHECKOUT_ID = '11111111-1111-4111-8111-111111111111';

    private const string EXPRESS_PAY_ID = '22222222-2222-4222-8222-222222222222';

    private const string PRICING_ID = '33333333-3333-4333-8333-333333333333';

    /** @var list<string> */
    private array $configIdsLookedUp = [];

    public function testAContextThatMeetsThePrerequisiteIsServedByTheRuleThatMatches(): void
    {
        $servedValue = $this->expressPayServedTo(new EvaluationContext('ana', traits: ['plan' => 'team']), [
            self::NEW_CHECKOUT_ID => self::rulesServing('true'),
        ]);

        self::assertEquals(new ServedValue(
            value: 'true',
            valueId: 'value-express-pay-on',
            variationId: null,
            rolloutShare: null,
            servedBy: ServedBy::MatchingRule,
        ), $servedValue);
    }

    public function testAContextThatMeetsThePrerequisiteAndMatchesNoRuleIsServedTheDefaultTargetingRuleValue(): void
    {
        $servedValue = $this->expressPayServedTo(new EvaluationContext('ben', traits: ['plan' => 'free']), [
            self::NEW_CHECKOUT_ID => self::rulesServing('true'),
        ]);

        self::assertEquals(new ServedValue(
            value: 'false',
            valueId: 'value-express-pay-off',
            variationId: null,
            rolloutShare: null,
            servedBy: ServedBy::DefaultTargetingRule,
        ), $servedValue);
    }

    public function testAContextThatFailsThePrerequisiteIsServedTheNotMetValueWithItsValueIdAndVariation(): void
    {
        $servedValue = $this->expressPayServedTo(new EvaluationContext('cleo', traits: ['plan' => 'team']), [
            self::NEW_CHECKOUT_ID => self::rulesServing('false'),
        ]);

        self::assertEquals(new ServedValue(
            value: 'unavailable',
            valueId: 'value-express-pay-not-met',
            variationId: 'variation-express-pay-not-met',
            rolloutShare: null,
            servedBy: ServedBy::UnmetPrerequisite,
        ), $servedValue);
    }

    public function testAContextThatFailsThePrerequisiteReachesNoRolloutOfTheConfig(): void
    {
        $targetingRules = self::rulesServing(
            'classic',
            [self::isOneOf(self::NEW_CHECKOUT_ID, 'true')],
            [self::rolloutToEveryone('guided')],
        );

        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('cleo'), [
            self::EXPRESS_PAY_ID => $targetingRules,
            self::NEW_CHECKOUT_ID => self::rulesServing('false'),
        ]);

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
        self::assertNull($servedValue->rolloutShare);
    }

    public function testTheRolloutOfAConfigWhosePrerequisiteIsMetServesItsShare(): void
    {
        $targetingRules = self::rulesServing(
            'classic',
            [self::isOneOf(self::NEW_CHECKOUT_ID, 'true')],
            [self::rolloutToEveryone('guided')],
        );

        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => $targetingRules,
            self::NEW_CHECKOUT_ID => self::rulesServing('true'),
        ]);

        self::assertSame('guided', $servedValue->value);
        self::assertEquals(new RolloutShare(ruleId: 'rollout', shareId: 'share-guided'), $servedValue->rolloutShare);
    }

    public function testAContextInTheSegmentThePrerequisiteConfigUsesMeetsThePrerequisite(): void
    {
        $servedValue = $this->expressPayServedTo(
            new EvaluationContext('ana', traits: ['beta' => 'true', 'plan' => 'team']),
            [self::NEW_CHECKOUT_ID => self::rulesServingTrueToBetaTesters()],
            ['segment-beta' => self::betaTesters()],
        );

        self::assertSame(ServedBy::MatchingRule, $servedValue->servedBy);
    }

    public function testAContextOutsideTheSegmentThePrerequisiteConfigUsesFailsThePrerequisite(): void
    {
        $servedValue = $this->expressPayServedTo(
            new EvaluationContext('cleo', traits: ['plan' => 'team']),
            [self::NEW_CHECKOUT_ID => self::rulesServingTrueToBetaTesters()],
            ['segment-beta' => self::betaTesters()],
        );

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
    }

    public function testAContextInsideTheRolloutOfThePrerequisiteConfigsOwnIdMeetsThePrerequisite(): void
    {
        $servedToAUserInsideTheRolloutOfNewCheckoutOnly = $this->expressPayServedTo(new EvaluationContext('user-1'), [
            self::NEW_CHECKOUT_ID => self::rulesServing('false', rules: [self::rolloutToHalfOfTheContexts('true')]),
        ]);

        self::assertSame(ServedBy::DefaultTargetingRule, $servedToAUserInsideTheRolloutOfNewCheckoutOnly->servedBy);
    }

    public function testAContextOutsideTheRolloutOfThePrerequisiteConfigsOwnIdFailsThePrerequisite(): void
    {
        $servedToAUserOutsideTheRolloutOfNewCheckoutOnly = $this->expressPayServedTo(new EvaluationContext('ana'), [
            self::NEW_CHECKOUT_ID => self::rulesServing('false', rules: [self::rolloutToHalfOfTheContexts('true')]),
        ]);

        self::assertSame(ServedBy::UnmetPrerequisite, $servedToAUserOutsideTheRolloutOfNewCheckoutOnly->servedBy);
    }

    public function testIsNotOneOfIsMetByAServedValueOutsideTheList(): void
    {
        self::assertTrue($this->isMet(new Prerequisite(self::PRICING_ID, 'is NOT one of', ['basic', 'pro']), 'team'));
    }

    public function testIsNotOneOfIsNotMetByAListedServedValue(): void
    {
        self::assertFalse($this->isMet(new Prerequisite(self::PRICING_ID, 'is NOT one of', ['basic', 'pro']), 'pro'));
    }

    public function testIsOneOfIsMetByTheLastValueListed(): void
    {
        self::assertTrue($this->isMet(new Prerequisite(self::PRICING_ID, 'is one of', ['basic', 'pro']), 'pro'));
    }

    public function testIsOneOfIsMatchedWithoutRegardToCase(): void
    {
        self::assertTrue($this->isMet(new Prerequisite(self::PRICING_ID, 'IS ONE OF', ['pro']), 'pro'));
    }

    public function testAnOperatorTheEvaluatorDoesNotKnowIsNotMet(): void
    {
        self::assertFalse($this->isMet(new Prerequisite(self::PRICING_ID, 'starts with any of', ['pro']), 'pro'));
    }

    public function testTextThatDiffersOnlyInCaseIsNotTheServedValue(): void
    {
        self::assertFalse($this->isMet(new Prerequisite(self::PRICING_ID, 'is one of', ['Pro']), 'pro'));
    }

    public function testANumberWrittenDifferentlyIsNotTheServedValue(): void
    {
        self::assertFalse($this->isMet(new Prerequisite(self::PRICING_ID, 'is one of', ['10.0']), '10'));
    }

    public function testANumberWrittenDifferentlyIsOutsideTheListOfIsNotOneOf(): void
    {
        self::assertTrue($this->isMet(new Prerequisite(self::PRICING_ID, 'is NOT one of', ['10.0']), '10'));
    }

    public function testIsNotOneOfIsMetByAPrerequisiteConfigThatServesNoValue(): void
    {
        self::assertTrue($this->isMet(new Prerequisite(self::PRICING_ID, 'is NOT one of', ['pro']), ''));
    }

    public function testIsOneOfIsNotMetWhenThePrerequisiteConfigIsNotHeld(): void
    {
        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => self::rulesServing('available', [self::isOneOf(self::PRICING_ID, 'pro')]),
        ]);

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
    }

    public function testIsNotOneOfIsNotMetWhenThePrerequisiteConfigIsNotHeld(): void
    {
        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => self::rulesServing(
                'available',
                [new Prerequisite(self::PRICING_ID, 'is NOT one of', ['pro'])],
            ),
        ]);

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
    }

    public function testTheNotMetValueIsServedWhenOnlyTheSecondPrerequisiteIsNotMet(): void
    {
        $servedValue = $this->servedWithPrerequisitesOnNewCheckoutAndPricing(newCheckout: 'true', pricing: 'basic');

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
    }

    public function testTheTargetingRulesRunWhenBothPrerequisitesAreMet(): void
    {
        $servedValue = $this->servedWithPrerequisitesOnNewCheckoutAndPricing(newCheckout: 'true', pricing: 'pro');

        self::assertSame('available', $servedValue->value);
        self::assertSame(ServedBy::DefaultTargetingRule, $servedValue->servedBy);
    }

    public function testPrerequisitesAreCheckedInListOrderUpToTheFirstThatIsNotMet(): void
    {
        $this->servedWithPrerequisitesOnNewCheckoutAndPricing(newCheckout: 'false', pricing: 'pro');

        self::assertSame([self::NEW_CHECKOUT_ID], $this->configIdsLookedUp);
    }

    public function testAPrerequisiteConfigThatFailsItsOwnPrerequisiteIsComparedByItsNotMetValue(): void
    {
        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => self::rulesServing(
                'available',
                [self::isOneOf(self::NEW_CHECKOUT_ID, 'unavailable')],
            ),
            self::NEW_CHECKOUT_ID => self::rulesServing('true', [self::isOneOf(self::PRICING_ID, 'pro')]),
            self::PRICING_ID => self::rulesServing('basic'),
        ]);

        self::assertSame('available', $servedValue->value);
    }

    public function testARolloutSkippedInsideAPrerequisiteConfigIsNotASkippedRolloutOfTheDependentConfig(): void
    {
        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext(), [
            self::EXPRESS_PAY_ID => self::rulesServing('available', [self::isOneOf(self::NEW_CHECKOUT_ID, 'true')]),
            self::NEW_CHECKOUT_ID => self::rulesServing('true', rules: [self::rolloutToEveryone('false')]),
        ]);

        self::assertSame('available', $servedValue->value);
        self::assertSame(ServedBy::DefaultTargetingRule, $servedValue->servedBy);
    }

    public function testTheFiveConfigsOfAChainAreEvaluated(): void
    {
        $servedValue = $this->evaluate('config-1', new EvaluationContext('ana'), self::chainOfConfigs(5));

        self::assertSame('on', $servedValue->value);
        self::assertSame(['config-2', 'config-3', 'config-4', 'config-5'], $this->configIdsLookedUp);
    }

    public function testAChainOfSixConfigsServesTheNotMetValueWithoutEvaluatingTheSixth(): void
    {
        $servedValue = $this->evaluate('config-1', new EvaluationContext('ana'), self::chainOfConfigs(6));

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
        self::assertSame(['config-2', 'config-3', 'config-4', 'config-5'], $this->configIdsLookedUp);
    }

    public function testTheSecondConfigOfAChainOfSixIsTheFirstOfAChainOfFive(): void
    {
        $servedValue = $this->evaluate('config-2', new EvaluationContext('ana'), self::chainOfConfigs(6));

        self::assertSame('on', $servedValue->value);
    }

    public function testAConfigThatIsItsOwnPrerequisiteServesItsNotMetValue(): void
    {
        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => self::rulesServing('available', [self::isOneOf(self::EXPRESS_PAY_ID, 'available')]),
        ]);

        self::assertSame(ServedBy::UnmetPrerequisite, $servedValue->servedBy);
    }

    private function isMet(Prerequisite $prerequisiteOnPricing, string $valuePricingServes): bool
    {
        $servedValue = $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => self::rulesServing('available', [$prerequisiteOnPricing]),
            self::PRICING_ID => self::rulesServing($valuePricingServes),
        ]);

        return $servedValue->servedBy !== ServedBy::UnmetPrerequisite;
    }

    private function servedWithPrerequisitesOnNewCheckoutAndPricing(string $newCheckout, string $pricing): ServedValue
    {
        return $this->evaluate(self::EXPRESS_PAY_ID, new EvaluationContext('ana'), [
            self::EXPRESS_PAY_ID => self::rulesServing('available', [
                self::isOneOf(self::NEW_CHECKOUT_ID, 'true'),
                self::isOneOf(self::PRICING_ID, 'pro'),
            ]),
            self::NEW_CHECKOUT_ID => self::rulesServing($newCheckout),
            self::PRICING_ID => self::rulesServing($pricing),
        ]);
    }

    /**
     * @param array<string, TargetingRules> $prerequisiteConfigs
     * @param array<string, Segment> $segments
     */
    private function expressPayServedTo(
        EvaluationContext $context,
        array $prerequisiteConfigs,
        array $segments = [],
    ): ServedValue {
        $expressPay = new TargetingRules(
            defaultTargetingRuleValue: 'false',
            defaultTargetingRuleValueId: 'value-express-pay-off',
            defaultTargetingRuleVariationId: null,
            rules: [
                new Rule(
                    'team',
                    0,
                    'conditional',
                    'value',
                    'true',
                    'value-express-pay-on',
                    conditions: [new AttributeCondition('traits', '/plan', 'equals', 'text', ['team'])],
                ),
            ],
            prerequisites: [self::isOneOf(self::NEW_CHECKOUT_ID, 'true')],
            notMetValue: 'unavailable',
            notMetValueId: 'value-express-pay-not-met',
            notMetVariationId: 'variation-express-pay-not-met',
        );

        return $this->evaluate(
            self::EXPRESS_PAY_ID,
            $context,
            [self::EXPRESS_PAY_ID => $expressPay, ...$prerequisiteConfigs],
            $segments,
        );
    }

    /**
     * @param array<string, TargetingRules> $targetingRulesByConfigId
     * @param array<string, Segment> $segments
     */
    private function evaluate(
        string $configId,
        EvaluationContext $context,
        array $targetingRulesByConfigId,
        array $segments = [],
    ): ServedValue {
        return (new ConfigEvaluator())->evaluate(
            $configId,
            $targetingRulesByConfigId[$configId],
            $context,
            $segments,
            function (string $prerequisiteConfigId) use ($targetingRulesByConfigId): ?TargetingRules {
                $this->configIdsLookedUp[] = $prerequisiteConfigId;

                return $targetingRulesByConfigId[$prerequisiteConfigId] ?? null;
            },
        );
    }

    /**
     * @param list<Prerequisite> $prerequisites
     * @param list<Rule> $rules
     */
    private static function rulesServing(
        string $defaultTargetingRuleValue,
        array $prerequisites = [],
        array $rules = [],
    ): TargetingRules {
        return new TargetingRules(
            defaultTargetingRuleValue: $defaultTargetingRuleValue,
            defaultTargetingRuleValueId: null,
            defaultTargetingRuleVariationId: null,
            rules: $rules,
            prerequisites: $prerequisites,
            notMetValue: 'unavailable',
        );
    }

    /**
     * @return array<string, TargetingRules>
     */
    private static function chainOfConfigs(int $length): array
    {
        $targetingRulesByConfigId = ["config-{$length}" => self::rulesServing('on')];
        for ($position = $length - 1; $position >= 1; $position--) {
            $nextPosition = $position + 1;
            $targetingRulesByConfigId["config-{$position}"] = self::rulesServing(
                'on',
                [self::isOneOf("config-{$nextPosition}", 'on')],
            );
        }

        return $targetingRulesByConfigId;
    }

    private static function betaTesters(): Segment
    {
        return new Segment([[new AttributeCondition('traits', '/beta', 'equals', 'text', ['true'])]]);
    }

    private static function rulesServingTrueToBetaTesters(): TargetingRules
    {
        return self::rulesServing('false', rules: [
            new Rule(
                'beta',
                0,
                'conditional',
                'value',
                'true',
                conditions: [new SegmentCondition('in', 'segment-beta')],
            ),
        ]);
    }

    private static function isOneOf(string $configId, string $targetValue): Prerequisite
    {
        return new Prerequisite($configId, 'is one of', [$targetValue]);
    }

    private static function rolloutToEveryone(string $value): Rule
    {
        return new Rule(
            'rollout',
            0,
            'percentage',
            'percentage',
            shares: [new Share("share-{$value}", 100.0, $value)],
        );
    }

    private static function rolloutToHalfOfTheContexts(string $value): Rule
    {
        return new Rule('rollout', 0, 'percentage', 'percentage', shares: [new Share("share-{$value}", 50.0, $value)]);
    }
}
