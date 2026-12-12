<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

use ConfigDirector\Context;
use ConfigDirector\Internal\Evaluation\EvaluationContext;

final readonly class ReportedContext
{
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private const int IDENTIFIER_MAXIMUM_CHARACTERS = 256;

    private const int NAME_MAXIMUM_CHARACTERS = 256;

    private const int TRAITS_MAXIMUM_JSON_BYTES = 65_536;

    private function __construct(
        public string $kind,
        public string $identifier,
        private Context $context,
    ) {}

    public static function of(?Context $context): ?self
    {
        $isIdentified = $context !== null && $context->id !== null && $context->id !== '' && !$context->anonymous;

        return $isIdentified
            ? new self($context->kind ?? EvaluationContext::USER_CONTEXT_KIND, $context->id, $context)
            : null;
    }

    public function kindAndIdentifier(): string
    {
        return "{$this->kind}:{$this->identifier}";
    }

    public function capturedContextJson(): ?string
    {
        $capturedContext = ['id' => $this->identifier, 'kind' => $this->kind];
        if ($this->context->name !== null) {
            $capturedContext['name'] = $this->context->name;
        }
        if ($this->context->traits !== []) {
            $capturedContext['traits'] = $this->context->traits;
        }
        $capturedContext['anonymous'] = false;

        $json = json_encode($capturedContext, self::JSON_FLAGS);

        return $json === false ? null : $json;
    }

    public function firstSizeLimitPassed(): ?ContextSizeLimitReason
    {
        return match (true) {
            self::hasMoreCharactersThan(self::IDENTIFIER_MAXIMUM_CHARACTERS, $this->identifier)
                => ContextSizeLimitReason::IdentifierTooLong,
            $this->context->name !== null
                && self::hasMoreCharactersThan(self::NAME_MAXIMUM_CHARACTERS, $this->context->name)
                => ContextSizeLimitReason::NameTooLong,
            self::hasMoreJsonBytesThan(self::TRAITS_MAXIMUM_JSON_BYTES, $this->context->traits)
                => ContextSizeLimitReason::TraitsTooLarge,
            default => null,
        };
    }

    private static function hasMoreCharactersThan(int $maximumCharacters, string $text): bool
    {
        $atMostTheMaximumCharacters = '/^.{0,' . $maximumCharacters . '}\z/su';

        return match (preg_match($atMostTheMaximumCharacters, $text)) {
            1 => false,
            0 => true,
            false => preg_match($atMostTheMaximumCharacters, self::textAsReported($text)) !== 1,
        };
    }

    private static function textAsReported(string $text): string
    {
        $reportedText = json_decode((string) json_encode($text, self::JSON_FLAGS));

        return is_string($reportedText) ? $reportedText : '';
    }

    /**
     * @param array<string, mixed> $traits
     */
    private static function hasMoreJsonBytesThan(int $maximumBytes, array $traits): bool
    {
        $json = json_encode($traits, self::JSON_FLAGS);

        return $json !== false && strlen($json) > $maximumBytes;
    }
}
