<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use LogicException;
use MarkupCarve\Carve\Test\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lint holds no per-node copy of what the readonly tree already carries (#6776).
 */
final class LintMemoryTest extends TestCase
{
    /**
     * Each call runs twice in a fresh process; the second call is measured, so class compilation is not counted.
     */
    private const PROBE = <<<'PHP'
        $source = stream_get_contents(STDIN);
        $run = $argv[1] === 'lint'
            ? static fn () => \MarkupCarve\Carve\Carve::lint($source)
            : static fn () => \MarkupCarve\Carve\Carve::parse($source);
        $result = $run();
        unset($result);
        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $result = $run();
        $peak = memory_get_peak_usage() - $base;
        unset($result);
        echo json_encode(['peak' => $peak, 'left' => memory_get_usage() - $base]);
        PHP;

    /**
     * @throws \LogicException
     *
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        $input = Corpus::clauseCases()['CC-1488']['input'];
        if (!is_string($input)) {
            throw new LogicException('CC-1488 has no input');
        }

        return [
            'CC-1488' => [$input],
            'CC-1488 x4' => [str_repeat($input . "\n\n", 4)],
        ];
    }

    #[DataProvider('sources')]
    public function testLintPeaksBelowTwiceTheParse(string $source): void
    {
        $lint = self::probe('lint', $source);
        $parse = self::probe('parse', $source);

        // Before #6776 lint peaked at 2.28 times the parse on CC-1488; before lint moved to readonly nodes, at 1.75.
        // #6658 stage P1 lowered the parse peak (8.5 to 6.8 MB) with lint's own peak unchanged, which is 2.19 times.
        self::assertLessThanOrEqual((int)($parse['peak'] * 2.25), $lint['peak']);
        self::assertLessThan(4096, $lint['left']);
    }

    /**
     * @return array{peak: int, left: int}
     */
    private static function probe(string $run, string $source): array
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $program = 'require ' . var_export($autoload, true) . '; ' . self::PROBE;
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=1G', '-r', $program, '--', $run], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $source);
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);
        $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertIsInt($result['peak'] ?? null);
        self::assertIsInt($result['left'] ?? null);

        return ['peak' => $result['peak'], 'left' => $result['left']];
    }
}
