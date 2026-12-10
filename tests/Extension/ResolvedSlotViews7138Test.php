<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7138 (ruled): a renderer-registered extension node has resolved slots and a fallback the render does not
 * resolve (C2-X-032) on every path, and one input gives one HTML whatever path it takes (C2-X-053). A source renders
 * as its parse, which resolves the fallback; the render keeps it as the parse left it.
 */
final class ResolvedSlotViews7138Test extends TestCase
{
    /**
     * @var string
     */
    private const DETAILS = "::: details \"T [k]\"\nsee [k]\n:::\n\n[k]: /url\n";

    /**
     * @var string
     */
    private const SPOILER = "A :spoiler[s [k]] word.\n\n[k]: /url\n";

    public function testTheTitleSlotOfARenderedNodeIsResolvedOnEveryPath(): void
    {
        [$options, $host] = Opts::render(['extensions' => ['carve.details'], 'renderers' => ['carve.details' => 'standard']]);
        foreach (self::inputs(self::DETAILS, ['carve.details']) as $name => $input) {
            $view = Carve::renderView($input(), $options, $host)->tree();
            $seen = Carve::decodeTree(self::transformView($input(), $options, $host), Opts::of(['extensions' => ['carve.details']]));

            self::assertSame('/url', self::titleHref($view), $name);
            self::assertSame('/url', self::titleHref($seen), $name);
        }
    }

    public function testASpoilerWritesTheLinkOnEveryPath(): void
    {
        [$options, $host] = Opts::render(['extensions' => ['carve.spoiler'], 'renderers' => ['carve.spoiler' => 'standard']]);
        $expected = '<p>A <span class="spoiler">s <a href="/url">k</a></span> word.</p>';
        foreach (self::inputs(self::SPOILER, ['carve.spoiler']) as $name => $input) {
            $engineInput = is_string($input()) ? $input() : TypedSources::input($input());

            self::assertSame($expected, rtrim(Carve::render($input(), $options, $host)), $name);
            self::assertSame($expected, rtrim(Carve::renderWithDocumentTransforms($input(), [], $options, $host)->html), $name);
            self::assertSame($expected, rtrim(Engine::render($engineInput, $options ?? [], $host)), $name);
        }
    }

