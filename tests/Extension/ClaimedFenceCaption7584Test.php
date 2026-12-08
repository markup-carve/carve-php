<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Extension\ImgFence;
use MarkupCarve\Carve\Extension\MathBlock;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use PHPUnit\Framework\TestCase;

final class ClaimedFenceCaption7584Test extends TestCase
{
    /**
     * @var string
     */
    private const MERMAID = "{#f .w}\n```mermaid\nA --> B\n```\n^ Figure #: A *diagram*\n";

    public function testTheClaimedFenceKeepsItsFigureNumberAndReference(): void
    {
        self::assertSame(
            "<figure id=\"f\" class=\"w\">\n  <pre class=\"mermaid\" role=\"img\" aria-label=\"mermaid\">A --> B</pre>\n"
                . "  <figcaption>Figure 1: A <strong>diagram</strong></figcaption>\n</figure>\n"
                . '<p>See <a href="#f">Figure 1</a>.</p>',
            Engine::render(self::MERMAID . "\nSee </#f>.\n", ['extensions' => [FencedRender::mermaid()]]),
        );
    }

    public function testEveryStandardFenceKindUsesTheSameFigure(): void
    {
        $cases = [
            ["```chart\n{}\n```\n", FencedRender::chart(), '<div class="chart"'],
            ["```math\ny=2\n```\n", MathBlock::bundle(), '<div class="math display"'],
            ["```img\n<svg><rect/></svg>\n```\n", ImgFence::bundle(), '<img src="data:image/svg+xml,'],
        ];
        foreach ($cases as [$fence, $bundle, $inner]) {
            $source = "{#f .w}\n" . $fence . "^ Figure #: cap\n";
            $html = Engine::render($source, ['extensions' => [$bundle]]);
            self::assertStringStartsWith("<figure id=\"f\" class=\"w\">\n  " . $inner, $html);
            self::assertStringEndsWith("\n  <figcaption>Figure 1: cap</figcaption>\n</figure>", $html);
            self::assertSame(
                $source,
                Engine::write(Engine::parse($source, ['extensions' => [$bundle]]), null, ['extensions' => [$bundle]]),
            );
        }
    }

    public function testMissingRendererUsesTheCoreFigureWithoutADiv(): void
    {
        $options = ['extensions' => [FencedRender::mermaid()->withoutRenderers()]];
        self::assertSame(Engine::render(self::MERMAID), Engine::render(self::MERMAID, $options));
        self::assertSame(
            Engine::render(self::MERMAID, ['mode' => 'static']),
            Engine::render(self::MERMAID, ['extensions' => [FencedRender::mermaid()], 'mode' => 'static']),
        );
    }

    public function testFigureOptionAndSourceLinesDoNotDuplicateTheFigure(): void
    {
        $bundle = FencedRender::mermaid(wrapInFigure: true);
        $html = Engine::render(self::MERMAID, ['extensions' => [$bundle], 'sourceLines' => true]);
        self::assertSame(1, substr_count($html, '<figure'));
        self::assertStringContainsString('data-source-line="1"', $html);
        self::assertStringContainsString('data-source-line="2"', $html);
        self::assertStringNotContainsString('mermaid-figure', $html);
        self::assertStringContainsString(
            '<figure class="mermaid-figure">',
            Engine::render("```mermaid\nx\n```\n", ['extensions' => [$bundle]]),
        );
    }

    public function testClaimedPanelKeepsTheGroupReference(): void
    {
        $source = "::: figure\n{#p}\n```math\ny\n```\n^ one\n:::\n^ Figure #: all\n\n</#p>\n";
        self::assertSame(
            "<figure class=\"carve-figure-group\">\n  <figure id=\"p\" class=\"carve-figure-panel\">\n"
                . "    <div class=\"math display\" role=\"math\">\\[y\\]</div>\n    <figcaption>one</figcaption>\n"
                . "  </figure>\n  <figcaption>Figure 1: all</figcaption>\n</figure>\n<p><a href=\"#p\">Figure 1a</a></p>",
            Engine::render($source, ['extensions' => [MathBlock::bundle()]]),
        );
    }

