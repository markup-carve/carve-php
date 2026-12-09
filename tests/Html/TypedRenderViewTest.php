<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyRenderView;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * C2-T-054: the render view of a tree or of source read from readonly nodes, with the heading shift (C2-H-208),
 * expanded includes and the spelling of a use that has no definition (C2-N-093).
 */
final class TypedRenderViewTest extends TestCase
{
    public function testCorpusViewsMatchTheEnginePath(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() + Corpus::examples() as $id => $case) {
            // The rest is the tree as it is, which ReadonlyRenderViewTest compares.
            if (
                !is_string($case['input'] ?? null) || isset($case['options']['extensions'])
                || (!str_contains($case['input'], '{{') && !isset($case['options']['headingShift']))
            ) {
                continue;
            }
            try {
                $map = Corpus::caseOptions($case);
                [$options, $host] = Opts::render($map);
                $doc = Carve::parse($case['input'], Opts::of(Corpus::parseOptions($map)));
            } catch (Throwable) {
                continue;
            }
            Expander::$testLimits = $case['host']['limits'] ?? null;
            try {
                $engine = self::outcome(static fn (): string => TreeEncoder::renderViewJson(
                    Engine::renderView(TypedSources::input($doc), $options ?? [], $host),
                    $case['input'],
                ));
                $source = self::outcome(static fn (): string => TreeEncoder::renderViewJson(
                    Engine::renderView($case['input'], $options ?? [], $host),
                    $case['input'],
                ));
                $typed = self::outcome(static fn (): string => Carve::renderView($doc, $options, $host)->json());
                $typedSource = self::outcome(static fn (): string => Carve::renderView($case['input'], $options, $host)->json());
                self::assertSame($engine, $typed, (string)$id);
                self::assertSame($source, $typedSource, $id . ' (source)');
                $taken += self::outcome(static fn (): ?string => (new ReadonlyRenderView())->of($doc, $options, $host)) === null ? 0 : 1;
            } finally {
                Expander::$testLimits = null;
            }
        }
        self::assertGreaterThan(180, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        $inner = ['{{ $missing }}', 'x {{ $a }} y', '{{ inc.crv }}', 'plain *t*', '{{ $v }} and {{ $w }}'];
        $places = [
            "%s\n", "- a\n- %s\n", "> %s\n", "| a | %s |\n", "Term\n: %s\n", "::: note\n## In div\n\n%s\n:::\n",
            "x[^n]\n\n[^n]: ### In note\n\n    %s\n", "> > #### Deep\n> >\n> > %s\n", "1. ##### Five\n\n   %s\n",
            '{{ $blk }}' . "\n\n%s\n", "# Same\n\n# Same\n\n%s\n\n###### six\n",
        ];
        $places[] = '{$v}{.c}: V *v* [r][]' . "\n" . '{$w}: W {{ $v }}' . "\n\n%s\n\n[r]: /u\n";
        $places[] = "%s\n\n" . '{$v}: late {{ $w }}' . "\n" . '{$w}: loop {{ $v }}' . "\n";
        $sets = [
            'defaults' => null,
            'shift 1' => new Options(headingShift: 1),
            'shift 3' => new Options(headingShift: 3),
            'source lines' => new Options(sourceLines: true),
        ];
        $out = [];
        foreach ($places as $p => $place) {
            foreach ($inner as $i => $text) {
                foreach ($sets as $name => $options) {
                    $out["place $p, text $i, $name"] = [sprintf($place, $text), $options];
                }
            }
        }

        return $out;
    }

    /**
     * Headings at every depth take the shift; a use is a copy of its definition that names its origin, a nested use
     * names the copy around it, and a use without a definition or in a cycle is its spelling.
     */
    #[DataProvider('documents')]
    public function testEachShapeMatchesTheEnginePath(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);

        self::assertNotNull((new ReadonlyRenderView())->of($doc, $options, null));
        self::assertSame(
            TreeEncoder::renderViewJson(Engine::renderView(TypedSources::input($doc), $options ?? []), $source),
            Carve::renderView($doc, $options)->json(),
        );
        self::assertSame(
            TreeEncoder::renderViewJson(Engine::renderView($source, $options ?? []), $source),
            Carve::renderView($source, $options)->json(),
        );
    }

    /**
     * An expanded include keeps its blocks; a tree resolved again has the stages of the resolution alone, while the
     * view of source keeps the include stage of its parse.
     */
    public function testAnExpandedIncludeKeepsToTheReadonlyNodes(): void
    {
        $options = Opts::of([
            'includes' => ['resolver' => static fn (array $request): array => ['text' => "## In\n", 'id' => $request['path']]],
        ]);
        $render = new Options(headingShift: 2, includes: $options?->includes);
        $doc = Carve::parse("# T\n\n{{ a.crv }}\n", $options);

        $tree = json_decode((string)(new ReadonlyRenderView())->of($doc, $render, null), true);
        $source = json_decode((string)(new ReadonlyRenderView())->ofSource("# T\n\n{{ a.crv }}\n", $render, null), true);

        self::assertSame(['referenceResolution', 'tableAlignment'], $tree['stages']);
        self::assertSame(['includeExpansion', 'referenceResolution', 'tableAlignment'], $source['stages']);
        self::assertSame(4, $tree['children'][1]['children'][0]['level']);
        self::assertSame(
            TreeEncoder::renderViewJson(Engine::renderView(TypedSources::input($doc), $render), null),
            Carve::renderView($doc, $render)->json(),
        );
    }

    /**
     * C2-H-150, C2-B-208: render-time `symbols` decide the caption sequences, which a parse numbered with none.
     */
    public function testRenderSymbolsNumberCaptionsAgain(): void
    {
        $source = "| a |\n^ :foo: # One\n\n| b |\n^ :bar: # Two\n";
        $options = Opts::of(['symbols' => ['foo' => 'bar', 'bar' => 'bar']]);
        $doc = Carve::parse($source);

        self::assertSame(
            TreeEncoder::renderViewJson(Engine::renderView(TypedSources::input($doc), $options ?? []), $source),
            (new ReadonlyRenderView())->of($doc, $options, null),
        );
        self::assertSame(Engine::render(TypedSources::input($doc), $options ?? []), Carve::render($doc, $options));
        self::assertSame(Engine::render($source, $options ?? []), Carve::render($source, $options));
        self::assertSame(
            TreeEncoder::renderViewJson(Engine::renderView($source, $options ?? []), $source),
            Carve::renderView($source, $options)->json(),
        );
        self::assertNotNull((new ReadonlyRenderView())->ofSource($source, $options, null));
    }

    public function testAUseInAHeadingIsResolvedAgainFromItsSpelling(): void
    {
        $source = "# H {{ \$missing }}\n";
        $doc = Carve::parse($source);

        $json = (new ReadonlyRenderView())->of($doc, null, null);
        self::assertSame(TreeEncoder::renderViewJson(Engine::renderView(TypedSources::input($doc), []), $source), $json);
        self::assertStringContainsString('"generatedId":"H-missing"', Carve::renderView($doc)->json());
    }

    /**
     * @param \Closure(): mixed $run
     */
    private static function outcome(Closure $run): mixed
    {
        try {
            return $run();
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
    }
}
