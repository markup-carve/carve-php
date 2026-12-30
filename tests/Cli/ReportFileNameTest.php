<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A report that cannot hold the name of an input is `output-unwritable`, and the products before it are written.
 */
final class ReportFileNameTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (in_array(PHP_OS_FAMILY, ['Windows', 'Darwin'], true)) {
            self::markTestSkipped('the file system takes no such name');
        }
        $this->dir = sys_get_temp_dir() . '/carve-name-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/docs', 0777, true);
        file_put_contents($this->dir . '/a.html', '<b>a</b>');
        file_put_contents($this->dir . "/\xff.html", '<b>b</b><script>x</script>');
        file_put_contents($this->dir . '/a.crv', "a\n");
        file_put_contents($this->dir . "/\xff.crv", "[x](javascript:x)\n");
        file_put_contents($this->dir . "/docs/\xff.md", "a\n");
        file_put_contents($this->dir . '/out', 'kept');
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }
        $entries = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            self::assertIsString($path);
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
    }

    #[TestWith(['DIR/report'])]
    #[TestWith(['-'])]
    public function testAnImportKeepsTheProductsBeforeTheName(string $report): void
    {
        $args = ['import', '--from', 'html', '--report-losses', $report, 'DIR/a.html', "DIR/\xff.html", 'DIR/a.html'];

        [$status, $out, $err] = $this->carve([...$args, '-o', 'DIR/out']);

        self::assertSame([2, ''], [$status, $out]);
        self::assertStringEqualsFile($this->dir . '/out', "*a*\n");
        self::assertFileDoesNotExist($this->dir . '/report');
        $lines = explode("\n", rtrim($err));
        self::assertCount(2, $lines);
        self::assertStringStartsWith($this->named("carve[output-unwritable]: {$report}: cannot be written: DIR/\xff.html: "), $lines[0]);
        self::assertStringStartsWith($this->named("DIR/\xff.html:1:9: warning "), $lines[1]);

        self::assertSame([2, "*a*\n"], array_slice($this->carve($args), 0, 2));
    }

    public function testAnImportKeepsAnOutputThatIsTheRefusedInput(): void
    {
        $file = "DIR/\xff.html";
        $args = ['import', '--from', 'html', '--report-losses', 'DIR/report', '-o', $file, 'DIR/a.html', $file];

        self::assertSame(2, $this->carve($args)[0]);
        self::assertStringEqualsFile($this->dir . "/\xff.html", '<b>b</b><script>x</script>');
    }

    #[TestWith(['--report-losses'])]
    #[TestWith(['--report-includes'])]
    public function testARenderKeepsItsProducts(string $flag): void
    {
        file_put_contents($this->dir . "/\xff.crv", "{{ a.crv }}\n");
        [$status, , $err] = $this->carve(['render', $flag, 'DIR/report', '-o', 'DIR/out', 'DIR/a.crv', "DIR/\xff.crv"]);

        self::assertSame(2, $status);
        self::assertStringEqualsFile($this->dir . '/out', "<p>a</p>\n<p>a</p>\n");
        self::assertFileDoesNotExist($this->dir . '/report');
        self::assertStringStartsWith($this->named('carve[output-unwritable]: DIR/report: cannot be written: '), $err);
    }

    public function testLintJsonNamesTheFailure(): void
    {
        [$status, $out, $err] = $this->carve(['lint', '--json', "DIR/\xff.crv"]);

        self::assertSame([2, ''], [$status, $out]);
        self::assertStringStartsWith('carve[output-unwritable]: <stdout>: cannot be written: ', $err);
    }

    /**
     * @param array<string> $flags
     */
    #[TestWith([[]])]
    #[TestWith([['--report-losses', 'DIR/report']])]
    public function testADirectoryImportWritesNothing(array $flags): void
    {
        $args = ['import', '--from', 'gfm', '--directory', 'DIR/docs', '-o', 'DIR/new', ...$flags];

        [$status, , $err] = $this->carve($args);

        self::assertSame(2, $status);
        self::assertStringStartsWith('carve[output-unwritable]: ', $err);
        self::assertFileDoesNotExist($this->dir . '/new');
        self::assertSame([], glob($this->dir . '/.new*'));
    }

    /**
     * @param array<string> $args With DIR for the test's folder.
     *
     * @return array{int, string, string}
     */
    private function carve(array $args): array
    {
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }
        $status = Command::main(array_map($this->named(...), $args), ...$streams);
        rewind($streams[1]);
        rewind($streams[2]);

        return [$status, (string)stream_get_contents($streams[1]), (string)stream_get_contents($streams[2])];
    }

    private function named(string $text): string
    {
        return str_replace('DIR', $this->dir, $text);
    }
}
