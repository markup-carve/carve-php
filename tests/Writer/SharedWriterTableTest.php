<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Generated\WriterTables;
use PHPUnit\Framework\TestCase;

/**
 * The generated writer choices follow the parser rows of the pinned specification.
 */
final class SharedWriterTableTest extends TestCase
{
    public function testOpenerPlacementsAndRepairOrderComeFromThePinnedTable(): void
    {
        $path = dirname(__DIR__, 2) . '/spec/conformance/writer-escape-tables.json';
        $table = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($table);
        self::assertIsArray($table['opener_kinds']);
        $kinds = [];
        foreach ($table['opener_kinds'] as $kind) {
            self::assertIsArray($kind);
            self::assertIsString($kind['name']);
            self::assertIsArray($kind['predicates']);
            $kinds[$kind['name']] = $kind['predicates'];
        }

        self::assertSame($kinds, WriterTables::OPENER_KINDS);
        self::assertSame($table['repairs'], WriterTables::REPAIR_CASES);
        self::assertSame($table['repair_fallback'], WriterTables::REPAIR_FALLBACK);
        self::assertSame(range(1, count(WriterTables::REPAIR_CASES)), array_column(WriterTables::REPAIR_CASES, 'rank'));
        self::assertSame(').', WriterTables::ORDERED_DELIMITERS);
    }
}
