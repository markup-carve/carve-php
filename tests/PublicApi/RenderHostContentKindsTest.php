<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * carve#8042 F19: `RenderHost::blocks()` and `inlines()` refuse a node of the other kind instead of dropping it.
 */
final class RenderHostContentKindsTest extends TestCase
{
    public function testInlinesRenderTheirNodes(): void
    {
        $html = Carve::render(":sku[A]\n", $this->options(static fn (RenderHost $host): OutputNode => $host->inlines([new Text('ok')])));

        self::assertSame('<p>ok</p>', $html);
    }

    public function testBlocksRefuseAnInlineNode(): void
    {
        $host = $this->host();
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('option blocks: a text node cannot render in blocks()');

        $host->blocks([new Paragraph([]), new Text('x')]);
    }

    public function testInlinesRefuseABlockNode(): void
    {
        $host = $this->host();
        try {
            $host->inlines([new Paragraph([])]);
            self::fail('inlines() took a paragraph');
        } catch (CarveOptionError $error) {
            self::assertSame('/inlines/0', $error->path);
        }
    }

    public function testTheRefusalFailsTheRendererAsAnyErrorDoes(): void
    {
        $result = Carve::renderWithDiagnostics(
            ":sku[A]\n",
            $this->options(static fn (RenderHost $host): OutputNode => $host->blocks([new Text('x')])),
        );

        self::assertSame('<p>A</p>', $result->html);
        self::assertSame('extension-renderer-failed', $result->diagnostics[0]->code->value ?? null);
    }

    private function host(): RenderHost
    {
        $hosts = [];
        Carve::render(":sku[A]\n", $this->options(static function (RenderHost $host) use (&$hosts): OutputNode {
            $hosts[] = $host;

            return $host->inlines([]);
        }));
        self::assertNotSame([], $hosts);

        return $hosts[0];
    }

    /**
     * @param \Closure(\MarkupCarve\Carve\Extension\RenderHost): \MarkupCarve\Carve\Extension\Output\OutputNode $render
     */
    private function options(Closure $render): Options
    {
        $definition = new ExtensionDefinition(
            'shop.sku',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'sku'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'shop.sku',
                fallback: [new Text('A')],
                version: '1',
            ),
            renderer: static fn (InlineExtension $node, RenderHost $host): OutputNode => $render($host),
        );

        return new Options(extensions: [$definition]);
    }
}
