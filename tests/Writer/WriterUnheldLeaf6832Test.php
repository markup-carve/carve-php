<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterUnheldLeaf6832Test extends TestCase
{
    public function testHeadingEscapesUnheldCodeCloser(): void
    {
        $source = "intro\n\n= _[\\`a]()_ a`\n";
        $expected = "intro\n\n= _[\\`a]()_ a\\`\n";

        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }

    public function testOtherLeafContainersEscapeTheSameCloser(): void
    {
        $containers = [
            "== {}\n",
            "> = {}\n",
            "- = {}\n",
            ":: {}\n: d\n",
            "|= {} |= x |\n| y | z |\n",
        ];
        foreach ($containers as $container) {
            $source = str_replace('{}', '_[\\`a]()_ a`', $container);
            $expected = str_replace('{}', '_[\\`a]()_ a\\`', $container);
            self::assertSame($expected, Carve::format($source), $container);
        }
    }

    public function testOtherLiteralMarksAroundTheLink(): void
    {
        foreach (['~', '=', '/', ',', '?', '@'] as $mark) {
            $source = '= ' . $mark . '[\\`a]()' . $mark . " a`\n";
            $expected = '= ' . $mark . '[\\`a]()' . $mark . " a\\`\n";
            self::assertSame($expected, Carve::format($source), $mark);
        }
    }

    public function testSlashWrapperKeepsLinkUrlEscapes(): void
    {
        $source = "= \\/[\\`a](https:\\/\\/x)\\/ a`\n";
        $expected = "= \\/[\\`a](https:\\/\\/x)/ a\\`\n";

        self::assertSame($expected, Carve::format($source));
    }

    public function testOrdinaryCodeSpanBesideLinkKeepsOrderedMarker(): void
    {
        $source = "1. `x` [a](u)\n";

        self::assertSame($source, Carve::format($source));
        self::assertSame("1. x\n\nLiteral ` and [a](u).\n", Carve::format("1. x\n\nLiteral \\` and [a](u).\n"));
    }

    public function testUnrelatedOrderedMarkerKeepsItsLayout(): void
    {
        $source = "1. x\n\n[k\\[]: /u\n\nUse [k\\[] and [a](u).\n\n= _[\\`a]()_ a`\n";
        $expected = "1. x\n\n[k\\[]: /u\n\nUse [k\\[] and [a](u).\n\n= _[\\`a]()_ a\\`\n";

        self::assertSame($expected, Carve::format($source));
    }

    public function testLintControlKeepsItsFollowingBlankLine(): void
    {
        $source = "%% carve-lint-disable-next-line\n\n== H [a]()\n\n= _[\\`a]()_ a`\n";
        $expected = "%% carve-lint-disable-next-line\n\n== H [a]()\n\n= _[\\`a]()_ a\\`\n";

        self::assertSame($expected, Carve::format($source));
    }

    public function testOtherCodeSpanKeepsItsAuthoredFallback(): void
    {
        $source = "``a[\\`a]()a`\n\n= _[\\`a]()_ a`\n";
        $expected = "``a[\\`a]()a`\n\n= _[\\`a]()_ a\\`\n";
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([], $written->diagnostics);
        self::assertSame($expected, $written->source);
    }

    public function testLinkLabelCodeSpanDoesNotTriggerLiteralTickRepair(): void
    {
        $source = "= _[``a`b``](x\\`y)_ a`\n";

        self::assertSame($source, Carve::format($source));
    }

    public function testHeaderCellDoesNotDiscardOtherBlocksLayout(): void
    {
        $source = "``a[\\`a]()a`\n\n|= _[\\`a]()_ a` |= x |\n| y | z |\n";
        $expected = "``a[\\`a]()a`\n\n|= _[\\`a]()_ a\\` |= x |\n| y | z |\n";
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([], $written->diagnostics);
        self::assertSame($expected, $written->source);
    }

    public function testLongAuthoredFallbackKeepsTheCorrectedHeading(): void
    {
        $source = str_repeat("[a *[a][]*[x]: /u\n", 122) . "\n= _[\\`a]()_ a`\n";
        $expected = str_replace("_ a`\n", "_ a\\`\n", $source);
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([], $written->diagnostics);
        self::assertSame($expected, $written->source);
    }
}
