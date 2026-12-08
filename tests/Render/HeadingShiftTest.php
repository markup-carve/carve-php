<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-208, C2-H-209: the clause cases of `headingShift` that the typed render runner does not take, and the engine
 * paths around them.
 */
final class HeadingShiftTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            $number = (int)substr($case['id'], 3);
            if ($number >= 1505 && $number <= 1541 && in_array($case['kind'] ?? null, ['import', 'export', 'cli', 'format'], true)) {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    public function testEveryKindIsCovered(): void
    {
        self::assertCount(15, self::cases());
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testClauseCase(array $case): void
    {
        $expected = $case['expected'];
        match ($case['kind']) {
            'import' => $this->import($case, $expected),
            'export' => $this->export($case, $expected),
            'cli' => $this->cli($case, $expected),
            default => $this->refusal($expected, static fn () => Carve::format($case['input'], Opts::of($case['options']))),
        };
    }

    public function testShiftZeroIsByteIdentical(): void
    {
        $source = "= A\n\n> == B\n\n- === C\n\n====== D\n";
        foreach ([[], ['roundtrip' => true], ['sections' => false], ['profile' => 'comment']] as $options) {
            self::assertSame(
                Carve::render($source, ...Opts::render($options)),
                Carve::render($source, ...Opts::render($options + ['headingShift' => 0])),
            );
            self::assertEquals(
                Carve::renderWithDiagnostics($source, ...Opts::render($options)),
                Carve::renderWithDiagnostics($source, ...Opts::render($options + ['headingShift' => 0])),
            );
        }
    }

    public function testTransformsSeeTheShiftedLevels(): void
    {
        $options = ['headingShift' => 1, 'extensions' => [Navigation::headingPermalinks(levels: [2])]];
        $html = Carve::render("= A\n\n== B\n", ...Opts::render($options));
        self::assertStringContainsString('<h2>A <a', $html);
        self::assertStringNotContainsString('<h3>B <a', $html);
    }

    public function testShiftWarningIsRecordedBeforeHostLevelEdits(): void
    {
        $options = ['headingShift' => 1, 'roundtrip' => true, 'sections' => false, 'headingIds' => 'off'];
        foreach (
            [
                ["====== A\n", 2, '<h2 data-carve-source-level="1">A</h2>', ['heading-shift-above-6']],
                ["= A\n", 7, '<div data-carve-source-level="6" role="heading" aria-level="7">A</div>', []],
                ["= A\n", 1, '<h1 data-carve-source-level="0">A</h1>', []],
            ] as [$source, $level, $html, $codes]
        ) {
            $result = Carve::renderWithDocumentTransforms($source, [
                new DocumentTransform('sample.level', new EngineViewTransform(static function (Node $view) use ($level): Node {
                    $view->children[0]->f['level'] = $level;

                    return $view;
                })),
            ], ...Opts::render($options));
            self::assertSame($html, $result->html);
            self::assertSame($codes, array_map(static fn ($d) => $d->code, $result->diagnostics));
            if ($codes !== []) {
                self::assertSame('/children/0', $result->diagnostics[0]->path);
                self::assertSame('The heading shift of 1 raises a heading above level 6.', $result->diagnostics[0]->message);
            }
        }
    }

    public function testInsertedHeadingCarriesFinalLevelMinusShift(): void
    {
        $result = Carve::renderWithDocumentTransforms("= A\n", [
            new DocumentTransform('sample.add', new EngineViewTransform(static function (Node $view): Node {
                $view->children[] = Engine::parse("=== B\n", ['headingIds' => 'off'])->children[0];

                return $view;
            })),
        ], ...Opts::render(['headingShift' => 1, 'roundtrip' => true, 'sections' => false, 'headingIds' => 'off']));
        self::assertSame('<h2 data-carve-source-level="1">A</h2>' . "\n" . '<h3 data-carve-source-level="2">B</h3>', $result->html);
    }

    public function testEveryRenderEntryShiftsOnce(): void
    {
        $tree = Carve::parse("= A\n");
        $expected = "<section id=\"A\">\n  <h2>A</h2>\n</section>";
        self::assertSame($expected, Carve::render("= A\n", ...Opts::render(['headingShift' => 1])));
        self::assertSame($expected, Carve::render(Opts::doc($tree), ...Opts::render(['headingShift' => 1])));
        self::assertSame($expected, Carve::renderWithDiagnostics(Opts::doc($tree), ...Opts::render(['headingShift' => 1]))->html);
        self::assertSame(1, $tree->children[0]->level, 'the caller tree keeps its level');
    }

    public function testRendererShiftsACopyWithItsOwnFacts(): void
    {
        $source = "= A\n\nText[^n].\n\n[^n]: Note.\n";
        $doc = Engine::parse($source);
        $opts = Options::from(['headingShift' => 1]);
        $facts = Resolver::resolve($doc, $source, $opts, true)->facts;
        $html = HtmlRenderer::render($doc, $opts, $source, $facts);
        self::assertSame(Carve::render($source, ...Opts::render(['headingShift' => 1])), $html);
        self::assertSame(1, $doc->children[0]->f['level']);
    }

    public function testCommandLineMarkdownShiftsAndPlainRefuses(): void
    {
        [$status, $out] = self::command(['render', '--to', 'markdown', '--heading-shift=1', '-'], "= A\n");
        self::assertSame([0, "## A\n"], [$status, $out]);
        [$status, , $err] = self::command(['render', '--to', 'plain', '--heading-shift=1', '-'], "= A\n");
        self::assertSame(2, $status);
        self::assertStringStartsWith('carve[usage]:', $err);
    }

    public function testExportsRefuseABadShift(): void
    {
        $tree = Carve::parse("= A\n");
        foreach ([new PlainTextExporter(), new AnsiExporter()] as $exporter) {
            try {
                $exporter->export($tree, Opts::of(['headingShift' => 0]));
                self::fail('refused');
            } catch (CarveOptionError $error) {
                self::assertSame('/headingShift', $error->path);
            }
        }
        $this->expectException(CarveOptionError::class);
        (new MarkdownExporter())->export($tree, Opts::of(['headingShift' => 6]));
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $expected
     */
    private function import(array $case, array $expected): void
    {
        $result = Carve::importDocument($case['html'], Opts::of($case['options']));
        self::assertSame($expected['carve'], $result->source);
        self::assertSame(Corpus::sorted($expected['children']), Corpus::sorted(ImportTree::array($result)['children']));
        $this->codes($expected, $result->codes());
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $expected
     */
    private function export(array $case, array $expected): void
    {
        $exporter = match ($case['to']) {
            'markdown' => new MarkdownExporter(),
            'plain' => new PlainTextExporter(),
            default => new AnsiExporter(),
        };
        $tree = Carve::parse($case['input']);
        if (isset($expected['refusal'])) {
            $this->refusal($expected, static fn () => $exporter->export($tree, Opts::of($case['options'])));

            return;
        }
        $result = $exporter->export($tree, Opts::of($case['options']));
        self::assertSame($expected['output'], $result->output);
        $this->codes($expected, array_map(static fn ($d): string => $d->code, $result->diagnostics));
        foreach ($expected['diagnostics'] as $item) {
            if (is_array($item) && isset($item['line'])) {
                $entry = array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->code === $item['code']))[0];
                $prefix = substr($case['input'], 0, $entry->range?->startOffset);
                $lineStart = (int)strrpos("\n" . $prefix, "\n");
                $column = $entry->range?->startOffset - $lineStart + 1;
                self::assertSame([$item['line'], $item['column']], [substr_count($prefix, "\n") + 1, $column]);
            }
        }
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $expected
     */
    private function cli(array $case, array $expected): void
    {
        $directory = sys_get_temp_dir() . '/carve-heading-shift-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $previous = (string)getcwd();
        chdir($directory);
        try {
            foreach ($case['files'] ?? [] as $name => $content) {
                file_put_contents($name, $content['text']);
            }
            [$status, $out, $err] = self::command($case['args'], $case['stdin'] ?? '');
            foreach (array_keys($case['files'] ?? []) as $name) {
                unlink($name);
            }
        } finally {
            chdir($previous);
            rmdir($directory);
        }
        self::assertSame($expected['status'], $status);
        if (isset($expected['stdout'])) {
            self::assertSame($expected['stdout'], $out);
        }
        if (isset($expected['stderrCategory'])) {
            self::assertStringStartsWith('carve[' . $expected['stderrCategory'] . ']:', $err);
        }
    }

    /**
     * @param array<string, mixed> $expected
     * @param \Closure(): mixed $call
     */
    private function refusal(array $expected, Closure $call): void
    {
        try {
            $call();
            self::fail('refused');
        } catch (CarveOptionError $error) {
            self::assertSame($expected['refusal']['path'], $error->path);
        }
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string> $codes
     */
    private function codes(array $expected, array $codes): void
    {
        $want = array_map(static fn ($item): string => is_string($item) ? $item : $item['code'], $expected['diagnostics'] ?? []);
        foreach ($want as $code) {
            self::assertContains($code, $codes);
        }
        if ($expected['diagnosticsComplete'] ?? false) {
            self::assertCount(count($want), $codes);
        }
    }

    /**
     * @param array<string> $args
     * @param string $stdin
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function command(array $args, string $stdin): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $stdin);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
