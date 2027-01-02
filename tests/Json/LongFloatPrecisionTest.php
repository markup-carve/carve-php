<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-219: a tree is written with the shortest digits that read back, also under a `serialize_precision` of 17, which
 * gives PHP's own `json_encode()` more digits than the reader takes.
 */
final class LongFloatPrecisionTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "{widths=\"0.3,2.6,33.333333333333\"}\n| a | b | c |\n";

    private string $setting = '-1';

    protected function setUp(): void
    {
        $this->setting = (string)ini_get('serialize_precision');
    }

    protected function tearDown(): void
    {
        ini_set('serialize_precision', $this->setting);
    }

    public function testATreeIsWrittenAsUnderTheShortestPrecision(): void
    {
        $written = $this->under('-1', self::written(...));

        $this->assertStringContainsString('"width":0.003', $written[0]);
        $this->assertStringContainsString('"width":0.026000000000000002', $written[0]);
        $this->assertSame($written, $this->under('17', self::written(...)));
    }

    public function testEveryWidthReadsBack(): void
    {
        ini_set('serialize_precision', '17');
        for ($tenths = 1; $tenths <= 1000; $tenths++) {
            $width = intdiv($tenths, 10) . '.' . $tenths % 10;
            $json = Carve::encodeTree(Carve::parse('{widths=' . $width . "}\n| a |\n"));

            $this->assertSame($json, Carve::encodeTree(Carve::decodeTree($json)), $width);
        }
    }

    public function testMergeImportAndPatchReadTheTreesTheyWrite(): void
    {
        $this->assertSame($this->under('-1', self::derived(...)), $this->under('17', self::derived(...)));
    }

    /**
     * A number the reader refuses for its value is still refused.
     */
    public function testALargeIntegerIsNotRounded(): void
    {
        ini_set('serialize_precision', '17');
        $json = '{"type":"document","astVersion":"3.0","children":[],"srcByteLength":9007199254740993}';

        $this->expectExceptionMessage('number at /srcByteLength');
        Carve::decodeTree($json);
    }

    public function testNoStepNeedsIniSet(): void
    {
        $code = 'require $argv[1]; use MarkupCarve\Carve\Carve;'
            . '$json = Carve::encodeTree(Carve::parse("{widths=0.3}\n| a |\n"));'
            . 'Carve::decodeTree($json); echo preg_match(\'/"width":0\.003[,}]/\', $json);';
        $command = [
            PHP_BINARY, '-d', 'disable_functions=ini_set', '-d', 'serialize_precision=17', '-r', $code,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $this->assertIsResource($process);

        $this->assertSame('1', stream_get_contents($pipes[1]));
        $this->assertSame(0, proc_close($process));
    }

    /**
     * @param string $precision
     * @param \Closure(): list<string> $run
     *
     * @return list<string>
     */
    private function under(string $precision, Closure $run): array
    {
        ini_set('serialize_precision', $precision);

        return $run();
    }

    /**
     * @return list<string>
     */
    private static function written(): array
    {
        $tree = Carve::parse(self::SOURCE);
        $json = Carve::encodeTree($tree);
        $envelope = Carve::encodeEnvelope($tree);
        Carve::validateTree($tree);
        Carve::validateTree($json);

        return [
            $json,
            $envelope,
            Carve::encodeTree(Carve::decodeTree($json)),
            Carve::encodeTree(Carve::decodeTree($envelope)),
            Carve::encodeTree(Carve::migrateTree($json)->tree),
        ];
    }

    /**
     * @return list<string>
     */
    private static function derived(): array
    {
        $base = Carve::parse(self::SOURCE);
        $ours = Carve::parse(self::SOURCE . "\nOurs.\n");
        $merged = Carve::mergeTree($base, $ours, $base)->tree;
        self::assertNotNull($merged);
        $html = '<table><colgroup><col style="width: 0.3%"><col style="width: 2.6%"></colgroup><tr><td>a</td><td>b</td></tr></table>';
        $patch = Carve::createReversibleTreePatch($base, $ours);

        return [
            Carve::encodeTree($merged),
            Carve::importDocument($html)->source,
            Carve::encodeTree(Carve::applyReversibleTreePatch($base, $patch, PatchDirection::Forward)),
            Carve::encodeTree(Carve::applyReversibleTreePatch($ours, $patch, PatchDirection::Inverse)),
        ];
    }

    /**
     * A precision below 17 rounds the value, which no later step can restore.
     */
    public function testALowPrecisionRoundsNothing(): void
    {
        $this->assertSame($this->under('-1', self::written(...)), $this->under('2', self::written(...)));
        $this->assertSame('2', ini_get('serialize_precision'));
        $this->assertSame($this->under('-1', self::derived(...)), $this->under('2', self::derived(...)));
    }
}
