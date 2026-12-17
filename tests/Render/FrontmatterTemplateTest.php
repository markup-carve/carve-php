<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class FrontmatterTemplateTest extends TestCase
{
    /**
     * @var string
     */
    private const YAML = "---\ntitle: Doc\n---";

    private function wrap(string $source): string
    {
        return '<template data-carve-frontmatter>' . $source . '</template>';
    }

    public function testLeadingYaml(): void
    {
        $source = self::YAML . "\n\nBody.\n";
        $html = $this->wrap(self::YAML) . "\n<p>Body.</p>";
        self::assertSame('<p>Body.</p>', Carve::render($source));
        self::assertSame($html, Carve::render($source, new Options(roundtrip: true)));
        self::assertSame($source, Carve::importDocument($html)->source);
    }

    public function testSectionAndEscapedText(): void
    {
        $source = "= Part\n\n{#meta .local :en k=v}\n---toml\nx = 1\n---\n\n"
            . "---json\n{\"s\":\"< & </template>\"}\n---\n\n---yaml\nx\n---\n";
        $options = new Options(roundtrip: true);
        $html = Carve::render(Carve::parse($source), $options);
        self::assertSame($html, Carve::render($source, $options));
        self::assertStringContainsString('  ' . $this->wrap("{#meta .local :en k=v}\n---toml\nx = 1\n---"), $html);
        self::assertStringContainsString('&lt; &amp; &lt;/template&gt;', $html);
        self::assertStringNotContainsString('id="meta"', $html);
        self::assertSame($source, Carve::importDocument($html)->source);
    }

    public function testMultipleBlocksAndNeighboringImages(): void
    {
        $pair = "{:en}\n---yaml\nk: v\n---\n\n---toml\n---";
        self::assertSame($pair . "\n", Carve::importDocument($this->wrap($pair))->source);
        $source = self::YAML . "\n\n![alt](/image)\n\n---yaml\nx\n---\n";
        $html = Carve::render($source, new Options(roundtrip: true));
        self::assertSame($source, Carve::importDocument($html)->source);
        self::assertSame($source, Carve::importDocument($html, new Options(rawHtml: true))->source);
    }

    public function testInvalidOrNestedCarrier(): void
    {
        $template = $this->wrap(self::YAML);
        $cases = [
            $this->wrap(''), $this->wrap(self::YAML . "\n\nBody."), $this->wrap("---\n<b>Doc</b>\n---"),
            "<p>$template</p>", "<div>$template</div>", "<section>$template</section>",
            '<template data-carve-frontmatter data-carve-snippets>' . self::YAML . '</template>',
        ];
        foreach ($cases as $html) {
            $result = Carve::importDocument($html);
            foreach ($result->tree->children as $child) {
                self::assertNotInstanceOf(Frontmatter::class, $child);
            }
            self::assertContains('import-carrier-ignored', array_column(array_column($result->diagnostics, 'code'), 'value'));
        }
    }

    public function testRejectedTemplateStaysInlineAndRawElementsReportMisplacedCarriers(): void
    {
        self::assertSame("ab\n", Carve::importDocument('a' . $this->wrap('bad') . 'b')->source);
        $raw = '<iframe data-carve-frontmatter>x</iframe>';
        foreach ([$raw, "<p>a{$raw}b</p>"] as $html) {
            $result = Carve::importDocument($html, new Options(rawHtml: true));
            self::assertSame(['import-carrier-ignored'], array_column(array_column($result->diagnostics, 'code'), 'value'));
        }
    }

    public function testExtraCarriersAreReportedWithoutDiscardingTheMetadata(): void
    {
        $html = '<template data-carve-frontmatter data-carve-generated-id data-carve-raw>' . self::YAML . '</template>';
        $result = Carve::importDocument($html);
        self::assertSame(self::YAML . "\n", $result->source);
        self::assertSame(
            ['import-carrier-ignored', 'import-carrier-ignored'],
            array_column(array_column($result->diagnostics, 'code'), 'value'),
        );
    }

    public function testRawFallback(): void
    {
        $result = Carve::importDocument($this->wrap('<b>note</b>'), new Options(rawHtml: true));
        self::assertCount(1, $result->diagnostics);
        $block = $result->tree->children[0];
        self::assertInstanceOf(RawBlock::class, $block);
        self::assertSame("<template><b>note</b></template>\n", $block->value);
    }
}
