<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use PHPUnit\Framework\TestCase;

final class PlainTextWrittenCall6692Test extends TestCase
{
    public function testSmartModeBelongsToEachCall(): void
    {
        $punctuation = Node::of(NodeType::SmartPunctuation);
        $punctuation->f = ['source' => '--', 'glyph' => '–'];

        self::assertSame('–', PlainText::written([$punctuation], true));
        self::assertSame('--', PlainText::written([$punctuation], false));
        self::assertSame('–', PlainText::written([$punctuation], true));
    }

    public function testQuoteGlyphsBelongToEachCall(): void
    {
        $quote = Node::of(NodeType::SmartPunctuation);
        $quote->f = ['kind' => 'left_double_quote', 'source' => '"', 'glyph' => '“'];
        $french = ['«', '»', '‹', '›', '’'];

        self::assertSame('«', PlainText::of([$quote], quotes: $french));
        self::assertSame('“', PlainText::of([$quote]));
        self::assertSame('«', PlainText::written([$quote], true, $french));
    }
}
