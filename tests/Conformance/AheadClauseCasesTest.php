<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\LintCaseAssertions;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Clause cases of rulings that are newer than the pin, copied from the specification. A file goes once the pin has its cases.
 */
final class AheadClauseCasesTest extends TestCase
{
    use LintCaseAssertions;

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (glob(__DIR__ . '/../fixtures/clause-cases/*.json') ?: [] as $file) {
            foreach (ClauseCaseFiles::cases($file) as $case) {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testClauseCase(array $case): void
    {
        $kind = $case['kind'] ?? 'render';
        match ($kind) {
            'lint' => $this->checkLintCase($case),
            'format', 'write' => $this->assertSame([], WriterClauseCasesTest::mismatches($case), $case['summary']),
            'import' => $this->assertSame([], [
                ...ImportClauseCasesTest::mismatches($case, false),
                ...ImportClauseCasesTest::mismatches($case, true),
            ], $case['summary']),
            'tree' => $this->checkTree($case),
            'cli' => $this->checkCli($case),
            default => $this->checkRender($case),
        };
    }

    /**
     * @param array<string, mixed> $case
     */
    private function checkRender(array $case): void
    {
        $expected = $case['expected'];
        $options = Corpus::caseOptions($case);
        if (isset($expected['html'])) {
            $result = Carve::renderWithDiagnostics($case['input'], ...Opts::render($options));
            $this->assertSame($expected['html'], $result->html);
            if (isset($expected['diagnostics'])) {
                $codes = array_column($expected['diagnostics'], 'code');
                $found = array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics);
                $this->assertSame([], array_diff($codes, $found));
                if ($expected['diagnosticsComplete'] ?? $codes === []) {
                    $this->assertSame($codes, $found);
                }
            }
        }
        if (isset($expected['children'])) {
            $json = Carve::encodeTree(Carve::parse($case['input'], Opts::of(Corpus::parseOptions($options))));
            $tree = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
            $this->assertSame(
                Corpus::sorted($expected['children']),
                Corpus::sorted(Corpus::withoutPositions($tree['children'])),
            );
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function checkTree(array $case): void
    {
        $refusal = $case['expected']['refusal'] ?? null;
        try {
            $tree = Carve::decodeTree(json_encode($case['tree'], JSON_THROW_ON_ERROR));
        } catch (CarveTreeError $error) {
            $this->assertNotNull($refusal, $error->getMessage());
            $this->assertStringStartsWith($refusal['path'] ?? '', $error->path);
            $this->assertSame($refusal['reason'] ?? $error->reason->value, $error->reason->value);

            return;
        }
        $this->assertNull($refusal, 'the reader accepts the tree');
        if (isset($case['expected']['tree'])) {
            $this->assertSame(
                Corpus::sorted($case['expected']['tree']),
                Corpus::sorted(json_decode(Carve::encodeTree($tree), true, 4096, JSON_THROW_ON_ERROR)),
            );
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function checkCli(array $case): void
    {
        $streams = [];
        foreach ([$case['stdin'] ?? '', '', ''] as $content) {
            $stream = fopen('php://memory', 'r+');
            $this->assertNotFalse($stream);
            fwrite($stream, $content);
            rewind($stream);
            $streams[] = $stream;
        }
        $status = Command::main($case['args'], ...$streams);
        rewind($streams[1]);
        rewind($streams[2]);
        $expected = $case['expected'];
        $this->assertSame($expected['status'], $status);
        if (isset($expected['stdout'])) {
            $this->assertSame($expected['stdout'], stream_get_contents($streams[1]));
        }
        if (isset($expected['stderrCategory'])) {
            $this->assertStringStartsWith('carve[' . $expected['stderrCategory'] . ']:', (string)stream_get_contents($streams[2]));
        }
    }
}