    public function testCaptionSurvivesCalloutsAndHighlightedGroupPanels(): void
    {
        $callouts = CodeCallouts::bundle();
        $source = "{#c .line-numbers}\n```php\nfoo(); <1>\n```\n^ Listing #: code\n";
        $html = Engine::renderWithDocumentTransforms($source, $callouts->transforms(), ['extensions' => [$callouts]])->html;
        self::assertStringContainsString("<figure id=\"c\">\n  <pre class=\"line-numbers\">", $html);
        self::assertStringContainsString('<figcaption>Listing 1: code</figcaption>', $html);
        $group = CodeGroup::bundle(highlighter: static fn (string $code): string => '<pre>' . $code . '</pre>');
        self::assertStringContainsString(
            '<figure><pre>x</pre><figcaption><strong>one</strong></figcaption></figure>',
            Engine::render("::: code-group\n```js\nx\n```\n^ *one*\n:::\n", ['extensions' => [$group]]),
        );
    }

    public function testWritingAndFormattingKeepTheCaptionAfterTheClaimedFence(): void
    {
        $source = "```mermaid\nx\n```\n%% note\n^ Figure #: *cap*\n";
        $options = ['extensions' => [Bundle::merge(FencedRender::mermaid(), MathBlock::bundle())]];
        self::assertSame($source, Engine::write(Engine::parse($source, $options), null, $options));
        self::assertSame(Engine::format($source), Engine::format($source, $options));
        self::assertSame(
            '<p>&gt; x cap</p>',
            Engine::render("> ```mermaid\n> x\n> ```\n> ^ cap\n", $options + ['profile' => 'minimal']),
        );
    }

    public function testHighlightedPanelKeepsAttributesOnItsCaption(): void
    {
        $group = CodeGroup::bundle(highlighter: static fn (string $code): string => '<pre>' . $code . '</pre>');
        $options = ['extensions' => [$group]];
        $tree = Engine::parse("::: code-group\n```js\nx\n```\n^ cap\n:::\n", $options);
        $caption = $tree->children[0]->f['slots']['panels'][0]->f['caption'];
        $attrs = new Attrs();
        $attrs->id = 'caption-id';
        $attrs->classes = ['label'];
        $caption->f['attrs'] = $attrs;

        self::assertStringContainsString(
            '<figcaption id="caption-id" class="label">cap</figcaption>',
            Engine::render($tree, $options),
        );
    }

    public function testFigureOwnsAuthoredAttributesExceptKeysReadByTheRenderer(): void
    {
        $source = "{#f width=200 aria-label=Custom}\n```mermaid\nx\n```\n^ cap\n";
        self::assertSame(
            "<figure id=\"f\" width=\"200\" aria-label=\"Custom\">\n"
                . "  <pre class=\"mermaid\" role=\"img\" aria-label=\"mermaid\">x</pre>\n"
                . "  <figcaption>cap</figcaption>\n</figure>",
            Engine::render($source, ['extensions' => [FencedRender::mermaid()]]),
        );
    }

    public function testRendererReceivesFallbackWithoutItsCaption(): void
    {
        $definition = FencedRender::mermaid()->definitions()[0]->withRenderer(
            static function (BlockExtension $node): OutputNode {
                $fallback = $node->fallback[0] ?? null;

                return new Element('b', [], [new Text($fallback instanceof CodeBlock && $fallback->caption === null ? 'code' : 'bad')]);
            },
        );
        self::assertSame(
            "<figure>\n  <b>code</b>\n  <figcaption>cap</figcaption>\n</figure>",
            Engine::render("```mermaid\nx\n```\n^ cap\n", ['extensions' => [new Bundle([$definition])]]),
        );
    }
}
