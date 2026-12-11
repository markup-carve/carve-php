<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7157, C2-M-116: an HTML item or description left with no block holds the empty line comment of `- %%`.
// Ports the carve-js test `import/test/html-empty-item-7157.test.ts`.
final class HtmlEmptyItem7157Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function provider(): array
    {
        return [
            'empty item' => ["<ul>\n<li></li>\n</ul>", "- %%\n", "<ul>\n  <li></li>\n</ul>"],
            'empty ordered item' => ['<ol><li></li><li>a</li></ol>', ". %%\n. a\n", "<ol>\n  <li></li>\n  <li>a</li>\n</ol>"],
            'empty paragraph' => ['<ul><li><p></p></li></ul>', "- %%\n", "<ul>\n  <li></li>\n</ul>"],
            'attributes' => ['<ul><li id="x"></li></ul>', "-{#x} %%\n", "<ul>\n  <li id=\"x\"></li>\n</ul>"],
            'nested' => [
                '<ul><li><ul><li></li></ul></li></ul>',
                "- - %%\n",
                "<ul>\n  <li>\n    <ul>\n      <li></li>\n    </ul>\n  </li>\n</ul>",
            ],
            'whitespace' => ['<ul><li> </li><li>b</li></ul>', "- %%\n- b\n", "<ul>\n  <li></li>\n  <li>b</li>\n</ul>"],
            'description' => ['<dl><dt>a</dt><dd></dd></dl>', ":: a\n: %%\n", "<dl>\n  <dt>a</dt>\n  <dd></dd>\n</dl>"],
        ];
    }

    #[DataProvider('provider')]
    public function testImport(string $html, string $source, string $rendered): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame($rendered, Carve::render($result->source));
    }

    public function testEmptyTaskItemKeepsItsMark(): void
    {
        $this->assertSame(
            "- [ ] %%\n",
            Carve::importDocument('<ul><li><input type="checkbox"></li></ul>', ...Opts::import(['from' => 'html']))->source,
        );
    }

    public function testItemOfAnEmptyList(): void
    {
        $result = Carve::importDocument('<ul><li><ul></ul></li></ul>', ...Opts::import(['from' => 'html']));

        $this->assertSame("- %%\n", $result->source);
        $this->assertSame(['import-structure-repaired'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }
}
