<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyRenderView;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * C2-T-054, C2-A-188: the render view of a tree with no parse behind it, and of a parse the render options resolve
 * otherwise, resolved again on readonly nodes as the engine resolves a copy.
 */
final class UnparsedRenderViewTest extends TestCase
{
    /**
     * The clause cases whose source holds a use written as its spelling: the engine drops the position of that text
     * in a tree without a source, carve-js keeps it (see testASpelledUseKeepsItsPosition).
     *
     * @var array<string, true>
     */
    private const SPELLED = [
        'CC-2367' => true,
        'CC-2374' => true,
        'CC-2376' => true,
        'CC-2437' => true,
        'CC-2826' => true,
        'CC-3109' => true,
    ];

    public function testDecodedClauseCasesMatchTheEngineView(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() as $id => $case) {
            if (!is_string($case['input'] ?? null) || isset(self::SPELLED[$id])) {
                continue;
            }
            try {
                $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse($case['input'])));
                $expected = self::engineView($doc, null);
            } catch (Throwable) {
                continue;
            }
            $json = (new ReadonlyRenderView())->of($doc, null, null);
            if ($json === null) {
                continue;
            }
            $taken++;
            self::assertSame($expected, $json, (string)$id);
        }
        self::assertGreaterThan(2000, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        return [
            'a copy with a note' => ["{\$v}: X[^n]\n\nA {{ \$v }}.\n\n[^n]: N.\n", null],
            'a use in a heading' => ["{\$v}: Name\n\n# H {{ \$v }}\n\nSee [](#H-Name).\n", null],
            'lower heading ids' => ["# Ä Title\n\n## Ä Title\n", new Options(headingIds: HeadingIds::Lower)],
            'no heading ids' => ["# Title\n\n[x](#Title)\n", new Options(headingIds: HeadingIds::Off)],
            'a heading shift' => ["{\$h}: *x*\n\n# A {{ \$h }}\n", new Options(headingShift: 1)],
            'numbered captions' => ["| a |\n^ :foo: # One\n", new Options(symbols: ['foo' => 'Fig.'])],
        ];
    }

    #[DataProvider('documents')]
    public function testADecodedTreeIsResolvedAgain(string $source, ?Options $options): void
    {
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));

        $json = (new ReadonlyRenderView())->of($doc, $options, null);

        self::assertNotNull($json);
        self::assertSame(self::engineView($doc, $options), $json);
        self::assertSame($json, Carve::renderView($doc, $options)->json());
    }

    #[DataProvider('documents')]
    public function testAParseIsResolvedAgain(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);

        $json = (new ReadonlyRenderView())->of($doc, $options, null);

        self::assertNotNull($json);
        self::assertSame(self::engineView($doc, $options), $json);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: bool}>
     */
    public static function extensionDocuments(): array
    {
        $tabs = ":::: tabs\n::: tab \"One\"\nIn *a* tab.\n:::\n::::\n\n# After[^n]\n\n## Below\n\n[^n]: N.\n";
        $figure = "{#f .w}\n```mermaid\nA --> B\n```\n^ Figure #: A *diagram*\n\n# See </#f>\n";
        $mermaid = ['extensions' => ['carve.fencedRender.mermaid'], 'renderers' => ['carve.fencedRender.mermaid' => 'standard']];
        $renderedTabs = ['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => 'standard'], 'headingShift' => 1];

        return [
            'tabs' => [$tabs, ['extensions' => ['carve.tabs']], true],
            'tabs under a shift' => [$tabs, ['extensions' => ['carve.tabs'], 'headingShift' => 2], true],
            'rendered tabs under a shift' => [$tabs, $renderedTabs, true],
            // The decoded fence holds its caption apart from the extension node, which numbers it (C2-X-032): the engine's.
            'a rendered captioned fence' => [$figure, $mermaid, false],
        ];
    }

    /**
     * C2-X-032, C2-H-208: the claims run on the source as the render runs them, and a heading shift walks an extension
     * node through the one view a render visits.
     *
     * @param string $source
     * @param array<string, mixed> $map
     * @param bool $decoded
     */
    #[DataProvider('extensionDocuments')]
    public function testExtensionsKeepTheReadonlyView(string $source, array $map, bool $decoded): void
    {
        [$options, $host] = Opts::render($map);
        $engine = TreeEncoder::renderViewJson(Engine::renderView($source, $options ?? [], $host), $source);

        self::assertSame($engine, (new ReadonlyRenderView())->ofSource($source, $options, $host));
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse($source, Opts::of(Corpus::parseOptions($map)))));
        $json = (new ReadonlyRenderView())->of($doc, $options, $host);
        self::assertSame($decoded ? self::engineView($doc, $options, $host) : null, $json);
    }

    /**
     * C2-X-032: a claimed tab holds its heading both in the fallback the render walks and in a slot it does not; the
     * view resolves the fallback and leaves the slot copy as the parse wrote it.
     */
    public function testANodeTheClaimsShareAcrossTheWalkKeepsItsSlotCopyUnresolved(): void
    {
        $source = ":::: tabs\n::: tab \"One\"\n# In a tab\n:::\n::::\n";
        [$options, $host] = Opts::render(['extensions' => ['carve.tabs']]);
        $engine = TreeEncoder::renderViewJson(Engine::renderView($source, $options ?? [], $host), $source);

        self::assertSame($engine, (new ReadonlyRenderView())->ofSource($source, $options, $host));
        self::assertSame($engine, Carve::renderView($source, $options, $host)->json());
        self::assertSame(1, substr_count($engine, '"generatedId":"In-a-tab"'));
    }

    /**
     * C2-N-093: a use that is not expanded is written as its spelling at the use's range, in a decoded tree as in
     * source, as carve-js writes it.
     */
    public function testASpelledUseKeepsItsPosition(): void
    {
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse("a {{ \$v }} b\n")));

        $view = json_decode(Carve::renderView($doc)->json(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(
            [
                'pos' => [
                    'endColumn' => 11,
                    'endLine' => 1,
                    'endOffset' => 10,
                    'startColumn' => 3,
                    'startLine' => 1,
                    'startOffset' => 2,
                ], 'type' => 'text',
                'value' => '{{ $v }}',
            ],
            $view['children'][0]['children'][1],
        );
    }

    /**
     * An expanded include resolves its definitions per file (C2-N-053, C2-N-054): `[y][a]` of the including file does
     * not reach the definition of the included one.
     */
    public function testAnExpandedIncludeResolvesPerFile(): void
    {
        $options = new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
                "[a]: https://e.com\n\n[x][a]\n",
                $request->path,
            ),
        ));
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse("{{ inc.crv }}\n\n[y][a]\n", $options)));

        self::assertSame(self::engineView($doc, null), (new ReadonlyRenderView())->of($doc, null, null));
        self::assertSame(self::engineView($doc, null), Carve::renderView($doc)->json());
    }

    private static function engineView(Document $doc, ?Options $options, ?PhpRender $host = null): string
    {
        return TreeEncoder::renderViewJson(
            Engine::renderView(TypedSources::input($doc), $options ?? [], $host),
            TypedSources::origin($doc)?->source,
        );
    }
}
