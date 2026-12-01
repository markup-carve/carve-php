<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class Help6348Test extends TestCase
{
    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args, string $input = ''): array
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $input);
        rewind($in);
        $code = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testHelpListsAcceptedPhpFlags(): void
    {
        foreach (['render', 'ast', 'diagnostics', 'lint', 'fix', 'flatten', 'fmt', 'migrate-ast'] as $command) {
            [$code, $help] = self::callCli([$command, '--help']);
            self::assertSame(0, $code);
            self::assertStringContainsString('--option NAME=JSON', $help);
        }
        [$code, $importHelp] = self::callCli(['import', '--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('--math', $importHelp);
        self::assertStringContainsString('--highlight', $importHelp);
        self::assertStringNotContainsString('--option', $importHelp);
        [$code, $global] = self::callCli(['--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('--option NAME=JSON', $global);
    }

    public function testHelpOmitsFlagsTheCommandRefuses(): void
    {
        [$code, $help] = self::callCli(['ast', '--help']);
        self::assertSame(0, $code);
        self::assertStringNotContainsString('--from-ast', $help);
        self::assertSame(
            [2, '', "carve[usage]: unknown flag --from-ast for ast\n"],
            self::callCli(['ast', '--from-ast', '-'], '{}'),
        );
        [$code, $renderHelp] = self::callCli(['render', '--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('--from-ast', $renderHelp);
        [$code, $fmtHelp] = self::callCli(['fmt', '--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('--from-ast', $fmtHelp);
    }

    public function testHelpMatchesParsedFlags(): void
    {
        $cases = [
            ['render', '--option NAME=JSON', ['--option', 'smartTypography=false'], true],
            ['import', '--math', ['--from', 'gfm', '--math'], true],
            ['import', '--highlight', ['--from', 'gfm', '--highlight'], true],
            ['render', '--json', ['--json'], false],
            ['render', '--positions', ['--positions'], false],
            ['ast', '--from-ast', ['--from-ast'], false],
            ['diagnostics', '--from-ast', ['--from-ast'], false],
        ];
        foreach ($cases as [$command, $label, $flags, $accepted]) {
            [$helpCode, $help] = self::callCli([$command, '--help']);
            self::assertSame(0, $helpCode);
            [$code] = self::callCli([$command, ...$flags, '-'], 'Hello');
            self::assertSame($accepted, $code === 0, $command . ' ' . $label);
            self::assertSame($accepted, str_contains($help, $label), $command . ' ' . $label);
        }
    }
}
