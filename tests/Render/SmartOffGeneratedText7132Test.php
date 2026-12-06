<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7132: with smart typography off, generated plain text writes smart punctuation as its source, as 0.1 did. Port
 * of carve-js test/smart-off-generated-text-7132.test.ts.
 */
final class SmartOffGeneratedText7132Test extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "# \"Q\" it's\n\n</#Q-it-s>\n\n- [ ] \"q\"\n";

    private static function indexed(string $input, bool $smartTypography): string
    {
        $bundle = IndexTerms::bundle();

        return Carve::renderWithDocumentTransforms(
            $input,
            $bundle->transforms(),
            ...Opts::render(['extensions' => [$bundle], 'smartTypography' => $smartTypography]),
        )->html;
    }

    public function testCrossReferenceTextAndTaskNameTakeTheSourceSpelling(): void
    {
        $this->assertSame(
            "<section id=\"Q-it-s\">\n"
            . "  <h1>\"Q\" it's</h1>\n"
            . "  <p><a href=\"#Q-it-s\">\"Q\" it's</a></p>\n"
            . "  <ul class=\"task-list\">\n"
            . '    <li class="task" style="list-style: none">'
            . "<input type=\"checkbox\" disabled aria-label=\"&quot;q&quot;\"> \"q\"</li>\n"
            . "  </ul>\n"
            . '</section>',
            Carve::render(Opts::doc(self::SOURCE), ...Opts::render(['smartTypography' => false])),
        );
    }

    public function testKeepsTheGlyphsWhileSmartTypographyIsOn(): void
    {
        $html = Carve::render("# \"Q\" a--b\n\n</#Q-a-b>\n\n- [ ] \"q\"...\n", ...Opts::render(['smartTypography' => true]));
        $this->assertStringContainsString('<a href="#Q-a-b">“Q” a–b</a>', $html);
        $this->assertStringContainsString('aria-label="“q”…"', $html);
    }

    public function testProfiledRenderAndIndexBackLinkNamesTakeTheSource(): void
    {
        $this->assertStringContainsString(
            'aria-label="&quot;q&quot; a--b"',
            Carve::render("- [ ] \"q\" a--b\n", ...Opts::render(['smartTypography' => false, 'profile' => 'comment'])),
        );
        $source = ":index[\"quoted\" term]\n\n::: index\n:::\n";
        $this->assertStringContainsString('aria-label="Back to &quot;quoted&quot; term"', self::indexed($source, false));
        $this->assertStringContainsString('aria-label="Back to “quoted” term"', self::indexed($source, true));
    }

    public function testSourceOverCustomQuoteGlyphs(): void
    {
        $this->assertStringContainsString(
            '<a href="#Q-it-s">"Q" it\'s</a>',
            Carve::render(
                Opts::doc(self::SOURCE),
                ...Opts::render(['extensions' => [SmartQuotes::bundle('de')], 'smartTypography' => false]),
            ),
        );
    }

    public function testKeepsTheIdsAndTheHeadingReferencesOfEitherSpelling(): void
    {
        $html = Carve::render("# \"Q\" a--b\n\n[“Q” a–b][]\n\n[\"Q\" a--b][]\n", ...Opts::render(['smartTypography' => false]));
        $this->assertStringContainsString('<section id="Q-a-b">', $html);
        $this->assertSame(2, substr_count($html, '<a href="#Q-a-b">'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function exports(): array
    {
        return [
            'Markdown' => ['markdown', '["Q" it\'s](#q-its)'],
            'plain' => ['plain', "\n\"Q\" it's\n"],
            'ANSI' => ['ansi', "\u{1b}[34m\"Q\" it's\u{1b}[0m"],
        ];
    }

    #[DataProvider('exports')]
    public function testExportsTakeTheSource(string $target, string $expected): void
    {
        $tree = Carve::parse(self::SOURCE);
        $this->assertStringContainsString($expected, Carve::writeTo($target, $tree, Opts::of(['smartTypography' => false])));
        $this->assertStringContainsString('“Q” it’s', Carve::writeTo($target, $tree, Opts::of(['smartTypography' => true])));
    }
}
