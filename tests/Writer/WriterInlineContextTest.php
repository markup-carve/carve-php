<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterInlineContextTest extends TestCase
{
    public function testTrailingUnmatchedTick7569(): void
    {
        $result = Carve::formatWithDiagnostics('{,n,}\\``$`a`');
        self::assertSame([], $result->codes());
        self::assertSame("{,n,}\\``\$`a`\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testHeadingBehindItemMarker7578(): void
    {
        $result = Carve::formatWithDiagnostics("# Y\n[^x]: [^x]\n- = d");
        self::assertSame([], $result->codes());
        self::assertSame("= Y\n\n[^x]: [^x]\n  \\- \\= d\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testNestedMarkerInDescription7578(): void
    {
        $result = Carve::formatWithDiagnostics(":: t\n: d\n\n --\n- - p");
        self::assertSame([], $result->codes());
        self::assertSame(":: t\n: d\n\n  --\n  \\- \\- p\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testBraceBeforeEmphasis7582(): void
    {
        $result = Carve::formatWithDiagnostics('{,n,}{{/a/}_');
        self::assertSame([], $result->codes());
        self::assertSame("{,n,}\\{/a/_\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testPairedDoubleTick7602(): void
    {
        $result = Carve::formatWithDiagnostics('\\``x` ``');
        self::assertSame([], $result->codes());
        self::assertSame("\\``x` \\``\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testColonBeforeTaskItem7606(): void
    {
        $result = Carve::formatWithDiagnostics("- [^a]\n:\n-  [x] a");
        self::assertSame([], $result->codes());
        self::assertSame("- [^a]\n  :\n- \\[x] a\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testClosingBracesInQuote7609(): void
    {
        $result = Carve::formatWithDiagnostics('> \\{/{/a/}/a/}}{~x~}');
        self::assertSame([], $result->codes());
        self::assertSame("> \\{/{/a/}/a/}}{~x~}\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testDefinitionInItem7614(): void
    {
        $result = Carve::formatWithDiagnostics("- \\\n[a]: /u\n  \\:::");
        self::assertSame([], $result->codes());
        self::assertSame("- \\\n  [a]: \\/u\n  \\:::\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testDefinitionInQuotedItem7614(): void
    {
        $result = Carve::formatWithDiagnostics("> - --\n[]:\n- a");
        self::assertSame([], $result->codes());
        self::assertSame("> - --\n>   []:\n>   \\- a\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testOpeningBracketInAlt7622(): void
    {
        $result = Carve::formatWithDiagnostics('![[^]()');
        self::assertSame([], $result->codes());
        self::assertSame("![\\[^]()\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testCaretInsideNoteLink7625(): void
    {
        $result = Carve::formatWithDiagnostics('^[\\][^]()]');
        self::assertSame([], $result->codes());
        self::assertSame("^[\\][\\^]()]\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testBareTagInSiblingHeading7626(): void
    {
        $result = Carve::formatWithDiagnostics("= ^[]<x>[x][]\n<a--");
        self::assertSame([], $result->codes());
        self::assertSame("= ^[]\\<x>[x][]\n\n<a--\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testOpeningBracketAfterAltText7622(): void
    {
        self::assertSame("![a\\[^]()\n", Carve::format('![a[^]()'));
    }

    public function testStopAtUnmappedNoteLink7625(): void
    {
        $source = "^[\\][^][u][^]()]\n";
        self::assertSame($source, Carve::format($source));
    }

    public function testSpanCaretInNote7625(): void
    {
        $source = "^[\\][^]{.x}]\n";
        self::assertSame($source, Carve::format($source));
    }

    public function testResyncAtNoteLinkEnd7625(): void
    {
        $source = "^[\\[[^\\]](u)!*a*[^][]]\n\n[u]: u\n";
        $expected = "^[\\[[\\^\\]](u)!*a*[^][]]\n\n[u]: u\n";
        self::assertSame($expected, Carve::format($source));
    }
}
