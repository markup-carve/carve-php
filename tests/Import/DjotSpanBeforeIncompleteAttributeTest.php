<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// carve-php#6270: djot.js 00eb258 keeps brackets as text before an attribute block that does not complete
// (carve-js import/test/djot-upstream.test.ts and djot-table-span-5835.test.ts).
final class DjotSpanBeforeIncompleteAttributeTest extends TestCase
{
    public function testBracketsStayTextBeforeAnInvalidOrUnclosedAttribute(): void
    {
        $this->assertSame("[not a span]{\\#a<b}\n", self::fromDjot("[not a span]{#a<b}\n"));
        $this->assertSame("[*not* a span]{\\#a<b}\n", self::fromDjot("[*not* a span]{#a<b}\n"));
        $this->assertSame("[not a span]{\\#a\n", self::fromDjot("[not a span]{#a\n"));
        $this->assertSame("[a]{.c\n", self::fromDjot("[a]{.c\n"));
        $this->assertSame("[*x*]{???}\n", self::fromDjot("[*x*]{???}\n"));
    }

    public function testCompleteAttributeOrBraceDelimiterStillMakesASpan(): void
    {
        $this->assertSame("[a]{.c}\n", self::fromDjot("[a]{.c}\n"));
        $this->assertSame("[r]{}{=x}\n", self::fromDjot("[r]{=x}\n"));
        $this->assertSame("[a]{}/b/\n", self::fromDjot("[a]{_b_}\n"));
    }

    public function testTableCellThatCutsTheAttributeKeepsBracketsText(): void
    {
        $source = self::fromDjot("| [x]{title=\"a|b\"} |\n");
        $this->assertSame("| [x]{title=“a | b” |\n", $source);
        $this->assertStringContainsString('<tr><td>[x]{title=“a</td><td>b”</td></tr>', Carve::render($source));
        $escaped = self::fromDjot("| [x]{title=\"a\\|b\"} |\n");
        $this->assertStringContainsString('<tr><td><span title="a|b">x</span></td></tr>', Carve::render(Opts::doc($escaped)));
    }

    private static function fromDjot(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;
    }
}
