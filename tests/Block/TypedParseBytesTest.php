<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-218 on the typed parse: U+0000 and ill-formed UTF-8 no longer send a source to the engine parse.
 */
final class TypedParseBytesTest extends TestCase
{
    public function testTypedParseTakesNulAndIllFormedUtf8(): void
    {
        $parse = new TypedParse((new OptionsConverter(Options::defaults()))->toInternalFor(['parse', 'resolve']));

        self::assertTrue($parse->takes());
    }

    public function testRepairedTextKeepsSourceOffsets(): void
    {
        $doc = Carve::parse("a\0b \xC3 c\n");
        $paragraph = $doc->children[0];

        self::assertInstanceOf(Paragraph::class, $paragraph);
        $text = $paragraph->children[0];
        self::assertInstanceOf(Text::class, $text);
        self::assertSame("a\u{FFFD}b \u{FFFD} c", $text->value);
        self::assertSame(7, $text->pos?->endOffset);
    }

    public function testShortcutReferenceWithAnIllFormedKeyResolves(): void
    {
        $paragraph = Carve::parse("[r\xFFf] x\n\n[r\xFFf]: /u\n")->children[0];

        self::assertInstanceOf(Paragraph::class, $paragraph);
        $link = $paragraph->children[0];
        self::assertInstanceOf(Link::class, $link);
        self::assertSame('/u', $link->href);
        self::assertSame("r\u{FFFD}f", $link->key);
    }

    public function testShortcutReferenceWithANulKeyStaysText(): void
    {
        // The definition's key reads U+FFFD, the use still holds the NUL when the inline pass looks it up.
        $paragraph = Carve::parse("[\0]: /u\n\nS [\0].\n")->children[1];

        self::assertInstanceOf(Paragraph::class, $paragraph);
        self::assertCount(1, $paragraph->children);
        $text = $paragraph->children[0];
        self::assertInstanceOf(Text::class, $text);
        self::assertSame("S [\u{FFFD}].", $text->value);
    }
}
