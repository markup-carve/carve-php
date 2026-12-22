<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6890, carve-php#6883: the command line takes every flag `data/cli.json` gives each command, the engine flags
 * that name carve-php (C2-T-003), and no other.
 */
final class CliCatalogFlagsTest extends TestCase
{
    /**
     * @var string
     */
    private const ENGINE = 'carve-php';

    /**
     * @return array<string, array{string, string, array<mixed>}>
     */
    public static function offeredFlags(): array
    {
        $cases = [];
        foreach (self::catalogRows() as [$row, $engineRow]) {
            if ($engineRow && !in_array(self::ENGINE, $row['engines'], true)) {
                continue;
            }
            foreach ($row['commands'] as $command) {
                $cases[$command . ' --' . $row['name']] = [$command, '--' . $row['name'], $row];
                if (isset($row['short'])) {
                    $cases[$command . ' ' . $row['short']] = [$command, $row['short'], $row];
                }
            }
        }

        return $cases;
    }

    /**
     * @param string $command
     * @param string $flag
     * @param array<string, mixed> $row
     */
    #[DataProvider('offeredFlags')]
    public function testEveryCatalogFlagIsAccepted(string $command, string $flag, array $row): void
    {
        [, , $stderr] = self::callCli([$command, $flag, ...self::valueOf($row), 'a.crv']);

        self::assertStringNotContainsString('unknown option', $stderr);
        self::assertStringNotContainsString('unknown flag', $stderr);
    }

    /**
     * @return array<string, array{array<string>}>
     */
    public static function refusedFlags(): array
    {
        $cases = [];
        foreach (self::catalogRows() as [$row, $engineRow]) {
            if ($engineRow && !in_array(self::ENGINE, $row['engines'], true)) {
                $cases['other engine --' . $row['name']] = [[$row['commands'][0], '--' . $row['name'], ...self::valueOf($row), 'a.crv']];
            }
        }
        foreach (['render', 'ast', 'lint'] as $command) {
            $cases[$command . ' --tree'] = [[$command, '--tree', 'a.crv']];
        }

        return $cases;
    }

    /**
     * @param array<string> $args
     */
    #[DataProvider('refusedFlags')]
    public function testFlagsOutsideTheCatalogAreUsageErrors(array $args): void
    {
        [$status, , $stderr] = self::callCli($args);

        self::assertSame(2, $status);
        self::assertStringStartsWith('carve[usage]:', $stderr);
    }

    /**
     * carve-php#7645: the help of a command lists each of its catalog flags once and no other.
     */
    public function testHelpListsEachCatalogFlagOnce(): void
    {
        foreach (['render', 'ast', 'diagnostics', 'lint', 'flatten', 'fmt', 'import', 'merge', 'migrate-ast'] as $command) {
            $expected = [];
            foreach (self::catalogRows() as [$row, $engineRow]) {
                if (in_array($command, $row['commands'], true) && (!$engineRow || in_array(self::ENGINE, $row['engines'], true))) {
                    $expected[] = $row['name'];
                }
            }
            preg_match_all('/^  (?:-\w,|   ) --([\w-]+)/m', self::callCli([$command, '--help'])[1], $listed);
            sort($expected);
            sort($listed[1]);
            self::assertSame($expected, $listed[1], $command);
        }
        self::assertSame(1, substr_count(self::callCli(['fix', '--help'])[1], '--option NAME=JSON'));
    }

    public function testFormatIsNotACommand(): void
    {
        [$status, , $stderr] = self::callCli(['format', 'a.crv']);

        self::assertSame(2, $status);
        self::assertSame("carve[input-unreadable]: format: cannot be read\n", $stderr);
    }

    /**
     * @return array<string, array{array<string>}>
     */
    public static function versionArgs(): array
    {
        return [
            '--version' => [['--version']],
            '-V' => [['-V']],
            'lint -V' => [['lint', '-V', 'a.crv']],
            'import -V' => [['import', '-V']],
            'merge -V' => [['merge', '-V']],
        ];
    }

    /**
     * C2-T-081: `carve-php`, a space and the package version.
     *
     * @param array<string> $args
     */
    #[DataProvider('versionArgs')]
    public function testVersionLineNamesTheEngine(array $args): void
    {
        [$status, $stdout, $stderr] = self::callCli($args);

        self::assertSame(0, $status);
        self::assertSame('', $stderr);
        self::assertMatchesRegularExpression('/^carve-php \S+\n$/', $stdout);
    }

