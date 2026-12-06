<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class PositionsOffTest extends TestCase
{
    public function testTheThreeParseCallsCanReturnTheSameTreeWithoutPositions(): void
    {
        $source = "= Heading\n\nText *here*.\n";
        $withPositions = Carve::parse($source);
        $withoutPositions = Carve::parse($source, positions: false);
        $json = Carve::encodeTree($withoutPositions);

        self::assertStringContainsString('"pos":', Carve::encodeTree($withPositions));
        self::assertStringNotContainsString('"pos":', $json);
        self::assertSame(Carve::render($withPositions), Carve::render($withoutPositions));
        self::assertSame(Carve::write($withPositions), Carve::write($withoutPositions));
        self::assertSame($json, Carve::encodeTree(Carve::parseWithDiagnostics($source, positions: false)->tree));
        self::assertSame($json, Carve::encodeTree(Carve::parseWithLayout($source, positions: false)->tree));
    }

    public function testTypedOptionsReachTheThreeParseCalls(): void
    {
        $source = "= Mixed Case\n\nSee [this](#mixed-case).\n";
        $typed = new Options(headingIds: HeadingIds::Lower);
        $legacy = ['headingIds' => 'lower'];

        self::assertSame(Carve::encodeTree(Carve::parse($source, $legacy)), Carve::encodeTree(Carve::parse($source, $typed)));
        self::assertSame(
            Carve::encodeTree(Carve::parseWithDiagnostics($source, $legacy)->tree),
            Carve::encodeTree(Carve::parseWithDiagnostics($source, $typed)->tree),
        );
        self::assertSame(
            Carve::encodeTree(Carve::parseWithLayout($source, $legacy)->tree),
            Carve::encodeTree(Carve::parseWithLayout($source, $typed)->tree),
        );
    }

    public function testParseRefusesASelectedRenderOptionEvenAtItsDefault(): void
    {
        try {
            Carve::parse('Text.', new Options(profile: RenderProfile::Full));
            self::fail('a render option must be refused by parse');
        } catch (OptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }
}
