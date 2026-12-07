<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-008: a flag that the table of its command does not list is refused.
 */
final class FlagScope6538Test extends TestCase
{
    /**
     * A value for each flag of `data/cli.json` that takes one.
     *
     * @var array<string, string>
     */
    private const VALUES = [
        'allow-loss' => 'x',
        'extension-options' => '{}',
        'extensions' => '[]',
        'heading-ids' => 'lower',
        'heading-shift' => '1',
        'id-prefix' => 'x-',
        'ignore' => 'other.crv',
        'include-root' => '.',
        'labels' => '{}',
        'max-render-losses' => '5',
        'mode' => 'static',
        'output' => 'out.txt',
        'platforms' => '["github"]',
        'profile' => 'full',
        'report-includes' => '-',
        'report-losses' => '-',
        'rules' => '{"bare-html-tag":"off"}',
        'social' => '{}',
        'soft-break' => 'space',
        'symbols' => '{}',
        'url-policy' => '{}',
        'view' => 'render',
    ];

    /**
     * @return array<string, array{string, array<string>, string}>
     */
    public static function unlisted(): array
    {
        $cli = json_decode((string)file_get_contents(__DIR__ . '/../../spec/data/cli.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach (['render', 'ast', 'diagnostics', 'lint', 'fix', 'flatten', 'fmt', 'migrate-ast'] as $command) {
            $table = $command === 'fix' ? 'lint' : $command;
            foreach ($cli['flags'] as $flag) {
                $name = $flag['name'];
                if (in_array($table, $flag['commands'], true) || in_array($name, ['adapter', 'from', 'list-table'], true)) {
                    continue;
                }
                if ($flag['kind'] === 'switch') {
                    $cases[$command . ' --' . $name] = [$table, [$command, '--' . $name], '--' . $name];
                    $cases[$command . ' --no-' . $name] = [$table, [$command, '--no-' . $name], '--no-' . $name];

                    continue;
                }
                $value = self::VALUES[$name];
                $cases[$command . ' --' . $name] = [$table, [$command, '--' . $name, $value], '--' . $name];
                $cases[$command . ' --' . $name . '='] = [$table, [$command, '--' . $name . '=' . $value], '--' . $name];
            }
        }

        return $cases;
    }

    /**
     * @param string $table
     * @param array<string> $args
     * @param string $flag
     */
    #[DataProvider('unlisted')]
    public function testAFlagTheCommandDoesNotListIsRefused(string $table, array $args, string $flag): void
    {
        [$status, $stdout, $stderr] = self::callCli([...$args, 'missing.crv']);
        self::assertSame([2, ''], [$status, $stdout]);
        if ($flag === '--llms' || $flag === '--no-llms') {
            // C2-T-062 is pinned but the PHP lint report switch is not implemented yet.
            self::assertSame('carve[usage]: unknown option ' . $flag . "\n", $stderr);

            return;
        }
        $messages = ['--check' => 'unknown option --check', '--upgrade' => '--upgrade is for lint'];
        self::assertSame('carve[usage]: ' . ($messages[$flag] ?? 'unknown flag ' . $flag . ' for ' . $table) . "\n", $stderr);
    }

    public function testTheTicketsReproduction(): void
    {
        self::assertSame(
            [2, '', "carve[usage]: unknown flag --rules for fmt\n"],
            self::callCli(['fmt', '--rules', '{"bare-html-tag":"off"}', '-']),
        );
        self::assertSame([0, '', ''], self::callCli(['lint', '--rules', '{"bare-html-tag":"off"}', '-']));
    }

    public function testShortFlagsHaveTheScopeOfTheLongOnes(): void
    {
        foreach ([['render', '-w'], ['ast', '-w'], ['fmt', '-x'], ['lint', '-o', 'out.txt']] as $args) {
            self::assertSame(
                [2, '', 'carve[usage]: unknown flag ' . $args[1] . ' for ' . $args[0] . "\n"],
                self::callCli([...$args, 'missing.crv']),
            );
        }
        self::assertSame(0, self::callCli(['render', '-x', '-'])[0]);
    }

    public function testTreeIsAFlagOfItsOwnCommands(): void
    {
        foreach (['diagnostics', 'flatten', 'fmt', 'migrate-ast'] as $command) {
            self::assertSame(
                [2, '', 'carve[usage]: unknown flag --tree for ' . $command . "\n"],
                self::callCli([$command, '--tree', 'missing.crv']),
            );
        }
        self::assertSame(self::callCli(['ast', '-']), self::callCli(['render', '--tree', '-']));
        self::assertSame(
            [2, '', "carve[usage]: unknown flag --mode for ast\n"],
            self::callCli(['--mode', 'static', '--tree', 'missing.crv']),
        );
    }

    public function testFixIsLintWithFixOn(): void
    {
        $fix = self::callCli(['fix', '-']);
        self::assertSame("x <b> y\n", $fix[1]);
        self::assertSame($fix, self::callCli(['lint', '--fix', '-']));
        self::assertSame($fix, self::callCli(['fix', '--fix', '-']));
        self::assertSame(self::callCli(['lint', '-']), self::callCli(['fix', '--no-fix', '-']));
    }

    public function testImportSwitchesOfOtherFormatsCanBeOff(): void
    {
        $plain = self::callCli(['import', '--from', 'html', '-']);
        self::assertSame(0, $plain[0]);
        foreach (['math', 'highlight', 'list-table'] as $name) {
            self::assertSame($plain, self::callCli(['import', '--from', 'html', '--no-' . $name, '-']));
            self::assertSame($plain, self::callCli(['import', '--from', 'html', '--' . $name, '--no-' . $name, '-']));
        }
    }

    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args): array
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "x <b> y\n");
        rewind($in);
        $code = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
