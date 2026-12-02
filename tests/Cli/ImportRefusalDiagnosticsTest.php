<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6484: a writer refusal still prints the diagnostic lines of the import.
 */
final class ImportRefusalDiagnosticsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusals(): array
    {
        return [
            'unresolved link (CC-2670)' => [
                "# a\0\n\n[a\u{FFFD}][]",
                '<stdin>: warning structure-unspellable An unresolved Djot reference loses its link element.',
            ],
            'unresolved image (CC-2671)' => [
                "# a\0\n\n![a\u{FFFD}][]",
                '<stdin>: warning structure-unspellable An unresolved Djot image reference loses its image element.',
            ],
            'unresolved link in a quote' => [
                '> [a][]',
                '<stdin>: warning structure-unspellable An unresolved Djot reference loses its link element.',
            ],
        ];
    }

    #[DataProvider('refusals')]
    public function testRefusalPrintsLossDiagnostics(string $input, string $line): void
    {
        [$status, $stdout, $stderr] = self::import($input);

        $this->assertSame(1, $status);
        $this->assertSame('', $stdout);
        $this->assertSame(
            "carve[writer-refused]: <stdin>: structure-unspellable at /\n" . $line . "\n",
            $stderr,
        );
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private static function import(string $input): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $input);
        rewind($in);
        $status = Command::main(['import', '--from', 'djot', '-'], $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
