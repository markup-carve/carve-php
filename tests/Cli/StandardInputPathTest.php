<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A path that leads to the standard input of the process reads as `-` does (C2-T-011), from a pipe and from a file.
 */
final class StandardInputPathTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!file_exists('/dev/fd/0')) {
            self::markTestSkipped('needs /dev/fd');
        }
        $this->dir = sys_get_temp_dir() . '/carve-stdin-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        file_put_contents($this->dir . '/in', "# Title\n\n{{ other.crv }} [x](javascript:x)\n");
        symlink('/dev/stdin', $this->dir . '/link');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    #[TestWith(['render %s', '/dev/stdin'])]
    #[TestWith(['render %s', '/dev/fd/0'])]
    #[TestWith(['render %s', '/proc/self/fd/0'])]
    #[TestWith(['render %s', 'file:///dev/stdin'])]
    #[TestWith(['render %s', 'link'])]
    #[TestWith(['render --to markdown %s', '/dev/stdin'])]
    #[TestWith(['%s', '/dev/stdin'])]
    #[TestWith(['%s', 'link'])]
    #[TestWith(['ast %s', '/dev/stdin'])]
    #[TestWith(['fmt %s', '/dev/stdin'])]
    #[TestWith(['lint %s', '/dev/stdin'])]
    #[TestWith(['import --from markdown %s', '/dev/stdin'])]
    #[TestWith(['fmt --write %s', '/dev/stdin'])]
    public function testThePathReadsAsTheDash(string $arguments, string $path): void
    {
        foreach (['cat in | %s', '%s < in'] as $shell) {
            $expected = $this->carve($shell, sprintf($arguments, '-'));

            self::assertSame($expected, $this->carve($shell, sprintf($arguments, $path)), $shell);
        }
    }

    public function testAPipeIsRead(): void
    {
        self::assertSame([0, "<p>x</p>\n", ''], $this->carve('printf x | %s', 'render /dev/stdin'));
    }

    /**
     * `merge` reads its files by path.
     */
    public function testAMergeStillReadsARedirectedFile(): void
    {
        self::assertSame(
            $this->carve('%s', 'merge in in in'),
            $this->carve('%s < in', 'merge /dev/stdin in in'),
        );
    }

    /**
     * @return array{int, string, string}
     */
    private function carve(string $shell, string $arguments): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/carve') . ' ' . $arguments;
        $streams = [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        $process = proc_open(sprintf($shell, $command), $streams, $pipes, $this->dir);
        self::assertIsResource($process);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
