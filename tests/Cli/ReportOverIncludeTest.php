<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * C2-T-015: a report never replaces a file that an include of an input read.
 */
final class ReportOverIncludeTest extends TestCase
{
    private string $dir;

    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string)getcwd();
        $this->dir = (string)realpath(sys_get_temp_dir()) . '/carve-include-report-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/sub', 0777, true);
        chdir($this->dir);
        file_put_contents('main.crv', "a\n\n{{ child.crv }}\n");
        file_put_contents('child.crv', "b\n");
        file_put_contents('first.crv', "c\n");
        file_put_contents('nested.crv', "{{ sub/mid.crv }}\n");
        file_put_contents('sub/mid.crv', "{{ leaf.crv }}\n");
        file_put_contents('sub/leaf.crv', "b\n");
        file_put_contents('lossy.crv', "[x](javascript:x)\n\n{{ child.crv }}\n");
        file_put_contents('linked.crv', "{{ soft.crv }}\n");
        file_put_contents('code.crv', "{{ child.crv @code }}\n");
        symlink('child.crv', 'soft.crv');
        link('child.crv', 'hard.crv');
        symlink('sub', 'folder');
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        $entries = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            self::assertIsString($path);
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string, array<string>, string}>
     */
    public static function refused(): iterable
    {
        yield 'CC-9653' => ['child.crv', ['main.crv'], ''];
        yield 'CC-9654: nested, behind a first input' => ['sub/../sub/leaf.crv', ['first.crv', 'nested.crv'], "<p>c</p>\n"];
        yield 'CC-9658: before a missing input' => ['child.crv', ['main.crv', 'missing.crv'], ''];
        yield 'before an input that reads nothing' => ['child.crv', ['main.crv', 'first.crv'], ''];
        yield 'the file between' => ['sub/mid.crv', ['nested.crv'], ''];
        yield 'the report is a link' => ['soft.crv', ['main.crv'], ''];
        yield 'the report is a hard link' => ['hard.crv', ['main.crv'], ''];
        yield 'the include is a link' => ['child.crv', ['linked.crv'], ''];
        yield 'a linked folder' => ['folder/leaf.crv', ['nested.crv'], ''];
        yield 'an include as code' => ['child.crv', ['code.crv'], ''];
        yield 'markdown' => ['child.crv', ['--to', 'markdown', 'main.crv'], ''];
        yield 'plain text' => ['child.crv', ['--to', 'plain', 'first.crv', 'main.crv'], "c\n"];
        yield 'strict losses' => ['child.crv', ['--strict-losses', 'lossy.crv'], ''];
        yield 'a named root' => ['child.crv', ['--include-root', '.', 'main.crv'], ''];
    }

    /**
     * @param string $report
     * @param array<string> $args
     * @param string $product
     */
    #[DataProvider('refused')]
    public function testTheRunStopsAtTheInput(string $report, array $args, string $product): void
    {
        $before = $this->contents();
        foreach (['--report-losses', '--report-includes'] as $flag) {
            $error = 'carve[usage]: ' . $flag . ' names an included file: ' . $report . "\n";

            self::assertSame([2, $product, $error], $this->carve(['render', $flag, $report, ...$args]), $flag);
            self::assertSame($before, $this->contents(), $flag);
        }
    }

    /**
     * @param string $text
     * @param int $times
     */
    #[TestWith(["a\0b", 1])]
    #[TestWith(['a', 8_388_609])]
    public function testAFileThatIsReadAndRefusedStays(string $text, int $times): void
    {
        foreach (['main.crv' => 'child.crv', 'nested.crv' => 'sub/leaf.crv'] as $input => $file) {
            file_put_contents($file, str_repeat($text, $times));
            self::assertSame(2, $this->carve(['render', '--report-losses', $file, $input])[0]);
            self::assertSame(strlen($text) * $times, filesize($file));
        }
    }

    public function testNeitherReportIsWritten(): void
    {
        foreach ([['--report-losses', '--report-includes'], ['--report-includes', '--report-losses']] as [$a, $b]) {
            self::assertSame(2, $this->carve(['render', $a, 'new.json', $b, 'child.crv', 'main.crv'])[0]);
            self::assertFileDoesNotExist('new.json');
            self::assertStringEqualsFile('child.crv', "b\n");
        }
    }

    public function testStandardInputWithARoot(): void
    {
        $args = ['render', '--include-root', '.', '--report-losses', 'child.crv', '-'];

        self::assertSame([2, ''], array_slice($this->carve($args, "{{ child.crv }}\n"), 0, 2));
        self::assertStringEqualsFile('child.crv', "b\n");
    }

    /**
     * @param string $command
     */
    #[TestWith(['ast'])]
    #[TestWith(['diagnostics'])]
    public function testTheOtherCommandsWithAnIncludeReport(string $command): void
    {
        self::assertSame([2, ''], array_slice($this->carve([$command, '--report-includes', 'child.crv', 'main.crv']), 0, 2));
        self::assertStringEqualsFile('child.crv', "b\n");
    }

    public function testTheOutputIsNotWritten(): void
    {
        self::assertSame(2, $this->carve(['render', '-o', 'out.html', '--report-includes', 'child.crv', 'code.crv'])[0]);
        self::assertFileDoesNotExist('out.html');
        self::assertStringEqualsFile('child.crv', "b\n");
    }

    public function testAReportMayCreateTheFileOfAnIncludeThatWasNotRead(): void
    {
        file_put_contents('later.crv', "{{ new.json }}\n");

        self::assertSame(0, $this->carve(['ast', '--report-includes', 'new.json', 'later.crv'])[0]);
        self::assertStringStartsWith('{"files":[', (string)file_get_contents('new.json'));
    }

    /**
     * @param string $flag
     */
    #[TestWith(['--report-losses'])]
    #[TestWith(['--report-includes'])]
    public function testAFileNoIncludeReadsIsReplaced(string $flag): void
    {
        file_put_contents('other.crv', "d\n");
        $runs = [
            ['other.crv', ['main.crv'], "<p>a</p>\n<p>b</p>\n"],
            ['child.crv', ['first.crv'], "<p>c</p>\n"],
            ['child.crv', ['--no-includes', 'main.crv'], null],
            ['-', ['main.crv'], "<p>a</p>\n<p>b</p>\n"],
        ];
        foreach ($runs as [$report, $args, $product]) {
            file_put_contents('child.crv', "b\n");
            [$status, $out, $err] = $this->carve(['render', $flag, $report, ...$args]);

            self::assertSame(0, $status, $err);
            self::assertSame($product ?? $out, $out);
            self::assertStringStartsWith('{"files":[', $report === '-' ? $err : (string)file_get_contents($report));
        }
    }

    /**
     * @return array<string, string> The text of each file, by path.
     */
    private function contents(): array
    {
        $out = [];
        foreach ([...glob('*.crv') ?: [], ...glob('sub/*') ?: []] as $path) {
            $out[$path] = (string)file_get_contents($path);
        }

        return $out;
    }

    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private function carve(array $args, string $input = ''): array
    {
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }
        fwrite($streams[0], $input);
        rewind($streams[0]);
        $status = Command::main($args, ...$streams);
        rewind($streams[1]);
        rewind($streams[2]);

        return [$status, (string)stream_get_contents($streams[1]), (string)stream_get_contents($streams[2])];
    }
}
