<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * carve-php#6658 (stage X1c): the readonly renderer writes the extension nodes of a `parse()` tree through their
 * registered renderers (C2-X-033, C2-X-034) or their fallback (C2-X-035), with the bytes of the engine path.
 */
final class TypedExtensionRenderTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            'tabs with generated ids' => [
                "{.tabs}\n:::: tabs\n::: tab \"One\"\nfirst\n:::\n::: tab \"Two\"\nsecond\n:::\n::::\n\n{#tabs-1}\nTaken.\n",
                'carve.tabs',
            ],
            'details with an authored id' => [
                "{#d}\n::: details \"More\"\nBody *here*.\n:::\n\nAfter.[^n]\n\n[^n]: Later.\n",
                'carve.details',
            ],
            'inline spoiler with attributes' => ["A :spoiler[secret]{#s .x lang=de} word.\n", 'carve.spoiler'],
            'wiki link' => ["See :wiki[Main Page#intro|the page].\n", 'carve.wiki'],
            'math fence' => ["``` math\nx^2\n```\n", 'carve.mathBlock'],
            'code group' => ["::: code-group\n``` js [a.js]\nx\n```\n``` php [b.php]\ny\n```\n:::\n", 'carve.codeGroup'],
        ];
    }

    #[DataProvider('documents')]
    public function testTheReadonlyRendererWritesTheEngineBytes(string $source, string $name): void
    {
        $options = new Options(extensions: Opts::standard($name), renderers: new Renderers([$name => new StandardRenderer()]));
        $doc = Carve::parse($source, new Options(extensions: Opts::standard($name)));
        $html = (new ReadonlyHtml())->of($doc, $options, false);

        self::assertNotNull($html);
        self::assertSame(Engine::render(TypedSources::input($doc), $options), $html);
    }

    /**
     * The parse numbered the note in the fallback; the render with the renderer numbers the one in the body, so the
     * tree takes the engine path, which resolves it again.
     */
    public function testANoteInAnExtensionTakesTheEnginePath(): void
    {
        $options = new Options(
            extensions: Opts::standard('carve.details'),
            renderers: new Renderers(['carve.details' => new StandardRenderer()]),
        );
        $doc = Carve::parse("::: details \"More\"\nBody ^[a note] here.\n:::\n", new Options(extensions: Opts::standard('carve.details')));

        self::assertNull((new ReadonlyHtml())->of($doc, $options, false));
        self::assertSame(Engine::render(TypedSources::input($doc), $options), Carve::render($doc, $options));
    }

    /**
     * The parse resolved the reference link in the fallback only; the render with the renderer resolves the one in the
     * body, so the tree takes the engine path.
     */
    #[DataProvider('referenced')]
    public function testAReferenceInAnExtensionTakesTheEnginePath(string $source): void
    {
        $options = new Options(
            extensions: Opts::standard('carve.details'),
            renderers: new Renderers(['carve.details' => new StandardRenderer()]),
        );
        $doc = Carve::parse($source, new Options(extensions: Opts::standard('carve.details')));

        self::assertNull((new ReadonlyHtml())->of($doc, $options, false));
        self::assertSame(Engine::render(TypedSources::input($doc), $options), Carve::render($doc, $options));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function referenced(): array
    {
        return [
            'link defined later' => ["::: details\nA [link][foo].\n:::\n\n[foo]: /url\n"],
            'link defined before' => ["[foo]: /url\n\n::: details\nA [link][foo].\n:::\n"],
            'image' => ["::: details\n![alt][foo]\n:::\n\n[foo]: /i.png\n"],
        ];
    }

    /**
     * The figure of a captioned claimed fence (HtmlRenderer::captionedExtension()), with its line options inside.
     */
    public function testACaptionedClaimedFenceWritesItsFigure(): void
    {
        $name = 'carve.fencedRender.mermaid';
        [$options, $host] = Opts::render(['extensions' => [$name], 'renderers' => [$name => 'standard'], 'mode' => 'static']);
        $source = "{.k #m data-line-start=3}\n```mermaid\ngraph TD\n```\n^ The *cap*\n";
        $doc = Carve::parse($source, new Options(extensions: Opts::standard($name)));
        $html = (new ReadonlyHtml())->of($doc, $options, false, $host);

        self::assertNotNull($html);
        self::assertSame(Engine::render(TypedSources::input($doc), $options, $host), $html);
        self::assertStringContainsString('<figcaption>The <strong>cap</strong></figcaption>', $html);
    }

    /**
     * Under `sourceLines` the fence of a parsed tree writes its own line, below its attribute line, which only the engine
     * parse records.
     */
    public function testACaptionedClaimedFenceUnderSourceLinesWritesTheFenceLine(): void
    {
        $name = 'carve.fencedRender.mermaid';
        [$options, $host] = Opts::render(['extensions' => [$name], 'sourceLines' => true, 'mode' => 'static']);
        $doc = Carve::parse("{.k}\n```mermaid\ngraph TD\n```\n^ The cap\n", new Options(extensions: Opts::standard($name)));
        $html = Carve::render($doc, $options, $host);

        self::assertSame(Engine::render(TypedSources::input($doc), $options, $host), $html);
        self::assertStringContainsString('<pre data-source-line="2">', $html);
    }

    /**
     * The tree is refused before any host renderer runs, so the engine path calls each renderer once.
     */
    #[DataProvider('refusedTrees')]
    public function testARefusedTreeRunsEachRendererOnce(string $source, bool $sourceLines): void
    {
        $calls = 0;
        $definition = self::definition(static function (TypedNode $node, RenderHost $host) use (&$calls): string {
            $calls++;

            return '<b>shop</b>';
        });
        $mermaid = 'carve.fencedRender.mermaid';
        [$options, $host] = Opts::render(['extensions' => [$definition, $mermaid], 'sourceLines' => $sourceLines]);
        $doc = Carve::parse($source, new Options(extensions: [$definition, ...Opts::standard($mermaid)]));
        Carve::render($doc, $options, $host);

        self::assertSame(1, $calls);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function refusedTrees(): array
    {
        return [
            'fence line under sourceLines' => ["A :shop[x].\n\n{.k}\n```mermaid\ngraph TD\n```\n^ The cap\n", true],
            'figure group panel' => ["A :shop[x].\n\n::: figure\n```mermaid\nx\n```\n^ one\n:::\n^ all\n", false],
        ];
    }

    public function testAFailingRendererWritesTheFallback(): void
    {
        $definition = self::definition(static function (): string {
            throw new RuntimeException('down');
        });
        $options = new Options(extensions: [$definition]);
        $doc = Carve::parse("A :shop[x *y*] b.\n", $options);

        self::assertSame('<p>A x <strong>y</strong> b.</p>', (new ReadonlyHtml())->of($doc, $options, false));
        self::assertNull((new ReadonlyHtml())->of($doc, $options, true));
    }

    public function testARendererReadsTheHostHelpers(): void
    {
        $definition = self::definition(static function (TypedNode $node, RenderHost $host): OutputNode {
            assert($node instanceof InlineExtension);

            return new Element(
                'b',
                [...$host->attributes($node), new Attribute('data-id', $host->nextId('shop'))],
                [$host->inlines($node->fallback ?? []), new Text('|' . $host->plainText($node->fallback ?? []))],
            );
        });
        $options = new Options(extensions: [$definition]);
        $doc = Carve::parse("{#shop-1}\nA :shop[x *y*]{.c} b.\n", $options);
        $html = (new ReadonlyHtml())->of($doc, $options, false);

        self::assertSame(Engine::render(TypedSources::input($doc), $options), $html);
        self::assertSame('<p id="shop-1">A <b class="c" data-id="shop-2">x <strong>y</strong>|x y</b> b.</p>', $html);
    }

    public function testTheHostPlainTextReadsBlocks(): void
    {
        $definition = new ExtensionDefinition(
            'shop.card',
            '1',
            matcher: new Matcher(ClaimForm::Div, 'card'),
            transform: static function (Claim $claim): ?BlockExtension {
                $core = $claim->typedNode();

                return $core instanceof Div ? new BlockExtension([], 'shop.card', $core->children, '1') : null;
            },
            renderer: static fn (TypedNode $node, RenderHost $host): OutputNode => $node instanceof BlockExtension
                ? new Element('p', [], [new Text($host->plainText($node->fallback))]) : new Fragment(),
        );
        $options = new Options(extensions: [$definition]);
        $doc = Carve::parse("::: card\nHello *world*\n\n- a\n- b\n:::\n", $options);
        $html = (new ReadonlyHtml())->of($doc, $options, false);

        self::assertSame(Engine::render(TypedSources::input($doc), $options), $html);
        self::assertSame('<p>Hello worldab</p>', $html);
    }

    private static function definition(Closure $render): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'shop.item',
            '1',
            matcher: new Matcher(ClaimForm::Inline, 'shop'),
            transform: static function (Claim $claim): ?InlineExtension {
                $core = $claim->typedNode();

                return $core instanceof InlineExtension
                    ? new InlineExtension([], 'shop.item', '1', fallback: $core->children)
                    : null;
            },
            renderer: $render,
        );
    }
}
