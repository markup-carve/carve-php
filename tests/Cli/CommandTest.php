<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class CommandTest extends TestCase
{
    public function testDiagnosticsCountsTheIncludeFailuresPastTheCap(): void
    {
        [$in, $out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, str_repeat("{{ absent.crv }}\n\n", 101));
        rewind($in);
        Command::main(['diagnostics', '--json'], $in, $out, $err);
        rewind($out);
        $file = json_decode((string)stream_get_contents($out), true)['files'][0];
        self::assertCount(100, $file['diagnostics']);
        self::assertSame(1, $file['suppressed']);
    }

    private string $dir;

    public function testVersionReportsInstalledPackageVersion(): void
    {
        $this->assertSame(
            [0, 'carve-php ' . (Carve::version() ?? 'unknown') . "\n", ''],
            self::call(['--version']),
        );
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-cli-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/main.crv', "# A\n\n### B\n\n{{ child.crv }}\n");
        file_put_contents($this->dir . '/child.crv', "One.\n\n[x]()\n");
        file_put_contents($this->dir . '/clean.crv', "ok\n");
    }

    protected function tearDown(): void
    {
        foreach (['main.crv', 'child.crv', 'clean.crv'] as $name) {
            unlink($this->dir . '/' . $name);
        }
        rmdir($this->dir);
    }

    /**
     * @param array<string> $args
     * @param string $stdin
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function call(array $args, string $stdin = ''): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $stdin);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testC2W103LintPrintsFindingsAndExitsOne(): void
    {
        [$status, $out] = self::call(['lint', $this->dir . '/main.crv']);
        $this->assertSame(1, $status);
        $this->assertStringContainsString($this->dir . '/main.crv:3:1: warning heading-level-skip This heading skips', $out);
        // C2-N-087: a finding of an included file is placed in that file.
        $this->assertStringContainsString(
            "child.crv:3:1: warning empty-link-destination This link has an empty destination. (included from {$this->dir}/main.crv:5:1)\n",
            $out,
        );
        $this->assertSame([0, '', ''], self::call(['lint', $this->dir . '/clean.crv']));
    }

    public function testC2W109LintOptionsAndJson(): void
    {
        $rules = '{"heading-level-skip":"off"}';
        [$status, $out] = self::call(['lint', '--json', '--no-includes', '--rules', $rules, $this->dir . '/main.crv']);
        $this->assertSame(1, $status);
        $data = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame($this->dir . '/main.crv', $data['files'][0]['file']);
        $this->assertSame(['include-no-resolver'], array_column($data['files'][0]['diagnostics'], 'code'));
        $this->assertStringStartsWith("{\n  \"files\": [", $out);
        [$status, , $err] = self::call(['lint', '--rules', '{"nope":"on"}', $this->dir . '/main.crv']);
        $this->assertSame(2, $status);
        $this->assertSame("carve[usage]: option rules: invalid rule nope\n", $err);
    }

    /**
     * C2-T-020: `file` names an included file only, and such an entry carries the include sites with their lines.
     */
    public function testC2T020LintJsonFileOnlyOnIncludedEntries(): void
    {
        [$status, $out] = self::call(['lint', '--json', $this->dir . '/main.crv']);
        $this->assertSame(1, $status);
        $entries = array_column(json_decode($out, true, 16, JSON_THROW_ON_ERROR)['files'][0]['diagnostics'], null, 'code');
        $top = $entries['heading-level-skip'];
        $this->assertArrayNotHasKey('file', $top);
        $this->assertArrayNotHasKey('includedBy', $top);
        $this->assertSame([3, 1], [$top['line'], $top['column']]);
        $child = $entries['empty-link-destination'];
        $this->assertSame('child.crv', $child['file']);
        $this->assertSame([3, 1], [$child['line'], $child['column']]);
        $this->assertSame([['range' => ['startOffset' => 12, 'endOffset' => 27], 'line' => 5, 'column' => 1]], $child['includedBy']);
    }

    /**
     * C2-T-019 (CC-3499): a line of an included file ends with its include sites, outermost first.
     */
    public function testC2T019LintLineEndsWithIncludeSites(): void
    {
        mkdir($this->dir . '/parts');
        file_put_contents($this->dir . '/top.crv', "Top.\n\n{{ parts/b.crv }}\n");
        file_put_contents($this->dir . '/parts/b.crv', "See [x][missing].\n\n{{ c.crv }}\n");
        file_put_contents($this->dir . '/parts/c.crv', "Go [y](#nope).\n");
        try {
            [$status, $out] = self::call(['lint', $this->dir . '/top.crv']);
        } finally {
            unlink($this->dir . '/parts/c.crv');
            unlink($this->dir . '/parts/b.crv');
            rmdir($this->dir . '/parts');
            unlink($this->dir . '/top.crv');
        }
        $this->assertSame(1, $status);
        $suffixes = array_map(
            static fn (string $line): string => preg_match('/^(\S+?):\d+:\d+: .* \(included from (.+)\)$/', $line, $m)
                ? $m[1] . ' < ' . $m[2]
                : $line,
            explode("\n", rtrim($out, "\n")),
        );
        sort($suffixes);
        $this->assertSame([
            'parts/b.crv < ' . $this->dir . '/top.crv:3:1',
            'parts/c.crv < ' . $this->dir . '/top.crv:3:1 > parts/b.crv:3:1',
        ], $suffixes);
    }

    public function testDiagnosticsAndErrors(): void
    {
        [$status, $out] = self::call(['diagnostics'], "```js\nx");
        $this->assertSame(0, $status);
        $this->assertStringStartsWith('<stdin>:1:1: error unclosed-code-fence The ``` fence opened here', $out);
        $this->assertSame([2, '', "carve[input-unreadable]: nope.crv: cannot be read\n"], self::call(['lint', 'nope.crv']));
        $this->assertSame([2, '', "carve[usage]: unknown option --bogus\n"], self::call(['lint', '--bogus']));
        $this->assertSame([0, "<p>a</p>\n", ''], self::call([], 'a'));
    }

    public function testUnreadableStdinHasCliErrorForRenderAndImport(): void
    {
        $commands = [
            ['render', '-'],
            ['ast', '-'],
            ['lint', '-'],
            ['fmt', '-'],
            ['import', '--from=html', '-'],
        ];
        foreach ($commands as $args) {
            $in = fopen($this->dir, 'r');
            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            self::assertNotFalse($in);
            self::assertNotFalse($out);
            self::assertNotFalse($err);

            $status = Command::main($args, $in, $out, $err);
            rewind($out);
            rewind($err);
            self::assertSame(2, $status);
            self::assertSame('', stream_get_contents($out));
            self::assertSame("carve[input-unreadable]: <stdin>: cannot be read\n", stream_get_contents($err));

            fclose($in);
            fclose($out);
            fclose($err);
        }
    }
}
