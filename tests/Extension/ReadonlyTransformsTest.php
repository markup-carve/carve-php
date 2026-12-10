<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReadonlyTransformsTest extends TestCase
{
    public function testAReadonlyTransformRendersOnReadonlyNodes(): void
    {
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
            ...$view->children,
            new Paragraph([new Text('After.')]),
        ]));

        $result = (new ReadonlyTransforms())->of("# A\n\nText.\n", [$append], null, null);

        self::assertNotNull($result);
        self::assertSame(
            EngineOracleFixture::load('ReadonlyTransformsTest/renders')['append'],
            $result->html,
        );
    }

    public function testAChangedViewDerivesItsHeadingIdsAgain(): void
    {
        $first = new DocumentTransform('first', static fn (Document $view): Document => $view->withChildren([
            new Heading([new Text('A')], 1),
            ...$view->children,
        ]));

        $html = Carve::renderWithDocumentTransforms("# A\n", [$first])->html;

        self::assertStringContainsString('<section id="A">', $html);
        self::assertStringContainsString('<section id="A-2">', $html);
    }

    /**
     * A node the readonly renderer cannot resolve again sends the render to the engine path after the transform ran;
     * the engine path uses what it gave instead of calling it again.
     */
    public function testATransformRunsOnceWhenTheRenderFallsBack(): void
    {
        $calls = 0;
        $define = new DocumentTransform('define', static function (Document $view) use (&$calls): Document {
            $calls++;

            return $view->withChildren([...$view->children, new LinkReferenceDefinition('/x', 'x', 'link')]);
        });
        $note = new DocumentTransform('note', static function (Document $view) use (&$calls): Document {
            $calls++;

            return $view->withChildren([...$view->children, new Footnote([new Paragraph([new Text('N.')])], 'n', 'note')]);
        });
        $failing = new DocumentTransform('failing', static function () use (&$calls): Document {
            $calls++;

            throw new RuntimeException('boom');
        });

        $result = Carve::renderWithDocumentTransforms("Hello [x][].\n", [$failing, $define, $note]);

        self::assertSame(3, $calls);
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['fallback after a failing transform'];
        self::assertSame($expected['html'], $result->html);
        self::assertSame($expected['codes'], $result->codes());
        self::assertStringContainsString('<a href="/x">x</a>', $result->html);
    }

    public function testARegisteredReadonlyTransformRunsOnce(): void
    {
        $calls = 0;
        $define = static function (Document $view) use (&$calls): Document {
            $calls++;

            return $view->withChildren([...$view->children, new LinkReferenceDefinition('/x', 'x', 'link')]);
        };
        $definition = new ExtensionDefinition('host.define', '1', documentTransform: $define);
        $options = new Options(extensions: [$definition]);

        $result = Carve::renderWithDocumentTransforms("Hello [x][].\n", [], $options);

        self::assertSame(1, $calls);
        self::assertSame(
            EngineOracleFixture::load('ReadonlyTransformsTest/renders')['registered transform'],
            $result->html,
        );
    }

    /**
     * C2-X-053: the transforms get the render view, and a view they leave as it was renders as
     * `renderWithDiagnostics()` renders the source; a parse entry then names no node (C2-X-055).
     */
    #[DataProvider('renderViews')]
    public function testTheRenderViewOfASourceTakesTheReadonlyPath(string $source, ?Options $options): void
    {
        $seen = [];
        $read = new DocumentTransform('read', static function (Document $view) use (&$seen): Document {
            $seen[] = Carve::encodeTree($view);

            return $view;
        });
        $failing = new DocumentTransform('failing', static fn (): Document => throw new RuntimeException('boom'));

        $result = (new ReadonlyTransforms())->of($source, [$failing, $read], $options, null);
        $readonlySeen = $seen;
        $seen = [];
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['render view ' . $this->dataName()];
        $seen = $expected['seen'];

        self::assertNotNull($result);
        self::assertSame($seen, $readonlySeen);
        self::assertSame($expected['html'], $result->html);
        self::assertSame($expected['diagnostics'], self::encoded($result->diagnostics));
        self::assertSame($expected['suppressedDiagnostics'], $result->suppressedDiagnostics);
    }

    /**
     * A view the readonly path does not build (a heading shift meeting an extension) takes the engine path after the
     * typed parse ran the claims: the engine replays them.
     */
    public function testAHostClaimRunsOnceWhenTheViewTakesTheEnginePath(): void
    {
        $calls = 0;
        $definition = new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(ClaimForm::Inline, 'product'),
            transform: static function (Claim $claim) use (&$calls): InlineExtension {
                $calls++;

                return new InlineExtension(children: [], name: 'shop.product', version: '1', fallback: $claim->fallbackInlines());
            },
        );
        $options = new Options(extensions: [$definition], headingShift: 1);
        $noop = new DocumentTransform('noop', static fn (Document $view): Document => $view);

        $result = Carve::renderWithDocumentTransforms("= A\n\nSee :product[x].\n", [$noop], $options);
        $typed = $calls;
        $calls = 0;
        [$expected, $calls] = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['host claim on the engine path'];

        self::assertSame(1, $typed);
        self::assertSame($calls, $typed);
        self::assertSame($expected, $result->html);
    }

    /**
     * A changed view with an expanded include takes the engine path after the typed parse asked the resolver: the
     * engine gets the answer it gave.
     */
    public function testAnIncludeResolverIsAskedOnceWhenAChangedViewTakesTheEnginePath(): void
    {
        $calls = 0;
        $options = new Options(includes: new Includes(
            resolver: static function (IncludeRequest $request) use (&$calls): IncludeResponse {
                $calls++;

                return new IncludeResponse("Included.\n", $request->path);
            },
        ));
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
            ...$view->children,
            new Paragraph([new Text('After.')]),
        ]));

        $result = Carve::renderWithDocumentTransforms("A\n\n{{ x.crv }}\n", [$append], $options);
        $typed = $calls;
        $calls = 0;
        [$expected, $calls] = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['include resolver on the engine path'];

        self::assertSame(1, $typed);
        self::assertSame($calls, $typed);
        self::assertSame($expected, $result->html);
    }

    /**
     * @return array<string, array{\Closure(): \MarkupCarve\Carve\Ast\Generated\Document, \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function resolvedAgainTrees(): array
    {
        $source = "# Intro\n\nSee [](#intro) and :a:[^n].\n\n[^n]: Note.\n";

        return [
            'a decoded tree' => [static fn (): Document => Carve::decodeTree(Carve::encodeTree(Carve::parse($source))), null],
            'a parse with other heading ids' => [
                static fn (): Document => Carve::parse($source),
                new Options(headingIds: HeadingIds::Lower),
            ],
            'a parse with symbols' => [static fn (): Document => Carve::parse($source), new Options(symbols: ['a' => 'A'])],
        ];
    }

    /**
     * C2-X-053: a tree the render resolves again hands the transforms the view `renderView()` serves, and an unchanged
     * view renders as `renderWithDiagnostics()` renders the tree.
     *
     * @param \Closure(): \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    #[DataProvider('resolvedAgainTrees')]
    public function testATreeResolvedAgainHandsOverItsRenderView(Closure $tree, ?Options $options): void
    {
        $seen = [];
        $read = new DocumentTransform('read', static function (Document $view) use (&$seen): Document {
            $seen[] = Carve::encodeTree($view);

            return $view;
        });

        $result = (new ReadonlyTransforms())->of($tree(), [$read], $options, null);
        $readonlySeen = $seen;
        $seen = [];
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['resolved again ' . $this->dataName()];
        $seen = $expected['seen'];

        self::assertNotNull($result);
        self::assertSame($seen, $readonlySeen);
        self::assertSame($expected['html'], $result->html);
        self::assertSame($expected['diagnostics'], self::encoded($result->diagnostics));
    }

    /**
     * C2-H-208: a `parse()` result rendered with a heading shift hands the transforms the shifted view.
     */
    public function testATreeRenderedWithAHeadingShiftHandsOverTheShiftedView(): void
    {
        $levels = [];
        $bump = new DocumentTransform('bump', static function (Document $view) use (&$levels): Document {
            $heading = $view->children[0];
            self::assertInstanceOf(Heading::class, $heading);
            $levels[] = $heading->level;

            return $view->withChildren([$heading->withLevel($heading->level + 1), ...array_slice($view->children, 1)]);
        });
        $doc = Carve::parse("= A\n\nText.\n");
        $options = new Options(headingShift: 1);

        $result = Carve::renderWithDocumentTransforms($doc, [$bump], $options);
        [$expected, $levels] = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['heading shift'];

        self::assertIsString($expected);
        self::assertSame([2, 2], $levels);
        self::assertSame($expected, $result->html);
    }

    /**
     * C2-X-058: the citations transform of the standard `carve.cite` runs on readonly nodes (CC-2961).
     */
    public function testTheStandardCitationsTakeTheReadonlyPath(): void
    {
        $source = "*[doe]: exp\n\nSee :cite[doe] and^[a note :cite[roe]].\n\n::: references\n:: doe\n: Doe.\n\n:: roe\n: Roe.\n:::\n";
        [$options, $host] = Opts::render(['extensions' => ['carve.cite'], 'renderers' => ['carve.cite' => 'standard']]);

        $result = (new ReadonlyTransforms())->of($source, [], $options, $host);
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['standard citations'];

        self::assertNotNull($result);
        self::assertSame($expected, $result->html);
        self::assertStringContainsString('<li id="ref-roe">Roe.</li>', $result->html);
    }

    public function testWithoutATransformAParseEntryKeepsItsPath(): void
    {
        $result = (new ReadonlyTransforms())->of("::: |#\n", [], null, null);
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['parse entry without a transform'];

        self::assertNotNull($result);
        self::assertSame('/children/0', $result->diagnostics[0]->path);
        self::assertSame($expected, self::encoded($result->diagnostics));
    }

    /**
     * @return array<string, array{string, \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function renderViews(): array
    {
        $files = ['p.crv' => "= Included\n\nOne [^n].\n\n[^n]: Note.\n"];
        $includes = new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        );

        return [
            'a parse entry' => ["::: |#\n", null],
            'a heading shift' => ["= A\n\n== B\n", new Options(headingShift: 1)],
            'a profile without headings' => ["= A\n\n> > x\n", new Options(profile: RenderProfile::Comment)],
            'a snippet use' => ["{\$v}: X\n\n{{ \$v }} and {{ \$w }}\n", null],
            'a snippet use in a heading' => ["{\$v}: 2.4.0\n\n= Upgrade {{ \$v }}\n\nSee [[#Upgrade-2-4-0]].\n", null],
            'a snippet copy with a note' => ["{\$s}: [^n]\n\n{{ \$s }} and {{ \$s }}.\n\n[^n]: Note\n", null],
            'a snippet copy under roundtrip' => ["{\$v}: X\n\nA {{ \$v }}\n", new Options(roundtrip: true)],
            'a one-element snippet copy under roundtrip' => ["{\$v}: *X*\n\nA {{ \$v }} [{{ \$v }}](/u)\n", new Options(roundtrip: true)],
            'a shifted snippet heading' => ["{\$v}: B\n\n= A {{ \$v }}\n", new Options(headingShift: 1)],
            'an include' => ["Before.\n\n{{ p.crv }}\n", new Options(includes: $includes)],
            'a claimed extension' => [
                ":::: tabs\n::: tab \"A\"\nBody.\n:::\n::::\n",
                new Options(extensions: [...Standard::definitions('carve.tabs') ?? []]),
            ],
        ];
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function decodedExtensionTrees(): array
    {
        $defs = "\n*[HTML]: Hyper\n\n[k]: /url\n\n[^n]: The note.\n\n# Inner\n";

        return [
            'details, fallback walked' => [
                "::: details \"T HTML\"\nuses HTML, [k] and x[^n]\n\n# Inner\n:::\n" . $defs,
                ['extensions' => ['carve.details']],
            ],
            'details, slots walked' => [
                "::: details \"T HTML\"\nuses HTML, [k] and x[^n]\n\n# Inner\n:::\n" . $defs,
                ['extensions' => ['carve.details'], 'renderers' => ['carve.details' => 'standard']],
            ],
            'tabs in a quote' => [
                "> ::: tabs\n> ::: tab \"One HTML\"\n> x[^n] HTML\n> :::\n> :::\n" . $defs,
                ['extensions' => ['carve.tabs']],
            ],
            'list table' => ["::: list-table\n- - HTML\n  - [k] x[^n]\n:::\n" . $defs, ['extensions' => ['carve.listTable']]],
        ];
    }

    /**
     * C2-X-032: the render view of a decoded tree resolves the one view of each extension node the render walks; the
     * other view keeps the results the tree holds, as the engine leaves them.
     *
     * @param string $source
     * @param array<string, mixed> $map
     */
    #[DataProvider('decodedExtensionTrees')]
    public function testADecodedExtensionTreeHandsOverTheEngineView(string $source, array $map): void
    {
        [$options, $host] = Opts::render($map);
        $parse = Opts::of(['extensions' => $map['extensions']]);
        $tree = static fn (): Document => Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $parse)), $parse);
        $seen = [];
        $read = new DocumentTransform('read', static function (Document $view) use (&$seen): Document {
            $seen[] = Carve::encodeTree($view);

            return $view->withChildren([...$view->children, new Paragraph([new Text('After.')])]);
        });

        $result = (new ReadonlyTransforms())->of($tree(), [$read], $options, $host);
        $readonlySeen = $seen;
        $seen = [];
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['decoded extension tree ' . $this->dataName()];
        $seen = $expected['seen'];
        $view = Carve::renderView($tree(), $options, $host)->json();
        $engineView = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['decoded extension view ' . $this->dataName()];

        self::assertNotNull($result);
        self::assertSame($seen, $readonlySeen);
        self::assertSame($expected['html'], $result->html);
        self::assertSame($expected['diagnostics'], self::encoded($result->diagnostics));
        self::assertSame($engineView, $view);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function snippetViews(): array
    {
        return [
            'an unresolved inline use' => ['a {{ $missing }} b' . "\n"],
            'an unresolved block use' => ['{$v}: X' . "\n\n" . '{{ $v }} and' . "\n\n" . '{{ $w }}' . "\n"],
            'a cycle inside a copy' => ['{$a}: x {{ $a }}' . "\n\n" . '{{ $a }}' . "\n"],
            'a loss beside a copy' => ['{$v}: *a* `b` c' . "\n\n" . 'x {{ $v }} [y](javascript:c)' . "\n"],
            'a loss inside a copy' => ['{$v}: [y](javascript:c)' . "\n\n" . 'x {{ $v }} and {{ $v }}' . "\n"],
            'a cycle and a loss after it' => ['{$a}: x {{ $a }}' . "\n\n" . '{{ $a }}' . "\n\n" . 'end [z](javascript:d)' . "\n"],
        ];
    }

    /**
     * C2-N-093: a changed view of snippet copies renders on readonly nodes; the uses the expansion refused are reported
     * before the render's own losses, and a loss is located in the final view with each copy standing as its use, a
     * loss on a copy at the authored node, as on the engine path (a transform may move or drop the nodes).
     */
    #[DataProvider('snippetViews')]
    public function testAChangedViewOfSnippetCopiesCarriesTheExpansionLosses(string $source): void
    {
        $transforms = [
            new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
                ...$view->children,
                new Paragraph([new Text('After.')]),
            ])),
            new DocumentTransform('reverse', static fn (Document $view): Document => $view->withChildren(array_reverse($view->children))),
            new DocumentTransform(
                'dropFirst',
                static fn (Document $view): Document => $view->withChildren(array_slice($view->children, 1)),
            ),
        ];
        $inputs = [$source, Carve::parse($source), Carve::decodeTree(Carve::encodeTree(Carve::parse($source)))];
        foreach ($transforms as $t => $transform) {
            foreach ($inputs as $i => $input) {
                $result = (new ReadonlyTransforms())->of($input, [$transform], null, null);
                $key = 'snippet view ' . $this->dataName() . ' ' . $t . ' ' . $i;
                $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')[$key];

                self::assertNotNull($result);
                self::assertSame($expected['html'], $result->html);
                self::assertSame($expected['diagnostics'], self::encoded($result->diagnostics));
            }
        }
    }

    /**
     * C2-N-053: a changed view holding an expanded include renders on readonly nodes; an include that defines a key keeps
     * a scope of its own (C2-N-054).
     */
    public function testAChangedViewOfAnExpandedIncludeRendersOnReadonlyNodes(): void
    {
        $files = [
            'a.crv' => "Hello *x* and [k] and HTML[^n].\n\n# Inside\n",
            'b.crv' => "Own [k].\n\n[k]: /own\n",
        ];
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            $files[$request->path],
            $request->path,
        ));
        $options = new Options(includes: $includes, extensions: Opts::standard('carve.details'));
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
            ...$view->children,
            new Paragraph([new Text('After.')]),
        ]));
        $source = "Intro [k].\n\n{{ a.crv }}\n\n[k]: /url\n\n*[HTML]: Hyper\n\n[^n]: Note.\n";

        $result = (new ReadonlyTransforms())->of($source, [$append], $options, null);
        $expected = EngineOracleFixture::load('ReadonlyTransformsTest/renders')['expanded include'];
        $own = (new ReadonlyTransforms())->of("{{ b.crv }}\n", [$append], $options, null);

        self::assertNotNull($result);
        self::assertSame($expected['html'], $result->html);
        self::assertSame($expected['diagnostics'], self::encoded($result->diagnostics));
        self::assertStringContainsString('<a href="/url">k</a>', $result->html);
        self::assertNotNull($own);
        self::assertSame(
            EngineOracleFixture::load('ReadonlyTransformsTest/own-include')['b.crv'],
            $own->html,
        );
        self::assertStringContainsString('<a href="/own">k</a>', $own->html);
    }

    /**
     * @return array{html: string, codes: array<string>, diagnostics: array<string>, suppressedDiagnostics: int}
     */
    private static function recorded(RenderResult $result): array
    {
        return [
            'html' => $result->html,
            'codes' => $result->codes(),
            'diagnostics' => self::encoded($result->diagnostics),
            'suppressedDiagnostics' => $result->suppressedDiagnostics,
        ];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function encoded(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $d): string => (string)json_encode($d), $diagnostics);
    }
}
