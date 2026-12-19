<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterTables;
use PHPUnit\Framework\TestCase;
use WriterSyntaxGenerator;

final class WriterBlocksTest extends TestCase
{
    public function testWriterLineStartsMatchParserDispatch(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/WriterSyntaxGenerator.php';
        $syntax = new WriterSyntaxGenerator($root . '/spec/data');
        self::assertSame($syntax->blocks(), file_get_contents($root . '/src/Generated/WriterBlocks.php'));
        $starts = implode('', array_keys(Tables::FIRST_CHARACTER_SHAPES));
        self::assertSame(count_chars($starts, 3), count_chars(Shape::FIRST . Shape::ALNUM, 3));
        self::assertSame(Shape::FIRST, count_chars(Shape::PROBE . Shape::DOT . Atom::IMAGE . Atom::MATH, 3));
        self::assertSame(Atom::CLOSE . Shape::DEFINITION_END, Shape::DEFINITION_SUFFIX);
        self::assertSame(Shape::STAR . Atom::OPEN, Shape::ABBREVIATION);
        self::assertSame(str_repeat(Shape::PERCENT, Shape::COMMENT_MIN), Shape::COMMENT_FENCE);
        self::assertSame(str_repeat(Shape::HYPHEN, Shape::FRONT_LENGTH), Shape::FRONT);
    }

    public function testQuoteLookupsPreserveByteAndCodePointMembership(): void
    {
        self::assertSame(str_split(Atom::QUOTES), array_keys(Atom::QUOTE_MARKS));
        foreach (array_keys(Marks::ATTRIBUTE_QUOTES) as $quote) {
            self::assertArrayHasKey(ord($quote), Marks::ATTRIBUTE_QUOTE_CODES);
        }
        self::assertSame(Marks::ATTRIBUTE_SEPARATOR_CODE, ord(Marks::ATTRIBUTE_SEPARATOR));
        self::assertArrayHasKey(Shape::TITLE_CLOSE, Shape::LINK_QUOTES);
        self::assertArrayNotHasKey('', Shape::LINK_QUOTES);
        self::assertArrayNotHasKey('', Atom::QUOTE_MARKS);
    }

    public function testOrderedMarkersAndTableCellsShareReaderMarks(): void
    {
        self::assertEqualsCanonicalizing(str_split(WriterTables::ORDERED_DELIMITERS), array_keys(Shape::ORDERED));
        foreach (str_split(WriterTables::ORDERED_DELIMITERS) as $delimiter) {
            self::assertArrayHasKey(ord($delimiter), Shape::ORDERED_CODES);
        }
        self::assertSame(Tables::ROMAN_CHARS, Shape::ROMAN_UPPER);
        self::assertSame(strtolower(Tables::ROMAN_CHARS), Shape::ROMAN_LOWER);
        self::assertEquals(Tables::ALIGNMENT_MARKS, array_flip(Shape::ALIGN) + [Shape::NO_ALIGNMENT => 'none']);
        self::assertSame(Shape::PIPE_CODE, ord(Shape::PIPE));
    }
}
