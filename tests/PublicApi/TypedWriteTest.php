<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class TypedWriteTest extends TestCase
{
    public function testTypedOptionsKeepBothWriterResults(): void
    {
        $tree = Carve::parse("|= Name |= Value |\n| a | bb |\n");
        $legacy = ['alignTables' => true];
        $typed = new Options(alignTables: true);

        self::assertSame(Carve::write($tree, null, $legacy), Carve::write($tree, null, $typed));
        self::assertEquals(
            Carve::writeWithDiagnostics($tree, null, $legacy),
            Carve::writeWithDiagnostics($tree, null, $typed),
        );
    }

    public function testWriteRefusesAnExplicitRenderOption(): void
    {
        $tree = Carve::parse('Text.');
        try {
            Carve::write($tree, null, new Options(profile: RenderProfile::Full));
            self::fail('a render option must be refused by write');
        } catch (OptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }
}
