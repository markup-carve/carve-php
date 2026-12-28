<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\EngineOracleOutputs;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * C2-H-132, C2-A-173: a render of readonly nodes reports its losses on the render-loss channel, with the path, range
 * and file the engine path gives, so a lossy `renderWithDiagnostics()` keeps to the readonly nodes.
 */
final class TypedRenderLossesTest extends TestCase
{
    use EngineOracleOutputs;

    public function testLossyCorpusInputsKeepToTheReadonlyNodes(): void
    {
        $lossy = 0;
        foreach (Corpus::clauseCases() + Corpus::examples() as $id => $case) {
            if (!is_string($case['input'] ?? null) || isset($case['options']['extensions'])) {
                continue;
            }
            try {
                $map = Corpus::caseOptions($case, recordedRender: true);
                [$options, $host] = Opts::render($map);
                $doc = Carve::parse($case['input'], Opts::of(Corpus::parseOptions($map)));
            } catch (Throwable) {
                continue;
            }
            $result = self::outcome(static fn (): array => Carve::renderWithDiagnostics($doc, $options, $host)->jsonSerialize());
            if ($this->hasEngineOutput((string)$id)) {
                self::assertSame($this->engineOutput((string)$id), self::engineDigest($result), (string)$id);
            }
            $readonly = self::outcome(static fn (): ?array => (new ReadonlyHtml())->result($doc, $options, $host)?->jsonSerialize());
            if (is_array($readonly) && $readonly['diagnostics'] !== []) {
                $lossy++;
            }
        }
        self::assertGreaterThan(80, $lossy);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Options|null}>
     */
    public static function variants(): array
    {
        $losses = [
            '[x](javascript:1)', '![i](javascript:1)', '<javascript:x>', '[a]{data-carve-ref=x}',
            '[a]{srcset="javascript:x 1x"}', '`r`{=latex}', 'see {{ gone.crv }} here',
        ];
        $places = [
            "%s\n", "# H %s\n", "- a\n- %s\n", "> %s\n", "| a | %s |\n", "Term\n: %s\n", "::: note\n%s\n:::\n",
            "x[^1]\n\n[^1]: %s\n", "{data-carve-ref=z}\n# H\n\n%s\n", "``` =latex\nraw\n```\n\n%s\n",
            "{{ missing.crv }}\n\n%s\n", "%s\n\n## A\n\n###### six\n",
        ];
        $sets = [
            'defaults' => null,
            'strict' => new Options(strictLosses: true),
            'shift' => new Options(headingShift: 2),
            'max one' => new Options(maxLosses: 1),
            'allowed' => new Options(allowLosses: [DiagnosticCode::DestinationDenied]),
        ];
        $out = [];
        foreach ($places as $p => $place) {
            foreach ($losses as $l => $loss) {
                foreach ($sets as $name => $options) {
                    $out["place $p, loss $l, $name"] = [sprintf($place, $loss . ' and ' . $loss), $options];
                }
            }
        }

        return $out;
    }

    /**
     * A loss in each container, each with the options that count, cap or allow losses: the readonly render takes it
     * and gives the engine's HTML and entries, for a tree and for the source.
     */
    #[DataProvider('variants')]
    public function testEachLossInEachPlaceMatchesTheEnginePath(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);

