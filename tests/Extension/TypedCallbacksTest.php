<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\TestCase;

/**
 * Host callbacks that declare readonly nodes receive them; callbacks that declare engine nodes keep receiving those.
 */
final class TypedCallbacksTest extends TestCase
{
    public function testARendererReceivesReadonlyNodesAndRendersThemThroughTheHost(): void
    {
        $seen = [];
        $definition = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: ['form' => 'inline', 'name' => 'product'],
            transform: static function (Claim $claim): Node {
                $node = new Node('inline_extension', []);
                $fallback = $claim->node->children ?? [];
                $node->f = ['name' => 'shop.product', 'version' => '1', 'props' => [], 'slots' => [], 'fallback' => $fallback];

                return $node;
            },
            renderer: static function (InlineExtension $node, RenderHost $host) use (&$seen): string {
                $seen[] = [($host->plainText)($node->fallback ?? []), Carve::plainText($node->fallback ?? [])];

                return '<b' . $host->attributes($node) . '>' . ($host->inlines)($node->fallback ?? []) . '</b>';
            },
        );
        $html = Carve::render(":product[SKU-#1 *b*]{#p}\n", new Options(extensions: [$definition]));

        self::assertSame('<p><b id="p">SKU-#1 <strong>b</strong></b></p>', $html);
        self::assertSame([['SKU-#1 b', 'SKU-#1 b']], $seen);
    }

    public function testATransformMayReturnAReadonlyNode(): void
    {
        $definition = new ExtensionDefinition(
            'media.embed',
            '1',
            ['caption'],
            matcher: ['form' => 'fence', 'name' => 'embed'],
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [],
                name: 'media.embed',
                version: '1',
                props: new JsonValue((string)json_encode(['url' => trim($claim->source['body'] ?? '')])),
                slots: new NodeSlots(['caption' => []]),
                fallback: [$claim->typedNode()],
            ),
            renderer: static fn (BlockExtension $node, RenderHost $host): string => '<iframe src="' . RenderHost::escapeAttribute(
                (string)(json_decode($node->props?->json ?? '{}', true)['url'] ?? ''),
            ) . '"></iframe>',
        );
        $source = "```embed\nhttps://example.com/v/1\n```\n";

        self::assertSame('<iframe src="https://example.com/v/1"></iframe>', Carve::render($source, new Options(extensions: [$definition])));
        self::assertSame($source, Carve::format($source, new Options(extensions: [$definition])));
    }

    public function testExportersDocumentTransformsAndTheCodeBlockRendererTakeReadonlyNodes(): void
    {
        $definition = (new ExtensionDefinition(
            'carve.card',
            '1',
            matcher: ['form' => 'div', 'name' => 'card'],
            transform: static function (Claim $claim): Node {
                $node = new Node('block_extension', []);
                $node->f = ['name' => 'carve.card', 'version' => '1', 'slots' => [], 'props' => [], 'fallback' => [$claim->copyNode()]];

                return $node;
            },
        ))->withExporter(
            'markdown',
            static fn (BlockExtension $node, ExportHost $host): string => 'CARD ' . count($node->fallback ?? []) . "\n",
        );
        $tree = Carve::parse("::: card\nx\n:::\n", new Options(extensions: [$definition]));
        self::assertSame("CARD 1\n", Carve::writeTo('markdown', $tree, new Options(extensions: [$definition])));

        $upper = new DocumentTransform('upper', static function (Document $view): Document {
            $heading = $view->children[0];
            self::assertInstanceOf(Heading::class, $heading);

            return $view->withChildren([$heading->withChildren([new Text('Changed')]), ...array_slice($view->children, 1)]);
        });
        $result = Carve::renderWithDocumentTransforms("= Title\n\nBody.\n", [$upper], new Options(sections: false));
        self::assertSame("<h1 id=\"Changed\">Changed</h1>\n<p>Body.</p>", $result->html);

        $code = Carve::render("```php\n\$x;\n```\n", new Options(
            codeBlockRenderer: static fn (
                CodeBlock $node,
                string $html,
            ): string => '<pre data-lang="' . $node->syntax . '">' . strlen($node->value) . '</pre>',
        ));
        self::assertSame('<pre data-lang="php">4</pre>', $code);
    }

    public function testEngineCallbacksStayAsTheyAre(): void
    {
        $definition = new ExtensionDefinition(
            'x.y',
            '1',
            matcher: ['form' => 'inline', 'name' => 'y'],
            transform: static function (Claim $claim): Node {
                $node = new Node('inline_extension', []);
                $node->f = ['name' => 'x.y', 'version' => '1', 'props' => [], 'slots' => [], 'fallback' => $claim->node->children ?? []];

                return $node;
            },
            renderer: static fn (Node $node, RenderHost $host): string => '<i>' . ($host->inlines)($node->f['fallback'] ?? []) . '</i>',
        );
        self::assertSame('<p><i>a</i></p>', Carve::render(":y[a]\n", new Options(extensions: [$definition])));
        self::assertInstanceOf(Paragraph::class, Carve::parse(":y[a]\n", new Options(extensions: [$definition]))->children[0]);
    }
}