    /**
     * A parse shares a node between the title slot of a tab and its fallback: resolving the slot leaves the fallback of
     * the tab, which no render walks, as the parse left it.
     */
    public function testASlotResolvedAgainLeavesASharedFallbackNode(): void
    {
        $source = ":::: tabs\n::: tab \"One [k]\"\nbody [k]\n:::\n::::\n\n[k]: /url\n";
        [$options, $host] = Opts::render(['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => 'standard']]);
        $tree = Carve::parse($source, Opts::of(['extensions' => ['carve.tabs']]));

        self::assertSame(self::engineView($tree, $options, $host), Carve::renderView($tree, $options, $host)->json());
    }

    /**
     * @return array<string, array{string, array<string>, array<string, mixed>}>
     */
    public static function shapes(): array
    {
        $defs = "\n*[HTML]: Hyper\n\n[k]: /url \"t\"\n\n[^n]: The note.\n";
        $rendered = static fn (array $names): array => ['extensions' => $names, 'renderers' => array_fill_keys($names, 'standard')];
        $spoilers = ['carve.spoiler', 'carve.spoilerBlock'];
        $details = ['carve.details'];

        return [
            'details, no renderer' => ["::: details \"T [k]\"\nsee [k] HTML\n:::\n" . $defs, $details, ['extensions' => $details]],
            'details' => ["::: details \"T [t][k] x[^n]\"\nsee ![a][k]\n:::\n" . $defs, $details, $rendered($details)],
            'spoiler block' => ["::: spoiler \"T [k]\"\nsee HTML [k]\n:::\n" . $defs, $spoilers, $rendered($spoilers)],
            'tabs' => [":::: tabs\n::: tab \"One [k]\"\nbody x[^n]\n:::\n::::\n" . $defs, ['carve.tabs'], $rendered(['carve.tabs'])],
            'inline spoiler' => ["A :spoiler[s [k] HTML] word.\n" . $defs, $spoilers, $rendered($spoilers)],
            'details in a quote' => ["> ::: details \"Q [k]\"\n> in [k]\n> :::\n" . $defs, ['carve.details'], $rendered(['carve.details'])],
            'unclaimed inline extension' => ["See :foo[see [k]] and HTML.\n" . $defs, $details, $rendered($details)],
            'shifted details' => ["::: details \"T [k]\"\nsee [k]\n:::\n" . $defs, $details, $rendered($details) + ['headingShift' => 1]],
        ];
    }

    /**
     * The typed paths hand over the engine's views and write its HTML, and a source gives the views of its parse.
     *
     * @param string $source
     * @param array<string> $extensions
     * @param array<string, mixed> $map
     */
    #[DataProvider('shapes')]
    public function testEveryPathAgreesWithTheEngine(string $source, array $extensions, array $map): void
    {
        [$options, $host] = Opts::render($map);
        $views = [];
        $html = [];
        foreach (self::inputs($source, $extensions) as $name => $input) {
            $engineInput = is_string($input()) ? $input() : TypedSources::input($input());
            $view = Carve::renderView($input(), $options, $host)->json();
            $html[$name] = Carve::render($input(), $options, $host);

            self::assertSame(self::engineView($input(), $options, $host), $view, $name);
            $seen = self::transformView($input(), $options, $host);
            self::assertSame(self::engineTransformView($engineInput, $options, $host), $seen, $name);
            self::assertSame(Engine::render($engineInput, $options ?? [], $host), $html[$name], $name);
            $views[$name] = (string)preg_replace('/,?"pos":\{[^{}]*\}/', '', $view);
        }

        self::assertSame($views['parse'], $views['source']);
        self::assertSame($html['parse'], $html['source']);
    }

    /**
     * @param string $source
     * @param array<string> $extensions
     *
     * @return array<string, \Closure(): (\MarkupCarve\Carve\Ast\Generated\Document|string)>
     */
    private static function inputs(string $source, array $extensions): array
    {
        $parse = Opts::of(['extensions' => $extensions]);

        return [
            'source' => static fn (): string => $source,
            'parse' => static fn (): Document => Carve::parse($source, $parse),
            'decoded' => static fn (): Document => Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $parse)), $parse),
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $input
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     */
    private static function engineView(Document|string $input, ?Options $options, ?PhpRender $host): string
    {
        $engineInput = is_string($input) ? $input : TypedSources::input($input);
        $source = is_string($input) ? $input : TypedSources::origin($input)?->source;

        return TreeEncoder::renderViewJson(Engine::renderView($engineInput, $options ?? [], $host), $source);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $input
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     */
    private static function transformView(Document|string $input, ?Options $options, ?PhpRender $host): string
    {
        $seen = '';
        Carve::renderWithDocumentTransforms($input, [self::reader($seen)], $options, $host);

        return $seen;
    }

    /**
     * @param \MarkupCarve\Carve\Node|string $input
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     */
    private static function engineTransformView(Node|string $input, ?Options $options, ?PhpRender $host): string
    {
        $seen = '';
        Engine::renderWithDocumentTransforms($input, [self::reader($seen)], $options ?? [], $host);

        return $seen;
    }

    private static function reader(string &$seen): DocumentTransform
    {
        return new DocumentTransform('read', static function (Document $view) use (&$seen): Document {
            $seen = Carve::encodeTree($view);

            return $view;
        });
    }

    /**
     * The href of the link in the `title` slot of the first block.
     */
    private static function titleHref(Document $tree): ?string
    {
        $node = $tree->children[0] ?? null;
        $title = $node instanceof BlockExtension ? $node->slots->items['title'] ?? [] : [];
        foreach ($title as $inline) {
            if ($inline instanceof Link) {
                return $inline->href;
            }
        }

        return null;
    }
}
