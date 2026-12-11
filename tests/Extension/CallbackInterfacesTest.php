<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\AttributeMode;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * Renderers and transforms as `NodeRenderer` and `ClaimTransform` objects, on readonly nodes.
 */
final class CallbackInterfacesTest extends TestCase
{
    public function testObjectsServeAsTransformRendererAndBuildTimeRenderer(): void
    {
        $definition = new ExtensionDefinition(
            'shop.sku',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'sku'),
            transform: self::transform(),
            renderer: self::renderer('code'),
            buildTimeRenderer: self::renderer('kbd'),
        );
        $source = "Item :sku[A-1]{#s}.\n";

        self::assertSame('<p>Item <code id="s">A-1</code>.</p>', Carve::render($source, new Options(extensions: [$definition])));
        self::assertSame(
            '<p>Item <kbd id="s">A-1</kbd>.</p>',
            Carve::render($source, new Options(extensions: [$definition], mode: RenderMode::Static)),
        );
        self::assertSame($source, Carve::format($source, new Options(extensions: [$definition])));
    }

    public function testWithRendererAndTheRenderersOptionTakeObjects(): void
    {
        $definition = (new ExtensionDefinition(
            'shop.sku',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'sku'),
            transform: self::transform(),
        ))->withRenderer(self::renderer('samp'));
        $source = ":sku[B]\n";

        self::assertSame('<p><samp>B</samp></p>', Carve::render($source, new Options(extensions: [$definition])));
        self::assertSame(
            '<p><var>B</var></p>',
            Carve::render($source, new Options(extensions: [$definition], renderers: new Renderers(['shop.sku' => self::renderer('var')]))),
        );
    }

    public function testATransformThatDeclinesKeepsTheCoreNode(): void
    {
        $decline = new class implements ClaimTransform {
            public function transform(Claim $claim): ?Node
            {
                return null;
            }
        };
        $matcher = new Matcher(InlineExtensionForm::Inline, 'sku');
        $definition = new ExtensionDefinition('shop.sku', '1', matcher: $matcher, transform: $decline);

        self::assertSame(
            '<p><span class="ext-sku">C</span></p>',
            Carve::render(":sku[C]\n", new Options(extensions: [$definition])),
        );
    }

    private static function transform(): ClaimTransform
    {
        return new class implements ClaimTransform {
            public function transform(Claim $claim): ?Node
            {
                $core = $claim->typedNode();
                $text = $core instanceof InlineExtension ? Carve::plainText($core->children) : '';

                return new InlineExtension(children: [], name: 'shop.sku', version: '1', fallback: [new Text($text)]);
            }
        };
    }

    private static function renderer(string $element): NodeRenderer
    {
        return new class ($element) implements NodeRenderer {
            public function __construct(private readonly string $element)
            {
            }

            public function render(Node $node, RenderHost $host): OutputNode
            {
                $fallback = $node instanceof InlineExtension ? $node->fallback ?? [] : [];

                return new Element($this->element, $host->attributes($node, AttributeMode::Block), [$host->inlines($fallback)]);
            }
        };
    }
}
