<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve#7135, carve#7067: a link or image that falls back to a span keeps its title (C2-M-051).
 * Port of carve-js import/test/html-denied-title-5845.test.ts.
 */
final class FallbackSpanAttributes7135Test extends TestCase
{
    public function testDeniedLinkKeepsTitle(): void
    {
        $result = Carve::importDocument('<p><a href="javascript:x" title="tip">t</a></p>');
        self::assertSame("[t]{title=tip}\n", $result->source);
        self::assertSame(['import-destination-denied'], $result->codes());
        self::assertSame('<p><span title="tip">t</span></p>', Carve::render($result->source));
    }

    public function testTitleKeepsItsPlaceAmongAttributes(): void
    {
        $result = Carve::importDocument('<p><a class="c" href="javascript:x" title="tip" data-x="z">t</a></p>');
        self::assertSame("[t]{.c title=tip data-x=z}\n", $result->source);
    }

    public function testLinkWithoutHrefKeepsTitle(): void
    {
        $result = Carve::importDocument('<p><a title="tip">t</a></p>');
        self::assertSame("[t]{title=tip}\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testDeniedImageKeepsTitleAndAllowedLongdesc(): void
    {
        self::assertSame("[a]{title=tip}\n", Carve::importDocument('<p><img src="javascript:x" alt="a" title="tip"></p>')->source);
        $long = Carve::importDocument('<p><img src="javascript:x" alt="a" longdesc="https://e.com/d"></p>');
        self::assertSame("[a]{longdesc=https://e.com/d}\n", $long->source);
    }

    public function testSpanKeepsLanguage(): void
    {
        $link = Carve::importDocument('<p><a href="javascript:x" lang="de" title="tip">t</a></p>');
        self::assertSame("[t]{:de title=tip}\n", $link->source);
        self::assertSame("[a]{:de}\n", Carve::importDocument('<p><img src="javascript:x" alt="a" lang="de"></p>')->source);
    }

    public function testAllowedLinkStillWritesTooltip(): void
    {
        $result = Carve::importDocument('<p><a href="https://e.com/" title="tip">t</a></p>');
        self::assertSame("[t](https://e.com/ \"tip\")\n", $result->source);
    }
}
