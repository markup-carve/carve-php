<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6484: an import prints its loss lines. C2-T-034 (carve#7524): a `structure-unspellable` loss no longer
 * refuses the file; the nearest source is written and the run ends with status 0.
 */
final class ImportRefusalDiagnosticsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'unresolved link (CC-2670)' => [
                "# a\0\n\n[a\u{FFFD}][]",
                '<stdin>: warning structure-unspellable An unresolved Djot reference loses its link element.',
                "= a\u{FFFD}\n\n\\[a\u{FFFD}]\\[]\n",
            ],
            'unresolved image (CC-2671)' => [
                "# a\0\n\n![a\u{FFFD}][]",
                '<stdin>: warning structure-unspellable An unresolved Djot image reference loses its image element.',
                "= a\u{FFFD}\n\n![a\u{FFFD}][]\n",
            ],
            'unresolved link in a quote' => [
                '> [a][]',
                '<stdin>: warning structure-unspellable An unresolved Djot reference loses its link element.',
                "> [a][]\n",
            ],
        ];
    }

    #[DataProvider('refusals')]
    public function testUnspellableLossWritesNearestSource(string $input, string $line, string $source): void
    {
        [$status, $stdout, $stderr] = self::import($input);

        $this->assertSame(0, $status);
        $this->assertSame($source, $stdout);
        $this->assertSame($line . "\n", $stderr);
    }

    public function testStrictLossesStillRefuses(): void
    {
        [$status, $stdout, $stderr] = self::import('> [a][]', ['--strict-losses']);

        $this->assertSame(1, $status);
        $this->assertSame('', $stdout);
        $this->assertStringStartsWith('carve[render-loss]: ', $stderr);
    }

    /**
     * @param string $input
     * @param array<string> $flags
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function import(string $input, array $flags = []): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $input);
        rewind($in);
        $status = Command::main(['import', ...$flags, '--from', 'djot', '-'], $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
