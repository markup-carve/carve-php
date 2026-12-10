<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6654 and #6655: nested Djot delimiters share one scan, and repeated writer repairs stay bounded.
 */
final class DjotNestedSpansBudgetTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function sizes(): array
    {
        return [
            'superscript 1 KB' => ['^', 3],
            'superscript 10 KB' => ['^', 25],
            'superscript 100 KB' => ['^', 250],
            'highlight 1 KB' => ['=', 3],
            'highlight 10 KB' => ['=', 25],
            'highlight 100 KB' => ['=', 250],
        ];
    }

    #[DataProvider('sizes')]
    public function testScaledNestedSpansStayUnder128MbAndMatchJs(string $mark, int $copies): void
    {
        // At depth 100 both engines render this source identically; the repeated blocks measure 1/10/100 KB.
        $part = str_repeat('{' . $mark, 100) . 'x' . str_repeat($mark . '}', 100) . "\n";
        $input = str_repeat($part . "\n", $copies);
        $expected = substr($input, 0, -1);
        $program = '$s=' . var_export($input, true) . ';'
            . '$r=\\MarkupCarve\\Carve\\Carve::importDocument(
                $s,
                null,
                new \\MarkupCarve\\Carve\\Generated\\Option\\PhpImport(\\MarkupCarve\\Carve\\Generated\\Option\\ImportFormat::from("djot")),
            );'
            . 'echo hash("sha256",$r->source)," ",memory_get_peak_usage(true);';
        [$sourceHash, $peak] = self::runBounded($program);

        self::assertSame(hash('sha256', $expected), $sourceHash);
        self::assertLessThan(128 * 1024 * 1024, (int)$peak);
    }

    public function testSuperscriptReproductionKeepsSourceAndFitsWorker(): void
    {
        $file = dirname(__DIR__) . '/fixtures/import/djot-superscript-6654.txt';
        $program = '$r=\\MarkupCarve\\Carve\\Carve::importDocument(file_get_contents(' . var_export($file, true)
            . '),null,new \\MarkupCarve\\Carve\\Generated\\Option\\PhpImport(
                \\MarkupCarve\\Carve\\Generated\\Option\\ImportFormat::from("djot"),
            )); echo hash("sha256",$r->source)," ",memory_get_peak_usage(true);';
        [$sourceHash, $peak] = self::runBounded($program);

        self::assertSame('20bb22876d4677f08250d2a96005f1a274ba48ed9995091925623ffbabd4b881', $sourceHash);
        self::assertLessThan(128 * 1024 * 1024, (int)$peak);
    }

    public function testOneSuperscriptLineAlsoFitsWorker(): void
    {
        $file = dirname(__DIR__) . '/fixtures/import/djot-superscript-6654.txt';
        $program = '$lines=explode("\n",file_get_contents(' . var_export($file, true) . '));'
            . '$s=$lines[0]."\n".$lines[1]."\n\n:::\n";'
            . '$r=\\MarkupCarve\\Carve\\Carve::importDocument(
                $s,
                null,
                new \\MarkupCarve\\Carve\\Generated\\Option\\PhpImport(\\MarkupCarve\\Carve\\Generated\\Option\\ImportFormat::from("djot")),
            );'
            . 'echo hash("sha256",$r->source)," ",memory_get_peak_usage(true);';
        [$sourceHash, $peak] = self::runBounded($program);

        self::assertSame('06c37347a37858920ff6bae395962e96b4c44b239886af92c102d17408932de7', $sourceHash);
        self::assertLessThan(128 * 1024 * 1024, (int)$peak);
    }

    public function testHighlightFuzzSequenceFitsWorker(): void
    {
        $program = '$s=\\MarkupCarve\\Carve\\Test\\Support\\FuzzGenerator::nested(10,5000);'
            . '\\MarkupCarve\\Carve\\Test\\Support\\FuzzProperties::install();'
            . '(new \\MarkupCarve\\Carve\\Test\\Support\\FuzzProperties())->check($s);'
            . 'echo "ok ",memory_get_peak_usage(true);';
        [$result, $peak] = self::runBounded($program);

        self::assertSame('ok', $result);
        self::assertLessThan(128 * 1024 * 1024, (int)$peak);
    }

    /**
     * @return array{string, string}
     */
    private static function runBounded(string $program): array
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $script = 'require ' . var_export($autoload, true) . ';' . $program;
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);

        $parts = explode(' ', trim((string)$stdout), 2);

        return [$parts[0], $parts[1] ?? ''];
    }
}
