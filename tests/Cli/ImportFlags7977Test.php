<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-008 on `import`, the options an export does not read, and the failure line of `--strict-losses`
 * (carve-php#7977). It runs `bin/carve`, as that file sends an import past the general command.
 */
final class ImportFlags7977Test extends TestCase
{
    public function testTwoDashesEndTheFlags(): void
    {
        self::assertSame([0, "*x*\n", ''], self::carve(['import', '--from', 'html', '--', '-'], '<b>x</b>'));
        self::assertSame([0, "*x*\n", ''], self::carve(['import', '--from', 'html', '--'], '<b>x</b>'));
        foreach (['-h', '--help', '-V', '--version', '--from=djot'] as $file) {
            self::assertSame(
                [2, '', 'carve[input-unreadable]: ' . $file . ": cannot be read\n"],
                self::carve(['import', '--from', 'html', '--', $file]),
            );
        }
    }

    public function testStrictLossesLeavesAHintAlone(): void
    {
        $hint = 'link-fragment-case-rewritten Rewrote link fragment #setup to #Setup, the one heading id it matches '
            . "without regard to case.\n";
        [$status, $source, $err] = self::carve(
            ['import', '--from', 'gfm', '--strict-losses', '--report-losses', '-'],
            "# Setup\n\n[Go](#setup)\n",
        );
        self::assertSame([0, "= Setup\n\n[Go](#Setup)\n"], [$status, $source]);
        self::assertSame('<stdin>: hint ' . $hint . '{"files":[{"file":"<stdin>","diagnostics":[],"suppressed":0}]}' . "\n", $err);
    }

    public function testShortHelpAndVersion(): void
    {
        $help = self::carve(['import', '--help']);
        self::assertSame(0, $help[0]);
        self::assertStringStartsWith('Usage: carve import', $help[1]);
        self::assertSame($help, self::carve(['import', '-h']));
        self::assertSame($help, self::carve(['import', '--from', 'html', '-h']));
        self::assertSame([0, 'carve-php ' . (Carve::version() ?? 'unknown') . "\n", ''], self::carve(['import', '-V']));
    }

    #[DataProvider('textExports')]
    public function testAnExportWithoutLinksRefusesSocial(string $target): void
    {
        $social = '{"mentionUrl":"/u/{name}"}';
        $refused = [2, '', 'carve[usage]: option social: not read by the ' . $target . " export\n"];
        self::assertSame($refused, self::carve(['render', '--to', $target, '--option', 'social=' . $social], '@bob'));
        self::assertSame($refused, self::carve(['render', '--to', $target, '--social', $social], '@bob'));
        self::assertSame($refused, self::carve(['render', '--to', $target, '--option', 'social=null'], '@bob'));
        self::assertSame($refused, self::carve(['render', '--to', $target, '--social', 'null'], '@bob'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function textExports(): array
    {
        return ['plain' => ['plain'], 'ansi' => ['ansi']];
    }

    public function testMarkdownAndHtmlReadSocial(): void
    {
        $social = 'social={"mentionUrl":"/u/{name}"}';
        self::assertSame([0, "[@bob](/u/bob)\n", ''], self::carve(['render', '--to', 'markdown', '--option', $social], '@bob'));
        self::assertSame([0, "@bob\n", ''], self::carve(['render', '--to', 'markdown', '--social', 'null'], '@bob'));
        [$status, $html] = self::carve(['render', '--option', $social], '@bob');
        self::assertSame(0, $status);
        self::assertStringContainsString('href="/u/bob"', $html);
    }

    /**
     * @param array<string> $flags
     * @param int $kept
     * @param string $source
     */
    #[DataProvider('strictRuns')]
    public function testTheFailureLineNamesTheNumberOfLosses(array $flags, int $kept, string $source): void
    {
        [$status, $out, $err] = self::carve(['render', '--strict-losses', ...$flags], $source);
        self::assertSame([1, ''], [$status, $out]);
        $lines = explode("\n", rtrim($err, "\n"));
        self::assertSame('carve[render-loss]: <stdin>: 3 render losses under --strict-losses', $lines[0]);
        self::assertCount($kept + 1, $lines);

        $report = self::carve(['render', '--strict-losses', '--report-losses', '-', ...$flags], $source)[2];
        self::assertStringContainsString('"suppressed":' . (3 - $kept), $report);
    }

    /**
     * @return array<string, array{array<string>, int, string}>
     */
    public static function strictRuns(): array
    {
        $links = "[a](javascript:x) [b](javascript:y) [c](javascript:z)\n";
        $raw = "`a`{=tex} `b`{=tex} `c`{=tex}\n";

        return [
            'html' => [[], 3, $links],
            'html, none kept' => [['--max-render-losses', '0'], 0, $links],
            'html, two kept' => [['--max-render-losses', '2'], 2, $links],
            'plain, none kept' => [['--to', 'plain', '--max-render-losses', '0'], 0, $raw],
            'plain' => [['--to', 'plain'], 3, $raw],
        ];
    }

    public function testABadCapIsStillRefused(): void
    {
        foreach (['-1', 'null', '"3"'] as $value) {
            [$status, $out, $err] = self::carve(['render', '--strict-losses', '--option', 'maxLosses=' . $value], "a\n");
            self::assertSame([2, ''], [$status, $out], $value);
            self::assertStringStartsWith('carve[usage]: option maxLosses:', $err);
        }
    }

    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function carve(array $args, string $input = ''): array
    {
        $spec = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', ...$args], $spec, $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
