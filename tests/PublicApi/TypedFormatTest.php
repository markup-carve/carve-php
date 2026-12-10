<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class TypedFormatTest extends TestCase
{
    public function testTypedOptionsKeepBothFormatterResults(): void
    {
        $source = "|= Name |= Value |\n| a | bb |\n";
        $legacy = ['alignTables' => true];
        $typed = new Options(alignTables: true);

        self::assertSame(Carve::format($source, Opts::of($legacy)), Carve::format($source, Opts::of($typed)));
        self::assertEquals(
            Carve::formatWithDiagnostics($source, Opts::of($legacy)),
            Carve::formatWithDiagnostics($source, Opts::of($typed)),
        );
    }

    public function testFormatRefusesAnExplicitRenderOption(): void
    {
        try {
            Carve::format('Text.', new Options(profile: RenderProfile::Full));
            self::fail('a render option must be refused by format');
        } catch (CarveOptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }
}
