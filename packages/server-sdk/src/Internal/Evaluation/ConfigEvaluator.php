<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Evaluation;

final class ConfigEvaluator
{
    private const int LONGEST_PREREQUISITE_CHAIN = 5;

    private const int FIRST_CHAIN_POSITION = 1;

    /**
     * @param array<string, Segment> $segments
     * @param \Closure(string $configId): ?TargetingRules $targetingRulesOfTheConfigWithId
     */
    public function evaluate(
        string $configId,
        TargetingRules $targetingRules,
        EvaluationContext $context,
        array $segments,
        \Closure $targetingRulesOfTheConfigWithId,
    ): ServedValue {
        return self::evaluateAtChainPosition(
            self::FIRST_CHAIN_POSITION,
            $configId,
            $targetingRules,
            $context,
            $segments,
            $targetingRulesOfTheConfigWithId,
        );
    }

    /**
     * @param array<string, Segment> $segments
     * @param \Closure(string $configId): ?TargetingRules $targetingRulesOfTheConfigWithId
     */
    private static function evaluateAtChainPosition(
        int $chainPosition,
        string $configId,
        TargetingRules $targetingRules,
        EvaluationContext $context,
        array $segments,
        \Closure $targetingRulesOfTheConfigWithId,
    ): ServedValue {
        foreach ($targetingRules->prerequisites as $prerequisite) {
            $prerequisiteIsMet = self::prerequisiteIsMet(
                $prerequisite,
                $chainPosition,
                $context,
                $segments,
                $targetingRulesOfTheConfigWithId,
            );
            if (!$prerequisiteIsMet) {
                return new ServedValue(
                    value: $targetingRules->notMetValue,
                    valueId: $targetingRules->notMetValueId,
                    variationId: $targetingRules->notMetVariationId,
                    rolloutShare: null,
                    servedBy: ServedBy::UnmetPrerequisite,
                );
            }
        }

        return self::valueServedByTheRules($configId, $targetingRules, $context, $segments);
    }

    /**
     * @param array<string, Segment> $segments
     * @param \Closure(string $configId): ?TargetingRules $targetingRulesOfTheConfigWithId
     */
    private static function prerequisiteIsMet(
        Prerequisite $prerequisite,
        int $dependentConfigChainPosition,
        EvaluationContext $context,
        array $segments,
        \Closure $targetingRulesOfTheConfigWithId,
    ): bool {
        if ($dependentConfigChainPosition === self::LONGEST_PREREQUISITE_CHAIN) {
            return false;
        }

        $prerequisiteTargetingRules = $targetingRulesOfTheConfigWithId($prerequisite->configId);
        if ($prerequisiteTargetingRules === null) {
            return false;
        }

        $servedValue = self::evaluateAtChainPosition(
            $dependentConfigChainPosition + 1,
            $prerequisite->configId,
            $prerequisiteTargetingRules,
            $context,
            $segments,
            $targetingRulesOfTheConfigWithId,
        );

        return $prerequisite->isMetByTheServedValue($servedValue->value);
    }

    /**
     * @param array<string, Segment> $segments
     */
    private static function valueServedByTheRules(
        string $configId,
        TargetingRules $targetingRules,
        EvaluationContext $context,
        array $segments,
    ): ServedValue {
        $aRolloutWasSkipped = false;
        foreach (self::inEvaluationOrder($targetingRules->rules) as $rule) {
            $servedValueOrFallThrough = $rule->serve($configId, $context, $segments);
            if ($servedValueOrFallThrough instanceof ServedValue) {
                return $servedValueOrFallThrough;
            }
            $aRolloutWasSkipped = match ($servedValueOrFallThrough) {
                FallThrough::RolloutSkippedNoIdentifier => true,
                FallThrough::NotMatched => $aRolloutWasSkipped,
            };
        }

        return new ServedValue(
            value: $targetingRules->defaultTargetingRuleValue,
            valueId: $targetingRules->defaultTargetingRuleValueId,
            variationId: $targetingRules->defaultTargetingRuleVariationId,
            rolloutShare: null,
            servedBy: $aRolloutWasSkipped
                ? ServedBy::DefaultTargetingRuleAfterSkippedRollout
                : ServedBy::DefaultTargetingRule,
        );
    }

    /**
     * @param list<Rule> $rules
     * @return list<Rule>
     */
    private static function inEvaluationOrder(array $rules): array
    {
        usort($rules, static fn(Rule $rule, Rule $otherRule): int
            => ($rule->order ?? PHP_INT_MAX) <=> ($otherRule->order ?? PHP_INT_MAX));

        return $rules;
    }
}
