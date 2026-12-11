<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Layout\CarveLayoutError;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutReader;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\OutputWriter;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\Test\Support\DependencyArrays;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicApiTest extends TestCase
{
    /**
     * @var string
     */
    private const EMBED = "Watch:\n\n```embed\nhttps://youtu.be/abc\n```\n";

    public function testLintUsesTheRenderedHeadingIdPolicyForFragmentLinks(): void
    {
        $source = "= Alpha\n\nSee [a](#alpha).\n";

        $this->assertSame([], array_map(static fn ($entry): string => $entry->code->value, Carve::lint(
            $source,
            Opts::of(['headingIds' => 'lower']),
        )));
        $this->assertSame([], array_map(static fn ($entry): string => $entry->code->value, Carve::lint(
            $source,
            Opts::of(['headingIds' => 'ascii-lower']),
        )));

        $default = Carve::lint($source);
        $this->assertSame(['broken-fragment-link'], array_map(static fn ($entry): string => $entry->code->value, $default));
        $this->assertStringContainsString('the id "Alpha" differs only in case', $default[0]->message);

        $this->assertSame(
            ['broken-fragment-link'],
            array_map(static fn ($entry): string => $entry->code->value, Carve::lint($source, Opts::of(['headingIds' => 'off']))),
        );
    }

    public function testParseAndRenderTakeSourceOrTree(): void
    {
        $tree = Carve::parse("# T\n\n[T][]\n", Opts::of(['headingIds' => 'lower']));
        $this->assertSame('document', $tree->type()->value);
        $want = "<h1 id=\"t\">T</h1>\n<p><a href=\"#t\">T</a></p>";
        $this->assertSame($want, Carve::render("# T\n\n[T][]\n", ...Opts::render(['headingIds' => 'lower', 'sections' => false])));
        $this->assertSame($want, Carve::render(Opts::doc($tree), ...Opts::render(['headingIds' => 'lower', 'sections' => false])));
        $decoded = Carve::decodeTree(Carve::encodeTree($tree));
        $this->assertSame($want, Carve::render(Opts::doc($decoded), ...Opts::render(['headingIds' => 'lower', 'sections' => false])));
        $array = json_decode(Carve::encodeTree(Carve::parse("# T\n\n[T][]\n")), true);
        $this->assertIsArray($array);
        $this->assertSame($want, Carve::render(Opts::doc($array), ...Opts::render(['headingIds' => 'lower', 'sections' => false])));
    }

    public function testRenderOfAParsedTreeKeepsSourceLinesAndLeavesTheTreeAlone(): void
    {
        $tree = Carve::parse("a\n\nb\n");
        $before = Carve::encodeTree($tree);
        $want = "<p data-source-line=\"1\">a</p>\n<p data-source-line=\"3\">b</p>";
        $this->assertSame($want, Carve::render(Opts::doc($tree), ...Opts::render(['sourceLines' => true])));
        $this->assertSame($before, Carve::encodeTree($tree));
    }

    public function testRenderWithDiagnosticsOfSourceAndTree(): void
    {
        $result = Carve::renderWithDiagnostics('{{ a.crv }}');
        $this->assertSame(['include-no-resolver', 'include-unresolved'], $result->codes());
        $this->assertSame(['parse', 'render-loss'], array_map(static fn ($d) => $d->channel->value, $result->diagnostics));

        $tree = Carve::parse('{{ a.crv }}');
        $this->assertSame(['include-unresolved'], Carve::renderWithDiagnostics(Opts::doc($tree))->codes());
    }

    public function testStrictLossesOnATree(): void
    {
        $this->expectException(CarveRenderError::class);
        Carve::render(Carve::parse('{{ a.crv }}'), ...Opts::render(['strictLosses' => true]));
    }

    public function testParseWithDiagnosticsAndLayout(): void
    {
        $parsed = Carve::parseWithDiagnostics("{#a}\nx\n\n{#a}\ny\n");
        $this->assertSame(['duplicate-id'], $parsed->codes());
        $layout = Carve::parseWithLayout("- a\n");
        $this->assertSame('document', $layout->tree->type()->value);
        $this->assertInstanceOf(Layout::class, $layout->layout);
        $json = json_encode($layout->layout);
        $this->assertIsString($json);
        $this->assertSame(
            "- a\n",
            Carve::write($layout->tree, null, (new LayoutReader())->fromJson($json)),
            'C2-W-001: LayoutReader reads the sidecar JSON that write checks',
        );
    }

    public function testLintFormatAndWrite(): void
    {
        $this->assertSame(['duplicate-id'], array_map(static fn ($d) => $d->code->value, Carve::lint("{#a}\nx\n\n{#a}\ny\n")));
        $this->assertSame("a\nb\n", Carve::format("a  \nb\n"));
        $this->assertSame([], Carve::formatWithDiagnostics("a\n")->diagnostics);
        $tree = Carve::parse("| a |\n|---|\n| 1 |\n");
        $this->assertSame(Carve::write(Opts::doc(json_decode(Carve::encodeTree($tree), true))), Carve::write(Opts::doc($tree)));
        $this->assertSame([], Carve::writeWithDiagnostics(Opts::doc($tree))->diagnostics);
    }

    public function testImportDocument(): void
    {
        $result = Carve::importDocument('<p>Hi <em>there</em></p>', ...Opts::import(['from' => 'html']));
        $this->assertSame("Hi /there/\n", $result->source);
        $this->assertSame($result->source, Carve::importDocument('<p>Hi <em>there</em></p>')->source);
    }

    public function testEnvelopeRoundTrip(): void
    {
        $tree = Carve::parse("a\n");
        $envelope = json_decode(Carve::encodeEnvelope($tree), true);
        $this->assertIsArray($envelope);
        $this->assertSame('3.0', $envelope['astVersion']);
        $this->assertEquals(json_decode(Carve::encodeTree($tree), true), $envelope['document']);
        $this->assertSame(Carve::encodeTree($tree), Carve::encodeTree(Carve::decodeTree(Carve::encodeEnvelope($tree))));
        Carve::validateTree(Opts::treeInput($tree));
        Carve::validateTree(Opts::treeInput(['type' => 'document', 'astVersion' => '3.0', 'children' => []]));
        $this->expectException(CarveTreeError::class);
        Carve::validateTree(Opts::treeInput(['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'nope']]]));
    }

    public function testIncludeResolverAndDependencies(): void
    {
        $dir = sys_get_temp_dir() . '/carve-api-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/part.crv', "Part *one*.\n");
        $source = "{{ part.crv }}\n\n{{ missing.crv }}\n";

        $resolver = FileResolver::forRoot($dir);
        $this->assertInstanceOf(IncludeResolver::class, $resolver);
        $this->assertStringContainsString('<strong>one</strong>', Carve::render($source, ...Opts::render(['includes' => $resolver])));
        $this->assertStringContainsString(
            '<strong>one</strong>',
            Carve::render($source, ...Opts::render(['includes' => ['resolver' => $resolver]])),
        );

        $want = [
            ['path' => 'part.crv', 'from' => null, 'file' => 'part.crv', 'read' => true],
            ['path' => 'missing.crv', 'from' => null, 'file' => null, 'read' => false],
        ];
        $this->assertSame($want, DependencyArrays::of(Carve::includeDependencies($source, Opts::of(['includes' => $resolver]))));
        $parsed = Carve::parse($source, Opts::of(['includes' => $resolver]));
        $this->assertSame($want, DependencyArrays::of(Carve::includeDependencies($parsed)));

        $host = new class implements IncludeResolver {
            public function resolve(IncludeRequest $request): IncludeResponse
            {
                return new IncludeResponse('From ' . $request->path . "\n", 'mem:' . $request->path);
            }
        };
        $this->assertSame('<p>From x.crv</p>', Carve::render('{{ x.crv }}', ...Opts::render(['includes' => $host])));
    }

    public function testExtensionProviderRegistersAMediaEmbed(): void
    {
        $embed = self::embed();
        $want = "<p>Watch:</p>\n<video src=\"https://youtu.be/abc\"></video>";
        $this->assertSame($want, Carve::render(Opts::doc(self::EMBED), ...Opts::render(['extensions' => [$embed]])));
        $tree = Carve::parse(self::EMBED, Opts::of(['extensions' => [$embed]]));
        $this->assertSame($want, Carve::render(Opts::doc($tree), ...Opts::render(['extensions' => [$embed]])));
        $decoded = Carve::decodeTree(Carve::encodeTree($tree), ...Opts::tree(['extensions' => [$embed]]));
        $this->assertSame($want, Carve::render(Opts::doc($decoded), ...Opts::render(['extensions' => [$embed]])));
        // Without the renderer the fallback, the core code block, is written.
        $this->assertStringContainsString('<code class="language-embed">', Carve::render(Opts::doc($tree)));
        $this->assertSame(self::EMBED, Carve::write(Opts::doc($tree), Opts::of(['extensions' => [$embed]])));
        $this->assertSame(self::EMBED, Carve::format(self::EMBED, Opts::of(['extensions' => [$embed]])));
        $this->assertSame([], Carve::lint(self::EMBED, Opts::of(['extensions' => [$embed]])));
        $this->assertStringContainsString('<input type="radio"', Carve::render(
            ":::: tabs\n::: tab \"A\"\nx\n:::\n::::\n",
            ...Opts::render(['extensions' => [Tabs::bundle(TabsMode::Css)]]),
        ));
    }

    public function testARequiredExtensionIsReadWhenItsVersionIsRegistered(): void
    {
        $embed = self::embed();
        $tree = json_decode(Carve::encodeTree(Carve::parse(self::EMBED, Opts::of(['extensions' => [$embed]]))), true);
        $this->assertIsArray($tree);
        $tree['extensions'][0]['required'] = true;
        $json = (string)json_encode($tree);
        $want = "<p>Watch:</p>\n<video src=\"https://youtu.be/abc\"></video>";
        $this->assertSame(
            $want,
            Carve::render(Carve::decodeTree($json, ...Opts::tree(['extensions' => [$embed]])), ...Opts::render(['extensions' => [$embed]])),
        );
        Carve::validateTree(Opts::treeInput($tree), ...Opts::tree(['extensions' => [$embed]]));
        $this->assertSame(
            $want,
            Carve::render(Carve::decodeTree($json, new Options(extensions: [$embed])), new Options(extensions: [$embed])),
        );
        $this->expectException(CarveTreeError::class);
        Carve::decodeTree($json);
    }

    public function testEveryParseResultKeepsItsSourceForLaterCalls(): void
    {
        $want = "<p data-source-line=\"1\">a</p>\n<p data-source-line=\"3\">b</p>";
        $this->assertSame($want, Carve::render(Carve::parseWithDiagnostics("a\n\nb\n")->tree, ...Opts::render(['sourceLines' => true])));
        $this->assertSame($want, Carve::render(Carve::parseWithLayout("a\n\nb\n")->tree, ...Opts::render(['sourceLines' => true])));
        $this->assertSame(Carve::encodeTree(Carve::parse("a\n")), Carve::encodeTree(Carve::parseWithDiagnostics("a\n")->tree));
    }

    public function testWriterRegistry(): void
    {
        $registry = Carve::writers();
        $this->assertSame(['html', 'carve', 'markdown', 'plain', 'ansi'], $registry->targets());
        $tree = Carve::parse("Some *x*\n");
        $this->assertSame('<p>Some <strong>x</strong></p>', Carve::writeTo('html', $tree));
        $this->assertSame("Some *x*\n", Carve::writeTo('carve', $tree));

        $stub = new class implements OutputWriter {
            public function target(): string
            {
                return 'text';
            }

            public function write(Document $tree, ?Options $options = null): string
            {
                $upper = $options?->profile === RenderProfile::Minimal;
                $text = $tree->type()->value . ':' . count($tree->children);

                return $upper ? strtoupper($text) : $text;
            }
        };
        $registry->register($stub);
        $this->assertSame(['html', 'carve', 'markdown', 'plain', 'ansi', 'text'], $registry->targets());
        $this->assertTrue($registry->has('text'));
        $this->assertSame('DOCUMENT:1', Carve::writeTo('text', $tree, new Options(profile: RenderProfile::Minimal), $registry));
        $this->assertSame('document:1', (new WriterRegistry([$stub]))->write('text', $tree));
        $this->assertFalse(Carve::writers()->has('text'));

        $this->assertSame("Some **x**\n", Carve::writeTo('markdown', $tree));
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('unknown output target pdf; known targets: html, carve, markdown, plain, ansi');
        Carve::writeTo('pdf', $tree);
    }

    /**
     * @return array<string, array{\Closure(): mixed, class-string<\Throwable>}>
     */
    public static function refusals(): array
    {
        return [
            'unknown option' => [static fn () => Carve::parse('a', Opts::of(['nope' => true])), CarveOptionError::class],
            'render option on parse' => [static fn () => Carve::parse('a', Opts::of(['sections' => false])), CarveOptionError::class],
            'bad boolean' => [static fn () => Carve::render('a', ...Opts::render(['sections' => 'no'])), CarveOptionError::class],
            'bad enum' => [static fn () => Carve::render('a', ...Opts::render(['profile' => 'huge'])), CarveOptionError::class],
            'bad extensions' => [static fn () => Carve::render('a', ...Opts::render(['extensions' => ['x']])), CarveOptionError::class],
            'bad includes' => [static fn () => Carve::render('a', ...Opts::render(['includes' => 'dir'])), CarveOptionError::class],
            'relative root' => [static fn () => FileResolver::forRoot('rel'), CarveOptionError::class],
            'lint rule' => [static fn () => Carve::lint('a', Opts::of(['rules' => ['nope' => 'on']])), CarveOptionError::class],
            'import format' => [
                static fn () => Carve::importDocument('<p>a</p>', ...Opts::import(['from' => 'rst'])),
                CarveOptionError::class,
            ],
            'decode option' => [static fn () => Carve::decodeTree('{}', ...Opts::tree(['sections' => true])), CarveOptionError::class],
            'profile length' => [
                static fn () => Carve::render(
                    str_repeat('a', 100001),
                    ...Opts::render(['profile' => 'comment']),
                ), CarveInputError::class,
            ],
            'strict losses' => [
                static fn () => Carve::render(
                    '{{ a.crv }}',
                    ...Opts::render(['strictLosses' => true]),
                ), CarveRenderError::class,
            ],
            'not JSON' => [static fn () => Carve::decodeTree('{'), CarveTreeError::class],
            'bad tree' => [static fn () => Carve::render(Opts::doc(['type' => 'nope'])), CarveTreeError::class],
            'bad layout' => [static fn () => (new LayoutReader())->fromJson('{'), CarveLayoutError::class],
            'unspellable' => [
                static fn () => Carve::write(Opts::document([
                    'type' => 'document',
                    'astVersion' => '3.0',
                    'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x', 'dir' => 'rtl']]]],
                ])),
                CarveWriteError::class,
            ],
        ];
    }

    /**
     * @param \Closure(): mixed $call
     * @param class-string<\Throwable> $error
     *
     * @return void
     */
    #[DataProvider('refusals')]
    public function testEveryRefusalIsATypedCarveException(Closure $call, string $error): void
    {
        try {
            $call();
            $this->fail('no error thrown');
        } catch (CarveException $e) {
            $this->assertInstanceOf($error, $e);
        }
    }

    public function testEveryPublicErrorImplementsTheMarker(): void
    {
        $errors = [
            CarveOptionError::class,
            CarveInputError::class,
            CarveRenderError::class,
            CarveWriteError::class,
            CarveTreeError::class,
            CarveLayoutError::class,
            ImportInputError::class,
        ];
        foreach ($errors as $class) {
            $this->assertTrue(is_subclass_of($class, CarveException::class), $class);
        }
    }

    private static function embed(): ExtensionProvider
    {
        return new class implements ExtensionProvider {
            public function definitions(): array
            {
                return [
                    new ExtensionDefinition(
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
                        renderer: static function (BlockExtension $node, RenderHost $host): OutputNode {
                            $props = json_decode($node->props->json ?? '{}', true);
                            $url = is_array($props) && is_string($props['url'] ?? null) ? $props['url'] : '';

                            // C2-X-084 refuses `iframe`: the embed is a `video` element.
                            return new Element('video', [new Attribute('src', $url)]);
                        },
                    ),
                ];
            }
        };
    }
}
