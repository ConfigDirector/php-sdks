<?php

declare(strict_types=1);

namespace ConfigDirector\Internal\Telemetry;

enum ContextSizeLimitReason: string
{
    case IdentifierTooLong = 'identifier-too-long';
    case NameTooLong = 'name-too-long';
    case TraitsTooLarge = 'traits-too-large';
}
