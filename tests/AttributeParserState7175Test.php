<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * carve-php#7175: a read reports an empty block and a block cut short by the end of the input through its arguments
 * and its result, not through static state.
 */
final class AttributeParserState7175Test extends TestCase
{
    public function testTheParserHoldsNoStaticState(): void
    {
        self::assertSame([], (new ReflectionClass(AttributeParser::class))->getStaticProperties());
    }

    public function testAnEmptyBlockFailsOnlyWhenItIsNotAllowed(): void
    {
        self::assertSame(4, AttributeParser::read('{  }', 0, 4, new Attrs()));
        self::assertSame(AttributeParser::FAILED, AttributeParser::read('{  }', 0, 4, new Attrs(), false));
        self::assertSame(4, AttributeParser::read('{.a}', 0, 4, new Attrs(), false));
    }

    public function testARunReportsThatItsFirstBlockRanOut(): void
    {
        self::assertSame(AttributeParser::RAN_OUT, AttributeParser::readRun('{.a', 0, 3, new Attrs()));
        self::assertSame(AttributeParser::FAILED, AttributeParser::readRun('{*}', 0, 3, new Attrs()));
        self::assertSame(4, AttributeParser::readRun('{.a}{.b', 0, 7, new Attrs()));
    }

    public function testAQuotedValueTheInputEndsInsideRanOut(): void
    {
        $value = '';

        self::assertSame(AttributeParser::RAN_OUT, AttributeParser::quoted('"a b', 0, 4, $value));
        self::assertSame(5, AttributeParser::quoted('"a b"', 0, 5, $value));
        self::assertSame('a b', $value);
    }

    public function testAReadAfterAnEmptyBlockDoesNotSeeItsResult(): void
    {
        AttributeParser::read('{}', 0, 2, new Attrs());

        self::assertSame(AttributeParser::FAILED, AttributeParser::read('{*}', 0, 3, new Attrs()));
        self::assertSame(5, AttributeParser::read('{.a }', 0, 5, new Attrs(), false));
    }
}
