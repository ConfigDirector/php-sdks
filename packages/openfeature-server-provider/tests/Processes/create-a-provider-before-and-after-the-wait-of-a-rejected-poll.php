<?php

declare(strict_types=1);

namespace ConfigDirector\OpenFeature\Tests\Processes {
    final class SystemClockAhead
    {
        public static int $seconds = 0;
    }
}

namespace ConfigDirector\Internal\Time {
    use ConfigDirector\OpenFeature\Tests\Processes\SystemClockAhead;

    function microtime(bool $asFloat): float
    {
        return \microtime(true) + SystemClockAhead::$seconds;
    }

    function hrtime(bool $asNumber): int
    {
        return \hrtime(true) + SystemClockAhead::$seconds * 1_000_000_000;
    }
}

namespace {
    use ConfigDirector\ConnectionOptions;
    use ConfigDirector\OpenFeature\ConfigDirectorProvider;
    use ConfigDirector\OpenFeature\Tests\Processes\SystemClockAhead;
    use ConfigDirector\OpenFeature\Tests\Support\ErrorOfTheEvaluation;
    use OpenFeature\isolated\OpenFeatureAPIFactory;
    use Psr\Log\NullLogger;

    if (!isset($argv)) {
        throw new RuntimeException('This script takes its arguments from the command line.');
    }
    [, $autoloadFile, $serverUrl, $storagePath, $secondsTheClockMovesAhead] = $argv;

    require $autoloadFile;

    $resolutionOfANewProvider = static function () use ($serverUrl, $storagePath): string {
        $api = OpenFeatureAPIFactory::createAPI();
        $api->setProvider(new ConfigDirectorProvider(
            serverSdkKey: 'server-sdk-key',
            connection: new ConnectionOptions(url: $serverUrl, storagePath: $storagePath),
            logger: new NullLogger(),
        ));
        $details = $api->getClient(null, null)->getBooleanDetails('new-checkout', false);

        return (ErrorOfTheEvaluation::codeIn($details) ?? 'no-error') . ' ' . var_export($details->getValue(), true);
    };

    echo $resolutionOfANewProvider(), "\n";
    SystemClockAhead::$seconds = (int) $secondsTheClockMovesAhead;
    echo $resolutionOfANewProvider(), "\n";
}
