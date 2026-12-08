<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * `render(string)`, `renderWithDiagnostics(string)` and `tryRenderHtmlStreaming()` take the typed parse and the
 * readonly renderer (carve-php#6691, ruling A); each result equals the engine path's.
 */
final class TypedSourceRenderTest extends TestCase
{
    public function testClauseCasesMatchTheEnginePath(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() as $id => $case) {
            if (!is_string($case['input'] ?? null)) {
                continue;
            }
            try {
                [$options, $host] = Opts::render(Corpus::caseOptions($case));
            } catch (Throwable) {
                continue;
            }
            $taken += $this->assertSameAsEngine($case['input'], $options, $host, (string)$id);
        }
        self::assertGreaterThan(1500, $taken);
    }

    public function testCorpusUnderEachOptionSetMatchesTheEnginePath(): void
    {
        $sets = [
            'defaults' => [null, null],
            'source lines' => [new Options(sourceLines: true), null],
            'comment' => [new Options(profile: RenderProfile::Comment), null],
            'article' => [new Options(profile: RenderProfile::Article), null],
            'minimal' => [new Options(profile: RenderProfile::Minimal), null],
            'strict' => [new Options(strictLosses: true), null],
            'roundtrip' => [new Options(roundtrip: true), null],
            'shift' => [new Options(headingShift: 2, idPrefix: 'p-', sections: false), null],
            'xhtml' => [null, new PhpRender(xhtml: true)],
        ];
        $taken = 0;
        foreach (Corpus::examples() as $id => $entry) {
            if (!is_string($entry['input'] ?? null) || $entry['kind'] === 'include') {
                continue;
            }
            foreach ($sets as $name => [$options, $host]) {
                $taken += $this->assertSameAsEngine($entry['input'], $options, $host, $id . ' ' . $name);
            }
        }
        self::assertGreaterThan(1000, $taken);
    }

    public function testStreamingDeliversTheReadonlyRender(): void
    {
        $source = "# T\n\nSome *text* with a note[^n].\n\n[^n]: Note.\n";
        $chunks = [];
        Carve::tryRenderHtmlStreaming($source, static function (string $html) use (&$chunks): void {
            $chunks[] = $html;
        });

        self::assertNotNull((new ReadonlyHtml())->ofSource($source, null, false));
        self::assertSame([Engine::render($source)], $chunks);
    }

    /**
     * @return int 1 when the typed path took the input.
     */
    private function assertSameAsEngine(string $input, ?Options $options, ?PhpRender $host, string $label): int
    {
        $expected = self::outcome(static fn (): string => Engine::render($input, $options ?? [], $host));
        self::assertSame($expected, self::outcome(static fn (): string => Carve::render($input, $options, $host)), $label);
        $engine = self::outcome(static fn (): array => Engine::renderWithDiagnostics($input, $options ?? [], $host)->jsonSerialize());
        $typed = self::outcome(static fn (): array => Carve::renderWithDiagnostics($input, $options, $host)->jsonSerialize());
        self::assertEquals($engine, $typed, $label . ' (diagnostics)');
        try {
            return (new ReadonlyHtml())->ofSource($input, $options, false, $host) === null ? 0 : 1;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @param \Closure(): (string|array<string, mixed>) $run
     *
     * @return array<string, mixed>|string
     */
    private static function outcome(Closure $run): array|string
    {
        try {
            return $run();
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
    }
}
