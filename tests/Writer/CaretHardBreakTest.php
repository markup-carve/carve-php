<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CaretHardBreakTest extends TestCase
{
    public function testHardBreakCountsAsContentAfterTextCaret(): void
    {
        foreach (['', "\n", "\nb\n"] as $tail) {
            $expected = '\\^ \\' . ($tail === '' ? "\n" : $tail);
            self::assertSame($expected, Carve::format('^ \\' . $tail));
            self::assertSame($expected, Carve::format($expected));
        }
    }

    public function testAttachedCaptionContinuationKeepsItsCaret(): void
    {
        $source = "![x](u)\n^ abc\n  ^ \\\n";
        self::assertSame($source, Carve::format($source));
    }

    public function testBreakBlocksKeepTheEscapeOnEveryPass(): void
    {
        foreach (['|', '\\'] as $marker) {
            foreach (['', "b\n"] as $line) {
                $source = "::: $marker\n^ \\\n" . $line . ":::\n\nabc\n";
                $expected = str_replace('^ ', '\\^ ', $source);
                self::assertSame($expected, Carve::format($source));
                self::assertSame($expected, Carve::format($expected));
            }
        }
    }

    public function testHeadingContinuationInHardBreakDiv(): void
    {
        $expected = "::: \\\n= a\n  \\^ \\\n:::\n";
        self::assertSame($expected, Carve::format("::: \\\n= a\n  ^ \\\n:::\n"));
        self::assertSame($expected, Carve::format($expected));
    }

    public function testLiteralBackslashBeforeCaptionBreakIsContent(): void
    {
        $source = "::: \\\n![x](u)\n^ text\n  ^ \\\\\n  b\n:::\n\nabc\n";
        $expected = str_replace('  ^ ', '  \\^ ', $source);
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }

    public function testSuppliedTextRunsAroundBreaks(): void
    {
        $cases = [
            [[new Text('^'), new Text(' '), new HardBreak(), new Text('b')], "\\^ \\\nb"],
            [[new Text('^ '), new HardBreak(), new Text(' '), new Text('')], '\\^ \\'],
            [[new Text('^ '), new HardBreak(), new Text(' '), new Text(' ')], '\\^ \\'],
            [[new Text('^ '), new HardBreak(), new Text(''), new Text('b')], "\\^ \\\nb"],
            [[new Text('x '), new HardBreak(), new Text(' ')], 'x \\'],
        ];
        foreach ($cases as [$children, $body]) {
            $attrs = new Attributes(classes: ['hardbreaks']);
            $tree = new Document([new Div([new Paragraph($children)], attrs: $attrs)]);
            $source = Carve::write($tree);
            self::assertSame("::: \\\n" . $body . "\n:::\n", $source);
            self::assertSame($source, Carve::format($source));
        }
    }

    public function testLineBlockSkipsLeadingEmptyText(): void
    {
        $line = new Line([new Text(''), new Text('^ '), new HardBreak()]);
        $source = Carve::write(new Document([new LineBlock([$line])]));
        self::assertSame("::: |\n\\^ \\\n:::\n", $source);
        self::assertSame($source, Carve::format($source));
    }

    public function testHeadingLabelKeepsItsKeyWithoutRollingBackOtherEscapes(): void
    {
        $source = "::: \\\n= [a\n  ^ x][]\n\n^ hello\n:::\n";
        $expected = str_replace('^ hello', '\\^ hello', $source);
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }
}
