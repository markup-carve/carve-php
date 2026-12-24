<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#8604: a code or math span glued to a raw span imports with an empty braced comment between the two runs.
final class CodeBeforeTag8604Test extends TestCase
{
    #[DataProvider('formatProvider')]
    public function testTheTicketKeepsTheCodeSpanAndTheTag(string $from): void
    {
        $source = self::cleanSource("Type: `number`<br>\nDefault: `1`\n", ['from' => $from]);

        $this->assertSame("Type: `number`{%%}`<br>`{=html}\nDefault: `1`\n", $source);
        $this->assertSame(
            "<p>Type: <code>number</code>&lt;br&gt;\nDefault: <code>1</code></p>",
            Carve::render(Opts::doc($source)),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formatProvider(): array
    {
        return ['markdown' => ['markdown'], 'gfm' => ['gfm']];
    }

    #[DataProvider('placeProvider')]
    public function testPlaces(string $input, string $expected): void
    {
        $this->assertSame($expected, self::cleanSource($input . "\n", ['from' => 'gfm']));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function placeProvider(): array
    {
        return [
            'between two code spans' => ['`a`<br>`b`', "`a`{%%}`<br>`{=html}`b`\n"],
            'emphasis' => ['*`a`<br>*', "/`a`{%%}`<br>`{=html}/\n"],
            'link text' => ['[`a`<br>](u)', "[`a`{%%}`<br>`{=html}](u)\n"],
            'reference text' => ["[`a`<br>][r]\n\n[r]: u", "[`a`{%%}`<br>`{=html}][r]\n\n[r]: u\n"],
            'longer run' => ['`` `a` ``<br>', "`` `a` ``{%%}`<br>`{=html}\n"],
            'comment' => ['`a`<!-- c -->`b`', "`a`{%%}`<!-- c -->`{=html}`b`\n"],
            'table cell' => ["| a |\n|-|\n| `a`<br>x |", "|= a |\n| `a`{%%}`<br>`{=html}x |\n"],
            'note' => ["x[^1]\n\n[^1]: `a`<br>", "x[^1]\n\n[^1]: `a`{%%}`<br>`{=html}\n"],
            'list item' => ['- `a`<br>', "- `a`{%%}`<br>`{=html}\n"],
            'tag first' => ['<br>`a`', "`<br>`{=html}`a`\n"],
            'mark between' => ['*`a`*<br>', "/`a`/`<br>`{=html}\n"],
        ];
    }

    public function testMathBeforeATag(): void
    {
        $this->assertSame('$`x`{%%}`<br>`{=html}' . "\n", self::cleanSource('$x$<br>' . "\n", ['from' => 'gfm', 'math' => true]));
    }

    #[DataProvider('djotProvider')]
    public function testDjotRunsWithoutAWrittenAttributeBlock(string $input, string $expected): void
    {
        $this->assertSame($expected, self::cleanSource($input . "\n", ['from' => 'djot']));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function djotProvider(): array
    {
        return [
            'empty attributes' => ['`a`{}`<br>`{=html}', "`a`{%%}`<br>`{=html}\n"],
            'class' => ['`a`{.k}`<br>`{=html}', "`a`{.k}`<br>`{=html}\n"],
            'language' => ['`a`{lang=en}`<br>`{=html}', "`a`{:en}`<br>`{=html}\n"],
        ];
    }

    public function testADirectionAloneWritesNoBlockThatPartsTheRuns(): void
    {
        $result = Carve::importDocument("`a`{dir=rtl}`<br>`{=html}\n", ...Opts::import(['from' => 'djot']));

        $this->assertSame("`a`{%%}`<br>`{=html}\n", $result->source);
        $this->assertSame(['field-unspellable'], self::losses($result->diagnostics));
    }

    public function testAnAdmonitionTitle(): void
    {
        $source = self::cleanSource(
            "::: note\n{.admonition-title}\n`a`<br>\n\nbody\n:::\n",
            ['from' => 'gfm', 'fencedDivs' => true, 'attributes' => true],
        );

        $this->assertSame("::: note \"`a`{%%}`<br>`{=html}\"\nbody\n:::\n", $source);
    }

    public function testATableCaption(): void
    {
        $source = self::cleanSource("| a |\n|---|\n| b |\n^ `a`{}`<br>`{=html} x\n", ['from' => 'djot']);

        $this->assertSame("|= a |\n| b |\n^ `a`{%%}`<br>`{=html} x\n", $source);
    }

    public function testAFragmentDiagnosticPointsAtTheLinkBehindTheComment(): void
    {
        $result = Carve::importDocument("# Title\n\n`x`<br>[go](#title)\n", ...Opts::import(['from' => 'gfm']));
        $paths = [];
        foreach ($result->diagnostics as $diagnostic) {
            $paths[] = $diagnostic->path;
        }

        $this->assertSame("= Title\n\n`x`{%%}`<br>`{=html}[go](#Title)\n", $result->source);
        $this->assertContains('/children/1/children/3', $paths);
    }

    /**
     * @param string $input
     * @param array<string, string|bool> $options
     */
    private static function cleanSource(string $input, array $options): string
    {
        $result = Carve::importDocument($input, ...Opts::import($options));
        self::assertSame([], self::losses($result->diagnostics));

        return $result->source;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function losses(array $diagnostics): array
    {
        $losses = array_filter($diagnostics, static fn (Diagnostic $d): bool => $d->channel->value === 'render-loss');

        return array_values(array_map(static fn (Diagnostic $d): string => $d->code->value, $losses));
    }
}
