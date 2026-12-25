<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Evaluation;

final readonly class Prerequisite
{
    /**
     * @param list<string> $targetValues
     */
    public function __construct(
        public string $configId,
        private string $operator,
        private array $targetValues,
    ) {}

    public function isMetByTheServedValue(string $servedValue): bool
    {
        return match (strtolower($this->operator)) {
            'is one of' => in_array($servedValue, $this->targetValues, true),
            'is not one of' => !in_array($servedValue, $this->targetValues, true),
            default => false,
        };
    }
}
