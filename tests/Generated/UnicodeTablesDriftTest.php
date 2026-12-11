<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use PHPUnit\Framework\TestCase;
use TableGenerator;

final class UnicodeTablesDriftTest extends TestCase
{
    public function testGeneratedUnicodeTablesMatchSpecData(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/TableGenerator.php';
        self::assertSame(
            TableGenerator::generateUnicode($root . '/spec/data'),
            (string)file_get_contents($root . '/src/Generated/UnicodeTables.php'),
        );
    }

    public function testExistingTableConstantsRemainAvailable(): void
    {
        foreach (['WORD', 'NUMBER', 'MARK', 'FORMAT'] as $category) {
            $name = 'UNICODE_' . $category . '_RANGES';
            self::assertSame(constant(UnicodeTables::class . '::' . $name), constant(Tables::class . '::' . $name));
        }
    }
}