        self::assertNotNull((new ReadonlyHtml())->result($doc, $options));
        self::assertSame(
            $this->engineOutput(),
            self::engineDigest(self::outcome(static fn (): array => Carve::renderWithDiagnostics($doc, $options)->jsonSerialize())),
        );
        self::assertSame(
            $this->engineOutput(),
            self::engineDigest(self::outcome(static fn (): string => Carve::render($doc, $options))),
        );
        self::assertSame(
            $this->engineOutput(),
            self::engineDigest(self::outcome(static fn (): array => Carve::renderWithDiagnostics($source, $options)->jsonSerialize())),
        );
    }

    /**
     * C2-H-205, C2-X-036: a claimed node holds its nodes in `children` and in `fallback`; a loss in a written fallback
     * is located there.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function writtenFallbacks(): array
    {
        $raw = '`<b>`{=html}';

        return [
            'an inline fallback' => [":spoiler[a $raw]\n", ['/children/0/children/0', '/children/0/children/0/fallback/1']],
            'a mark inside it' => [":spoiler[a *b $raw*]\n", ['/children/0/children/0', '/children/0/children/0/fallback/1/children/1']],
            'the span that replaces a nested spoiler' => [
                ":spoiler[:spoiler[$raw]]\n",
                ['/children/0/children/0', '/children/0/children/0/fallback/0/children/0'],
            ],
            'a block fallback' => [
                "::: spoiler \"T $raw\"\n$raw\n:::\n",
                ['/children/0', '/children/0/fallback/0/children/0/children/1', '/children/0/fallback/1/children/0'],
            ],
            'a loss beside the fallback' => [
                ":spoiler[$raw] $raw\n",
                ['/children/0/children/0', '/children/0/children/0/fallback/0', '/children/0/children/2'],
            ],
            'a node that a snippet expansion rebuilds' => [
                "{\$v}: X[^1]\n\n:spoiler[{{ \$v }} $raw]\n\n[^1]: note\n",
                ['/children/1/children/0', '/children/1/children/0/fallback/2'],
            ],
            'a loss without a fallback' => ["$raw\n", ['/children/0/children/0']],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $paths
     */
    #[DataProvider('writtenFallbacks')]
    public function testALossInAWrittenFallbackIsLocatedThere(string $source, array $paths): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler'], 'profile' => 'article']);
        $diagnostics = Carve::renderWithDiagnostics($source, $options)->diagnostics;

        self::assertSame($paths, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $diagnostics));
    }

    /**
     * `allowLosses` drops the entry of the extension, not the place of the losses below it.
     */
    public function testAnAllowedFallbackKeepsThePathOfItsLosses(): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler'], 'profile' => 'article', 'allowLosses' => ['extension-fallback-rendered']]);
        $diagnostics = Carve::renderWithDiagnostics(":spoiler[a `<b>`{=html}]\n", $options)->diagnostics;

        self::assertSame(
            ['/children/0/children/0/fallback/1'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $diagnostics),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function profiled(): array
    {
        $kinds = [
            '# Head *e*', "| a | b |\n| 1 | 2 |", "```php\ncode\n```", "Para\n^ Caption", '> quoted', '---',
            "::: note\nin div\n:::", "Term\n: desc", "- a\n- b", '![img](/i.png)', '[link](/u) and *em* and `c`',
            '{{ missing.crv }}', '> > > > deep',
        ];
        $wraps = ["%s\n", "> %s\n", "- a\n\n  %s\n", "::: warning\n%s\n:::\n"];
        $out = [];
        foreach ($kinds as $k => $kind) {
            foreach ($wraps as $w => $wrap) {
                foreach (['comment', 'minimal', 'article'] as $profile) {
                    $body = str_starts_with($wrap, '>') ? str_replace("\n", "\n> ", $kind) : $kind;
                    $body = str_starts_with($wrap, '-') ? str_replace("\n", "\n  ", $kind) : $body;
                    $out["kind $k, wrap $w, $profile"] = [sprintf($wrap, $body), $profile];
                }
            }
        }

        return $out;
    }

    /**
     * C2-H-165, C2-N-077: a block or an inline node the profile does not allow is degraded and reported, with the
     * nesting variant, as the engine path reports it; a degraded include is reported as degraded only.
     */
    #[DataProvider('profiled')]
    public function testProfileLossesMatchTheEnginePath(string $source, string $profile): void
    {
        $doc = Carve::parse($source);
        foreach ([false, true] as $strict) {
            $options = Opts::of(['profile' => $profile] + ($strict ? ['strictLosses' => true] : []));
            self::assertSame(
                $this->engineOutput(),
                self::engineDigest(self::outcome(static fn (): array => Carve::renderWithDiagnostics($doc, $options)->jsonSerialize())),
            );
            self::assertSame(
                $this->engineOutput(),
                self::engineDigest(self::outcome(static fn (): string => Carve::render($doc, $options))),
            );
        }
    }

    public function testStrictLossesRefuseTheReadonlyRender(): void
    {
        $doc = Carve::parse("[x](javascript:1)\n");

        $this->expectException(CarveRenderError::class);
        (new ReadonlyHtml())->html($doc, new Options(strictLosses: true));
    }

    /**
     * C2-H-165: a profile that does not allow includes degrades an expanded include to its spelling.
     */
    public function testAProfileDegradesAnExpandedInclude(): void
    {
        $options = Opts::of([
            'includes' => ['resolver' => static fn (array $request): array => ['text' => "Included text.\n", 'id' => $request['path']]],
        ]);
        $render = Opts::of([
            'profile' => 'comment',
            'includes' => ['resolver' => static fn (array $request): array => ['text' => "Included text.\n", 'id' => $request['path']]],
        ]);
        $doc = Carve::parse("{{ a.crv }}\n", $options);

        self::assertSame("<p>{{ a.crv }}</p>\n", Carve::render($doc, $render) . "\n");
        self::assertSame($this->engineOutput(), Carve::render("{{ a.crv }}\n", $render));
    }

    public function testALossInAnIncludedFileNamesThatFile(): void
    {
        $options = Opts::of([
            'includes' => ['resolver' => static fn (array $request): array => ['text' => "[x](javascript:1)\n", 'id' => $request['path']]],
        ]);
        $doc = Carve::parse("# T\n\n{{ a.crv }}\n", $options);
        $host = new PhpRender(xhtml: true);

        $result = (new ReadonlyHtml())->result($doc, $options, $host);

        self::assertNotNull($result);
        self::assertSame('a.crv', $result->diagnostics[0]->file);
        $engine = $this->engineOutput();
        self::assertSame($engine, $result->jsonSerialize());
    }

    public function testALossyRenderOfSourceAsksTheIncludeResolverOnce(): void
    {
        $calls = 0;
        $options = Opts::of([
            'includes' => [

                'resolver' => static function (array $request) use (&$calls): array {
                    $calls++;

                    return ['text' => "[x](javascript:1)\n", 'id' => $request['path']];
                },
            ],
        ]);

        $result = Carve::renderWithDiagnostics("{{ a.crv }}\n", $options);

        self::assertSame(1, $calls);
        self::assertSame('destination-denied', $result->diagnostics[0]->code->value);
        self::assertSame($this->engineOutput(), $result->jsonSerialize());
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
