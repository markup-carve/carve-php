<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\AttributeMode;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\ClosureTransform;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text as OutputText;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Extension\TabsRenderer;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use RuntimeException;

/**
 * Host callbacks receive readonly nodes (decision D3): renderers, transforms, exporters, document transforms and the
 * code-block renderer take them whatever they declare.
 */
final class TypedCallbacksTest extends TestCase
{
    public function testARendererReceivesReadonlyNodesAndRendersThemThroughTheHost(): void
    {
        $seen = [];
        $definition = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'product'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'shop.product',
                version: '1',
                fallback: self::inlineContent($claim),
            ),
            renderer: static function (InlineExtension $node, RenderHost $host) use (&$seen): OutputNode {
                $seen[] = [$host->plainText($node->fallback ?? []), Carve::plainText($node->fallback ?? [])];

                return new Element('b', $host->attributes($node, AttributeMode::Block), [$host->inlines($node->fallback ?? [])]);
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
            matcher: new Matcher(BlockExtensionForm::Fence, 'embed'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [],
                name: 'media.embed',
                version: '1',
                props: new JsonValue((string)json_encode(['url' => trim($claim->source->body)])),
                slots: new NodeSlots(['caption' => []]),
                fallback: [$claim->typedNode()],
            ),
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element('video', [
                new Attribute(
                    'src',
                    (string)(json_decode($node->props?->json ?? '{}', true)['url'] ?? ''),
                ),
            ]),
        );
        $source = "```embed\nhttps://example.com/v/1\n```\n";

