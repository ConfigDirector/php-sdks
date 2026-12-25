<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Evaluation;

final readonly class TargetingRules
{
    /**
     * @param list<Rule> $rules
     * @param list<Prerequisite> $prerequisites
     */
    public function __construct(
        public string $defaultTargetingRuleValue,
        public ?string $defaultTargetingRuleValueId,
        public ?string $defaultTargetingRuleVariationId,
        public array $rules,
        public array $prerequisites = [],
        public string $notMetValue = '',
        public ?string $notMetValueId = null,
        public ?string $notMetVariationId = null,
    ) {}
}
