<?php

declare(strict_types=1);

namespace ConfigDirector\Tests\Internal\Telemetry;

use ConfigDirector\Internal\Telemetry\ValueId;
use PHPUnit\Framework\TestCase;

final class ValueIdTest extends TestCase
{
    public function testTheValueIdOfHelloIsTheOneEverySdkGives(): void
    {
        self::assertSame('2jbLiz7aDmQcrA8EuwSGIV', ValueId::of('hello'));
    }

    public function testTheValueIdOfWorldIsTheOneEverySdkGives(): void
    {
        self::assertSame('510G6Y2s0lTVeSansn7khQ', ValueId::of('world'));
    }

    public function testTheValueIdOfANumberWrittenAsTextIsTheOneEverySdkGives(): void
    {
        self::assertSame('4MWzvhfJy9K7HJY1IKHSl4', ValueId::of('42'));
    }

    public function testTheValueIdOfTheEmptyTextIsTheOneEverySdkGives(): void
    {
        self::assertSame('1iyAr03mEvQQNyxDk93bYY', ValueId::of(''));
    }

    public function testAValueIdIsPaddedWithZerosToTwentyTwoCharacters(): void
    {
        self::assertSame('00HUUtJk9SMpCPnacn8dmj', ValueId::of('value-815'));
    }

    public function testTheValueIdOfTextBeyondAsciiIsTheOneOfItsUtf8Bytes(): void
    {
        self::assertSame('1NzMZvUhoL9HUqUJD0vLSP', ValueId::of('unicode ☂ café'));
    }
}
