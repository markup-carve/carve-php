<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Test\Support\Opts;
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
        self::assertSame(Carve::render(Opts::doc($withPositions)), Carve::render(Opts::doc($withoutPositions)));
        self::assertSame(Carve::write(Opts::doc($withPositions)), Carve::write(Opts::doc($withoutPositions)));
        self::assertSame($json, Carve::encodeTree(Carve::parseWithDiagnostics($source, positions: false)->tree));
        self::assertSame($json, Carve::encodeTree(Carve::parseWithLayout($source, positions: false)->tree));
    }

    public function testTypedOptionsReachTheThreeParseCalls(): void
    {
        $source = "= Mixed Case\n\nSee [this](#mixed-case).\n";
        $typed = new Options(headingIds: HeadingIds::Lower);
        $legacy = ['headingIds' => 'lower'];

        self::assertSame(
            Carve::encodeTree(Carve::parse($source, Opts::of($legacy))),
            Carve::encodeTree(Carve::parse($source, Opts::of($typed))),
        );
        self::assertSame(
            Carve::encodeTree(Carve::parseWithDiagnostics($source, Opts::of($legacy))->tree),
            Carve::encodeTree(Carve::parseWithDiagnostics($source, Opts::of($typed))->tree),
        );
        self::assertSame(
            Carve::encodeTree(Carve::parseWithLayout($source, Opts::of($legacy))->tree),
            Carve::encodeTree(Carve::parseWithLayout($source, Opts::of($typed))->tree),
        );
    }

    public function testParseRefusesASelectedRenderOptionEvenAtItsDefault(): void
    {
        try {
            Carve::parse('Text.', new Options(profile: RenderProfile::Full));
            self::fail('a render option must be refused by parse');
        } catch (CarveOptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }
}
