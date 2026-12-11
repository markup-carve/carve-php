<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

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
}