        self::assertSame('<video src="https://example.com/v/1"></video>', Carve::render($source, new Options(extensions: [$definition])));
        self::assertSame($source, Carve::format($source, new Options(extensions: [$definition])));
    }

    public function testExportersDocumentTransformsAndTheCodeBlockRendererTakeReadonlyNodes(): void
    {
        $definition = (new ExtensionDefinition(
            'carve.card',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'card'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [],
                name: 'carve.card',
                version: '1',
                fallback: [$claim->typedNode()],
            ),
        ))->withExporter(
            ExportTarget::Markdown,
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

    public function testARendererThatDeclaresTheEngineNodeFailsAndTheFallbackIsWritten(): void
    {
        $definition = new ExtensionDefinition(
            'x.y',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'y'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'x.y',
                version: '1',
                fallback: self::inlineContent($claim),
            ),
            renderer: static fn (Node $node, RenderHost $host): OutputNode => new Element('i', [], [$host->inlines($node->children ?? [])]),
        );
        $result = Carve::renderWithDiagnostics(":y[a]\n", new Options(extensions: [$definition]));

        self::assertSame('<p>a</p>', $result->html);
        self::assertContains('extension-renderer-failed', array_map(
            static fn ($entry): string => $entry->code->value,
            $result->diagnostics,
        ));
        self::assertInstanceOf(Paragraph::class, Carve::parse(":y[a]\n", new Options(extensions: [$definition]))->children[0]);
    }

    public function testUntypedCallbacksReceiveReadonlyNodes(): void
    {
        $definition = new ExtensionDefinition(
            'x.y',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'y'),
            transform: static fn ($claim) => new InlineExtension(
                children: [],
                name: 'x.y',
                version: '1',
                fallback: [new Text('a')],
            ),
            renderer: static function ($node, $host): OutputNode {
                self::assertInstanceOf(InlineExtension::class, $node);

                return new Element('i', $host->attributes($node, AttributeMode::Block), [$host->inlines($node->fallback ?? [])]);
            },
        );

        self::assertSame('<p><i id="k">a</i></p>', Carve::render(":y[a]{#k}\n", new Options(extensions: [$definition])));
    }

    public function testAnUnchangedReadonlyViewKeepsTheSnippetCarriers(): void
    {
        $identity = new DocumentTransform('identity', static fn (Document $view): Document => $view);
        $kept = new DocumentTransform('kept', static fn (Document $view): Document => $view->withChildren($view->children));
        $source = "{\$x}: Hello\n\n{{ \$x }}\n";

        foreach ([$identity, $kept] as $transform) {
            $result = Carve::renderWithDocumentTransforms($source, [$transform], new Options(roundtrip: true));
            self::assertStringContainsString('<p data-carve-snippet="1:block:$x">Hello</p>', $result->html);
            $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics);
            self::assertNotContains('snippet-unexpanded-transform', $codes);
        }
    }

    public function testAClaimedNodeKeptInAReadonlyFallbackKeepsItsPosition(): void
    {
        $lines = [];
        $definition = new ExtensionDefinition(
            'carve.card',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'card'),
            transform: static function (Claim $claim) use (&$lines): BlockExtension {
                $node = $claim->typedNode();
                $lines[] = $node->pos?->startLine;

                return new BlockExtension(
                    children: [],
                    name: 'carve.card',
                    version: '1',
                    fallback: [$node],
                );
            },
        );
        $html = Carve::render("Intro.\n\n::: card\nx\n:::\n", new Options(extensions: [$definition], sourceLines: true));

        self::assertSame([3], $lines);
        self::assertStringContainsString('<p data-source-line="4">x</p>', $html);
    }

    public function testTheBuiltInRenderersReadReadonlyNodes(): void
    {
        $names = array_keys((new ReflectionClassConstant(Standard::class, 'DEFINITION_METHODS'))->getValue());
        foreach ($names as $name) {
            foreach (Standard::definitions($name) ?? [] as $definition) {
                foreach ([$definition->renderer, $definition->buildTimeRenderer] as $renderer) {
                    self::assertTrue(
                        $renderer === null || $renderer instanceof ClosureRenderer || $renderer instanceof TabsRenderer,
                        $definition->name,
                    );
                }
                $standard = [
                    Standard::renderer($definition->name, RenderMode::Interactive),
                    Standard::renderer($definition->name, RenderMode::Static),
                ];
                foreach ($standard as $renderer) {
                    self::assertTrue(
                        $renderer === null || $renderer instanceof ClosureRenderer || $renderer instanceof TabsRenderer,
                        $definition->name,
                    );
                }
                self::assertTrue(
                    $definition->transform === null || $definition->transform instanceof ClosureTransform,
                    $definition->name,
                );
                self::assertTrue(
                    $definition->documentTransform === null || $definition->documentTransform instanceof EngineViewTransform
                        || str_starts_with($definition->documentTransform::class, 'MarkupCarve\\Carve\\Extension\\View\\'),
                    $definition->name,
                );
            }
        }
    }

    public function testARendererOverrideInTheOptionsReceivesReadonlyNodes(): void
    {
        $definition = new ExtensionDefinition(
            'x.y',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'y'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'x.y',
                version: '1',
                fallback: [new Text('a')],
            ),
        );
        $options = new Options(
            extensions: [$definition],
            renderers: new Renderers([

                'x.y' => static fn (InlineExtension $node, RenderHost $host): OutputNode => new Element(
                    'u',
                    $host->attributes($node, AttributeMode::Block),
                    [$host->inlines($node->fallback ?? [])],
                ),
            ]),
        );

        self::assertSame('<p><u id="k">a</u></p>', Carve::render(":y[a]{#k}\n", $options));
    }

    public function testATypedCodeBlockRendererSeesPositionsAndWorksInADiff(): void
    {
        $lines = [];
        $options = new Options(codeBlockRenderer: static function (CodeBlock $node, string $html) use (&$lines): string {
            $lines[] = $node->pos?->startLine;

            return '<pre>' . $node->value . '</pre>';
        });

        self::assertSame("<p>before</p>\n<pre>x\n</pre>", Carve::render("before\n\n```php\nx\n```\n", $options));
        self::assertSame([3], $lines);

        $diff = Carve::renderDiff(Carve::parse("```php\nx\n```\n"), Carve::parse("y\n"), $options);
        // The diff escapes host HTML of a deleted block.
        self::assertStringContainsString('&lt;pre&gt;x', $diff);
    }

    public function testATypedExporterSeesThePositionsOfAParsedTree(): void
    {
        $lines = [];
        $definition = (new ExtensionDefinition(
            'carve.card',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'card'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [],
                name: 'carve.card',
                version: '1',
                fallback: [$claim->typedNode()],
            ),
        ))->withExporter(ExportTarget::Markdown, static function (BlockExtension $node, ExportHost $host) use (&$lines): string {
            $lines[] = $node->pos?->startLine;

            return "CARD\n";
        });
        $options = new Options(extensions: [$definition]);

        self::assertSame("Intro.\n\nCARD\n", Carve::writeTo('markdown', Carve::parse("Intro.\n\n::: card\nx\n:::\n", $options), $options));
        self::assertSame([3], $lines);
    }

    public function testATransformWhoseReturnTypeAdmitsBothFormsMayReturnAReadonlyNode(): void
    {
        $definition = new ExtensionDefinition(
            'x.y',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'y'),
            transform: static fn (Claim $claim): Node|InlineExtension => new InlineExtension(
                children: [],
                name: 'x.y',
                version: '1',
                fallback: [new Text('a')],
            ),
            renderer: static fn (InlineExtension $node, RenderHost $host): OutputNode => new Element(
                'i',
                [],
                [$host->inlines($node->fallback ?? [])],
            ),
        );

        self::assertSame('<p><i>a</i></p>', Carve::render(":y[b]\n", new Options(extensions: [$definition])));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function socialResolvers(): array
    {
        return [
            'extension only' => [false],
            'with a mention resolver' => [true],
        ];
    }

    #[DataProvider('socialResolvers')]
    public function testARenderWithALossCallsTheHostCallbacksOnce(bool $social): void
    {
        $calls = ['transform' => 0, 'render' => 0, 'mention' => 0];
        $definition = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'product'),
            transform: static function (Claim $claim) use (&$calls): InlineExtension {
                $calls['transform']++;

                return new InlineExtension(children: [], name: 'shop.product', version: '1', fallback: $claim->fallbackInlines());
            },
            renderer: static function (InlineExtension $node, RenderHost $host) use (&$calls): OutputNode {
                $calls['render']++;

                return new Element('b', [], [new OutputText('x')]);
            },
        );
        $resolver = static function () use (&$calls): ?string {
            $calls['mention']++;

            return null;
        };
        $options = $social
            ? new Options(extensions: [$definition], social: new Social(resolveMention: $resolver))
            : new Options(extensions: [$definition]);
        $source = ':product[x] [y](javascript:c)' . ($social ? ' @ann' : '') . "\n";
        $result = Carve::renderWithDiagnostics($source, $options);
        $typed = $calls;
        $calls = ['transform' => 0, 'render' => 0, 'mention' => 0];
        [$engineHtml, $calls] = EngineOracleFixture::load('TypedCallbacksTest/renders')[$social ? 'loss with a mention resolver' : 'loss'];

        self::assertSame($engineHtml, $result->html);
        self::assertCount(1, $result->diagnostics);
        self::assertSame($calls, $typed);
        self::assertSame(['transform' => 1, 'render' => 1, 'mention' => $social ? 1 : 0], $typed);
    }

    public function testAFailingRendererIsReportedWithoutAnotherCall(): void
    {
        $calls = ['transform' => 0, 'render' => 0];
        $definition = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'product'),
            transform: static function (Claim $claim) use (&$calls): InlineExtension {
                $calls['transform']++;

                return new InlineExtension(children: [], name: 'shop.product', version: '1', fallback: $claim->fallbackInlines());
            },
            renderer: static function (InlineExtension $node, RenderHost $host) use (&$calls): OutputNode {
                $calls['render']++;

                throw new RuntimeException('boom');
            },
        );
        $options = new Options(extensions: [$definition]);
        $result = Carve::renderWithDiagnostics("- a :product[x]\n", $options);
        $typed = $calls;
        $calls = ['transform' => 0, 'render' => 0];
        [$engineHtml, $engineDiagnostics, $calls] = EngineOracleFixture::load('TypedCallbacksTest/renders')['loss in a list'];

        self::assertSame(['transform' => 1, 'render' => 1], $typed);
        self::assertSame($calls, $typed);
        self::assertSame($engineHtml, $result->html);
        self::assertSame(
            $engineDiagnostics,
            array_map(static fn ($d): array => $d->jsonSerialize(), $result->diagnostics),
        );
        self::assertSame('extension-renderer-failed', $result->diagnostics[0]->code->value);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sourceOperations(): array
    {
        return [
            'render' => ['render'],
            'renderWithDiagnostics' => ['renderWithDiagnostics'],
            'parseWithDiagnostics' => ['parseWithDiagnostics'],
        ];
    }

    /**
     * The block claim keeps the div in its fallback, which holds a core inline extension the typed claims refuse, so
     * the engine path takes over after the transform ran (carve-php#6861).
     */
    #[DataProvider('sourceOperations')]
    public function testAClaimFallbackReusesTheTransformResults(string $operation): void
    {
        $calls = ['block' => 0, 'inline' => 0];
        $inline = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'product'),
            transform: static function (Claim $claim) use (&$calls): InlineExtension {
                $calls['inline']++;

                return new InlineExtension(children: [], name: 'shop.product', version: '1', fallback: $claim->fallbackInlines());
            },
            renderer: static fn (InlineExtension $node, RenderHost $host): OutputNode => new Element('i', [], [new OutputText('i')]),
        );
        $box = new ExtensionDefinition(
            'media.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $calls['block']++;

                return new BlockExtension(children: [], name: 'media.box', version: '1', fallback: [$claim->typedNode()]);
            },
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element('b', [], [new OutputText('x')]),
        );
        $options = new Options(extensions: [$inline, $box]);
        $source = "::: box\n:product[x]\n:::\n";
        $result = Carve::$operation($source, $options);
        $typed = $calls;
        $calls = ['block' => 0, 'inline' => 0];
        [$engine, $calls] = EngineOracleFixture::load('TypedCallbacksTest/renders')['claim fallback ' . $operation];

        self::assertSame(['block' => 1, 'inline' => 0], $typed);
        self::assertSame($calls, $typed);
        if ($operation === 'parseWithDiagnostics') {
            self::assertSame($engine, Carve::encodeTree($result->tree));
        } else {
            self::assertSame($engine, is_string($result) ? $result : $result->html);
        }
    }

    /**
     * The typed pass offers both outer divs before the inner one; the engine pass offers the inner one between them.
     */
    public function testAClaimFallbackReusesTheTransformResultsOfNestedClaims(): void
    {
        $calls = [];
        $inner = new ExtensionDefinition(
            'media.inner',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'inner'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $calls[] = 'inner';

                return new BlockExtension(children: [], name: 'media.inner', version: '1', fallback: []);
            },
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element('i', [], [new OutputText('i')]),
        );
        $outer = new ExtensionDefinition(
            'media.outer',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'outer'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $calls[] = 'outer';
                $node = $claim->typedNode();
                $refused = str_contains($claim->source->body, ':x[');

                return new BlockExtension(
                    children: !$refused && $node instanceof Div ? $node->children : [],
                    name: 'media.outer',
                    version: '1',
                    fallback: $refused ? [$node] : [],
                );
            },
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element(
                'o',
                [],
                [$host->blocks($node->children)],
            ),
        );
        $options = new Options(extensions: [$inner, $outer]);
        $source = ":::: outer\n::: inner\na\n:::\n::::\n\n:::: outer\n:x[b]\n::::\n";
        $html = Carve::render($source, $options);
        $typed = $calls;
        $calls = [];
        [$engineHtml, $calls] = EngineOracleFixture::load('TypedCallbacksTest/renders')['nested claims'];

        self::assertSame($engineHtml, $html);
        self::assertSame(['outer', 'outer', 'inner'], $typed);
        self::assertSame(['outer', 'inner', 'outer'], $calls);
    }

    /**
     * Two claims with the same body and different attributes, met in different orders by the two passes, each get
     * their own recorded result.
     */
    public function testAReplayedClaimIsTheSameClaimNotOnlyTheSameBody(): void
    {
        $calls = [];
        $item = new ExtensionDefinition(
            'media.item',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'item'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $node = $claim->typedNode();
                $id = $node instanceof Div ? (string)$node->attrs?->id : '';
                $calls[] = $id;

                return new BlockExtension(children: [new Paragraph([new Text($id)])], name: 'media.item', version: '1', fallback: []);
            },
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element(
                'i',
                [],
                [$host->blocks($node->children)],
            ),
        );
        $outer = new ExtensionDefinition(
            'media.outer',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'outer'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $node = $claim->typedNode();
                $calls[] = 'outer';

                return new BlockExtension(
                    children: $node instanceof Div ? $node->children : [],
                    name: 'media.outer',
                    version: '1',
                    fallback: [],
                );
            },
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element(
                'o',
                [],
                [$host->blocks($node->children)],
            ),
        );
        $refused = new ExtensionDefinition(
            'media.bad',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'bad'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $calls[] = 'bad';

                return new BlockExtension(children: [], name: 'media.bad', version: '1', fallback: [$claim->typedNode()]);
            },
            renderer: static fn (BlockExtension $node, RenderHost $host): OutputNode => new Element('b', [], [new OutputText('bad')]),
        );
        $options = new Options(extensions: [$item, $outer, $refused]);
        $source = ":::: outer\n{#inside}\n::: item\nx\n:::\n::::\n\n{#outside}\n::: item\nx\n:::\n\n::: bad\n:x[y]\n:::\n";
        $html = Carve::render($source, $options);
        $typed = $calls;
        $calls = [];
        [$engineHtml, $calls] = EngineOracleFixture::load('TypedCallbacksTest/renders')['claims in different orders'];

        self::assertSame($engineHtml, $html);
        self::assertStringContainsString('<o><i><p>inside</p></i></o>', $html);
        self::assertSame(['outer', 'outside', 'bad', 'inside'], $typed);
        self::assertSame(['outer', 'inside', 'outside', 'bad'], $calls);
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private static function inlineContent(Claim $claim): array
    {
        $core = $claim->typedNode();

        return $core instanceof InlineExtension ? $core->children : [];
    }
}
