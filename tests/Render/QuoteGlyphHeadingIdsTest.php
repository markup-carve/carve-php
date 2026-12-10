<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * A render resolves heading ids and heading keys from the plain text it writes, with the quote glyphs of a
 * `carve.smartQuotes` registration; a parse without a render keeps the default glyphs (0.2.0 output).
 */
final class QuoteGlyphHeadingIdsTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "# \"q\"\n\nSee [\"q\"][].\n";

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: \MarkupCarve\Carve\Generated\Options|null, 1: \MarkupCarve\Carve\Generated\Option\PhpRender|null}
     */
    private static function fr(array $options = []): array
    {
        return Opts::render($options + ['extensions' => [SmartQuotes::bundle('fr')]]);
    }

    private static function expected(string $glyphId): string
    {
        return "<section id=\"{$glyphId}\">\n"
            . "  <h1>«&nbsp;q&nbsp;»</h1>\n"
            . "  <p>See <a href=\"#{$glyphId}\">«&nbsp;q&nbsp;»</a>.</p>\n"
            . '</section>';
    }

    public function testSourceRenderResolvesIdsWithTheRenderGlyphs(): void
    {
        $this->assertSame(self::expected("\u{a0}q\u{a0}"), Carve::render(self::SOURCE, ...self::fr()));
        $this->assertSame(self::expected("\u{a0}q\u{a0}"), Carve::renderWithDiagnostics(self::SOURCE, ...self::fr())->html);
    }

    public function testParsedTreeIsResolvedAgainWithTheRenderGlyphs(): void
    {
        $tree = Carve::parse(self::SOURCE);
        $this->assertSame(self::expected("\u{a0}q\u{a0}"), Carve::render($tree, ...self::fr()));
        $parsedWithBundle = Carve::parse(self::SOURCE, Opts::of(['extensions' => [SmartQuotes::bundle('fr')]]));
        $this->assertSame(self::expected("\u{a0}q\u{a0}"), Carve::render($parsedWithBundle, ...self::fr()));
    }

    public function testParseKeepsTheDefaultGlyphIds(): void
    {
        $tree = Carve::parse(self::SOURCE, Opts::of(['extensions' => [SmartQuotes::bundle('fr')]]));
        $this->assertStringContainsString('"generatedId":"q"', Carve::encodeTree($tree));
    }

    public function testSmartTypographyOffKeepsTheSourceIds(): void
    {
        $html = Carve::render(self::SOURCE, ...self::fr(['smartTypography' => false]));
        $this->assertStringStartsWith('<section id="q">', $html);
    }

    public function testRenderViewResolvesIdsWithTheRenderGlyphs(): void
    {
        $this->assertStringContainsString("\"generatedId\":\"\u{a0}q\u{a0}\"", Carve::renderView(self::SOURCE, ...self::fr())->json());
    }
}
