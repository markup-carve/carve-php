<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * C2-T-053: an output never replaces a file that an include of an input read, unless that file is an input as well.
 */
final class OutputOverIncludeTest extends TestCase
{
    private string $dir;

    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string)getcwd();
        $this->dir = (string)realpath(sys_get_temp_dir()) . '/carve-include-output-' . bin2hex(random_bytes(5));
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
     * @return iterable<string, array{string, array<string>}>
     */
    public static function refused(): iterable
    {
        yield 'CC-9834' => ['child.crv', ['render', 'main.crv']];
        yield 'CC-9835' => ['child.crv', ['flatten', 'main.crv']];
        yield 'CC-9836: behind a first input' => ['child.crv', ['render', 'first.crv', 'main.crv']];
        yield 'CC-9837: with a report' => ['child.crv', ['render', '--report-losses', 'new.json', 'main.crv']];
        yield 'CC-9838: nested' => ['sub/../sub/leaf.crv', ['render', 'nested.crv']];
        yield 'before an input that reads nothing' => ['child.crv', ['render', 'main.crv', 'first.crv']];
        yield 'the output is a link' => ['soft.crv', ['render', 'main.crv']];
        yield 'the output is a hard link' => ['hard.crv', ['render', 'main.crv']];
        yield 'the include is a link' => ['child.crv', ['render', 'linked.crv']];
        yield 'a linked folder' => ['folder/leaf.crv', ['render', 'nested.crv']];
        yield 'behind a folder that is missing' => ['none/../child.crv', ['render', 'main.crv']];
        yield 'an include as code' => ['child.crv', ['render', 'code.crv']];
        yield 'markdown' => ['child.crv', ['render', '--to', 'markdown', 'main.crv']];
        yield 'strict losses' => ['child.crv', ['render', '--strict-losses', 'lossy.crv']];
        yield 'strict' => ['child.crv', ['render', '--strict', 'lossy.crv']];
        yield 'a report over another included file' => [
            'sub/leaf.crv',
            ['render', '--report-losses', 'sub/mid.crv', 'first.crv', 'nested.crv'],
        ];
    }

    /**
     * @param string $output
     * @param array<string> $args
     */
    #[DataProvider('refused')]
    public function testTheRunWritesNothing(string $output, array $args): void
    {
        $before = $this->contents();
        $error = 'carve[usage]: --output names an included file: ' . $output . "\n";

        [$status, $out, $err] = $this->carve([...$args, '--output', $output]);

        self::assertSame([2, ''], [$status, $out]);
        self::assertStringStartsWith($error, $err);
        self::assertSame($before, $this->contents());
        self::assertFileDoesNotExist('new.json');
    }

    public function testAnOtherFileBehindALinkedFolderIsWritten(): void
    {
        mkdir('far/real', 0777, true);
        symlink('far/real', 'link');
        file_put_contents('far/child.crv', "d\n");

        self::assertSame(0, $this->carve(['render', '-o', 'link/../child.crv', 'main.crv'])[0]);
        // PHP follows the link, as the system does.
        self::assertStringEqualsFile('far/child.crv', "<p>a</p>\n<p>b</p>\n");
        self::assertStringEqualsFile('child.crv', "b\n");
    }

    public function testAnOpenStreamIsNoFile(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/carve');
        foreach (file_exists('/dev/stdout') ? ['/dev/stdout', 'php://stdout'] : ['php://stdout'] as $stream) {
            file_put_contents('child.crv', "b\n");
            exec($command . ' render -o ' . $stream . ' main.crv >>child.crv', $lines, $status);

            self::assertSame(0, $status, $stream);
            self::assertStringEqualsFile('child.crv', "b\n<p>a</p>\n<p>b</p>\n", $stream);
        }
    }

    public function testAFileThatIsNoTextStays(): void
    {
        file_put_contents('sub/leaf.crv', "a\0b");

        self::assertSame(2, $this->carve(['render', '-o', 'sub/leaf.crv', 'nested.crv'])[0]);
        self::assertStringEqualsFile('sub/leaf.crv', "a\0b");
    }

    public function testARunThatFailsAtTheIncludeLosesNoFile(): void
    {
        file_put_contents('both.crv', "{{ child.crv }}\n\n{{ missing.crv }}\n");
        foreach (['render', 'flatten'] as $command) {
            self::assertSame(2, $this->carve([$command, '-o', 'child.crv', 'first.crv', 'both.crv'])[0]);
            self::assertStringEqualsFile('child.crv', "b\n");
        }
    }

    /**
     * @return iterable<string, array{string, array<string>, int, string}>
     */
    public static function written(): iterable
    {
        yield 'CC-9839: a later input' => ['child.crv', ['render', 'main.crv', 'child.crv'], 0, "<p>a</p>\n<p>b</p>\n<p>b</p>\n"];
        yield 'CC-9840: an earlier input' => ['child.crv', ['render', 'child.crv', 'main.crv'], 0, "<p>b</p>\n<p>a</p>\n<p>b</p>\n"];
        yield 'CC-9841: fmt' => ['child.crv', ['fmt', 'main.crv'], 0, "a\n\n{{ child.crv }}\n"];
        yield 'CC-9842: a run that stops before' => ['child.crv', ['render', 'first.crv', 'missing.crv', 'main.crv'], 2, "<p>c</p>\n"];
        yield 'the input itself' => ['main.crv', ['render', 'main.crv'], 0, "<p>a</p>\n<p>b</p>\n"];
        yield 'a file that no include reads' => ['first.crv', ['render', 'main.crv'], 0, "<p>a</p>\n<p>b</p>\n"];
        yield 'a file that does not exist' => ['new.html', ['render', 'main.crv'], 0, "<p>a</p>\n<p>b</p>\n"];
        yield 'no includes' => ['child.crv', ['render', '--no-includes', 'first.crv'], 0, "<p>c</p>\n"];
    }

    /**
     * @param string $output
     * @param array<string> $args
     * @param int $status
     * @param string $product
     */
    #[DataProvider('written')]
    public function testTheOutputIsWritten(string $output, array $args, int $status, string $product): void
    {
        [$given, $out] = $this->carve([...$args, '--output', $output]);

        self::assertSame([$status, ''], [$given, $out]);
        self::assertStringEqualsFile($output, $product);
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