    public function testShortHelpIsHelp(): void
    {
        foreach (['render', 'lint', 'import', 'merge', 'fmt'] as $command) {
            self::assertSame(self::callCli([$command, '--help']), self::callCli([$command, '-h']), $command);
        }
        self::assertSame(self::callCli(['--help']), self::callCli(['-h']));
    }

    public function testShortFlagsAfterDoubleHyphenAreFiles(): void
    {
        [$status, , $stderr] = self::callCli(['render', '--', '-V']);

        self::assertSame(2, $status);
        self::assertSame("carve[input-unreadable]: -V: cannot be read\n", $stderr);
    }

    /**
     * carve-php#6890: the Expected section of the ticket, as carve-js writes it.
     */
    public function testLlmsWritesTheRuleSummary(): void
    {
        [$status, $stdout, $stderr] = self::callCli(['lint', '--llms', 'a.crv'], "Some <b>raw</b> text.\n");

        self::assertSame(1, $status);
        self::assertSame('', $stderr);
        self::assertSame(
            "1 lint finding across 1 rule.\n"
            . "bare-html-tag (1) [C2-I-073, C2-I-124, C2-B-116]\n"
            . "  Fix: use a raw HTML block if markup is intended.\n"
            . "  At: 1:6\n",
            $stdout,
        );
        self::assertSame([0, "No lint findings.\n", ''], self::callCli(['lint', '--llms', '--no-llms', '--llms', 'a.crv']));
        self::assertSame([0, '', ''], self::callCli(['lint', '--llms', '--no-llms', 'a.crv']));
    }

    public function testLlmsRefusesJsonAndFix(): void
    {
        foreach ([['--json'], ['--fix']] as $extra) {
            self::assertSame(
                [2, '', "carve[usage]: --llms cannot be combined with --json or --fix\n"],
                self::callCli(['lint', '--llms', ...$extra, 'a.crv']),
            );
        }
    }

    /**
     * CC-3410 and CC-3411 (C2-T-008, C2-T-081).
     */
    public function testPinnedShortFlagCases(): void
    {
        $path = __DIR__ . '/../../spec/conformance/clause-cases.json';
        $spec = json_decode((string)file_get_contents($path), true, 4096, JSON_THROW_ON_ERROR);
        $seen = 0;
        foreach ($spec['cases'] as $case) {
            if (!in_array($case['id'], ['CC-3410', 'CC-3411'], true)) {
                continue;
            }
            $seen++;
            [$status, $stdout, $stderr] = self::callCli($case['args']);
            self::assertSame($case['expected']['status'], $status, $case['id']);
            self::assertSame('', $stderr, $case['id']);
            self::assertNotSame('', $stdout, $case['id']);
        }
        self::assertSame(2, $seen);
    }

    /**
     * @return list<array{array<string, mixed>, bool}>
     */
    private static function catalogRows(): array
    {
        $catalog = json_decode((string)file_get_contents(__DIR__ . '/../../spec/data/cli.json'), true, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach (['flags' => false, 'engine_flags' => true] as $key => $engineRow) {
            foreach ($catalog[$key] as $row) {
                $row['engines'] ??= [];
                $rows[] = [$row, $engineRow];
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    private static function valueOf(array $row): array
    {
        return match ($row['kind']) {
            'switch' => [],
            'enum' => [$row['values'][0]],
            'json' => [$row['name'] === 'extensions' ? '[]' : '{}'],
            'count' => ['1'],
            'option' => ['headingIds="ascii"'],
            'code' => ['import-element-dropped'],
            default => ['out.txt'],
        };
    }

    /**
     * @param array<string> $args
     * @param string $text
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args, string $text = "a\n"): array
    {
        $directory = sys_get_temp_dir() . '/carve-catalog-flags-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/a.crv', $text);
        $previous = (string)getcwd();
        chdir($directory);
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        try {
            $status = Command::main($args, $in, $out, $err);
            rewind($out);
            rewind($err);

            return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
        } finally {
            chdir($previous);
            array_map('unlink', (array)glob($directory . '/*'));
            rmdir($directory);
        }
    }
}
