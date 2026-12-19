<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterTables;
use MarkupCarve\Carve\Writer\Check\Compare;
use PHPUnit\Framework\TestCase;
use WriterSyntaxGenerator;

final class WriterSyntaxTest extends TestCase
{
    public function testGeneratedDelimiters(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/WriterSyntaxGenerator.php';
        $syntax = new WriterSyntaxGenerator($root . '/spec/data');
        self::assertSame($syntax->delimiters(), file_get_contents($root . '/src/Generated/WriterDelimiters.php'));
        self::assertSame(Tables::BARE_DELIMITERS, array_flip(Marks::BARE));
        self::assertSame(WriterTables::BRACED_NODES, Tables::BRACED_MARKS);
        foreach (Tables::BRACED_MARKS as $mark => $node) {
            self::assertSame($mark, Compare::CLOSING_MARKS[$node]);
            self::assertSame($mark, Marks::MARKS[Marks::MARK_INDEX[ord($mark)]]);
        }
        foreach (Tables::BARE_DELIMITERS as $mark => $node) {
            self::assertArrayHasKey(ord($mark), Marks::BARE_CODES);
            self::assertArrayNotHasKey($node, Marks::BRACED_ONLY);
        }
        self::assertSame(range(strlen(Marks::MARKS), Marks::CLASS_COUNT - 1), array_values(Marks::BARE_CLASS));
    }

    public function testFlankingAtContentEdgesAndUnicodeNeighbors(): void
    {
        foreach ([-1, 9, 10, 32, 0xA0] as $space) {
            foreach ([0x41, 0x39, 0x00E9, 0x4E2D] as $word) {
                self::assertTrue(Marks::canOpen($space, $word));
                self::assertFalse(Marks::canClose($space, $word));
                self::assertFalse(Marks::canOpen($word, $space));
                self::assertTrue(Marks::canClose($word, $space));
            }
        }
        self::assertTrue(Marks::canOpen(40, 41));
        self::assertTrue(Marks::canClose(40, 41));
    }
}
