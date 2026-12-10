<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use LogicException;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The typed parse peaks no higher than the engine parse it replaces, and leaves nothing behind (#6759).
 */
final class TypedParseMemoryTest extends TestCase
{
    /**
     * Each call runs twice in a fresh process; the second call is measured, so class compilation is not counted.
     */
    private const PROBE = <<<'PHP'
        $source = stream_get_contents(STDIN);
        $parse = static fn () => \MarkupCarve\Carve\Carve::parse($source);
        $tree = $parse();
        unset($tree);
        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $tree = $parse();
        $peak = memory_get_peak_usage() - $base;
        unset($tree);
        echo json_encode(['peak' => $peak, 'left' => memory_get_usage() - $base, 'cycles' => gc_collect_cycles()]);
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
            'wide table' => [str_repeat('|', 65536)],
            'CC-1488' => [$input],
            // #6770: block frames released as their blocks close, inline content as soon as it is paired.
            'paragraphs' => [str_repeat("para *x* _y_ `z`\n\n", 4000)],
            'nested list' => [str_repeat("- item [a](b)\n  - nested\n", 3000)],
        ];
    }

    #[DataProvider('sources')]
    public function testTypedParsePeaksAtOrBelowTheEngineParse(string $source): void
    {
        $typed = self::probe($source);
        // The engine parse peaks were the same on PHP 8.2 to 8.5 when they were recorded.
        $engine = EngineOracleFixture::load('TypedParseMemoryTest/engine-peaks')[$this->dataName()];

        // Allocator rounding differs slightly between PHP versions; the old peaks were 6% (wide) and 52% (CC-1488) above.
        self::assertLessThanOrEqual((int)($engine * 1.02), $typed['peak']);
        self::assertSame(0, $typed['cycles']);
        // A few hundred bytes are the probe's own variables; the leaked trees were megabytes.
        self::assertLessThan(4096, $typed['left']);
    }

    /**
     * @return array{peak: int, left: int, cycles: int}
     */
    private static function probe(string $source): array
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $program = 'require ' . var_export($autoload, true) . '; ' . self::PROBE;
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=1G', '-r', $program], [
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
        self::assertIsInt($result['cycles'] ?? null);

        return ['peak' => $result['peak'], 'left' => $result['left'], 'cycles' => $result['cycles']];
    }
}
