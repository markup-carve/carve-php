<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-040: a product that standard output does not take fails the run with one line, and PHP adds no notice.
 */
final class FullStandardOutputTest extends TestCase
{
    /**
     * @var string
     */
    private const LINE = "carve[output-unwritable]: standard output: cannot be written\n";

    private string $dir;

    protected function setUp(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('needs /dev/full');
        }
        $this->dir = sys_get_temp_dir() . '/carve-full-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/tree', 0777, true);
        file_put_contents($this->dir . '/in.crv', "# Title\n\nText *bold*.\n");
        file_put_contents($this->dir . '/plain.crv', "Text\n");
        file_put_contents($this->dir . '/raw.crv', "Text `<b>`{=html}\n");
        file_put_contents($this->dir . '/lint.crv', "**bold**\n");
        file_put_contents($this->dir . '/in.md', "# Title\n\nText **bold**.\n");
        file_put_contents($this->dir . '/in.html', '<p>Text</p>');
        file_put_contents($this->dir . '/tree/a.md', "Text\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[TestWith(['in.crv'])]
    #[TestWith(['plain.crv'])]
    #[TestWith(['raw.crv'])]
    #[TestWith(['render in.crv'])]
    #[TestWith(['render raw.crv in.crv'])]
    #[TestWith(['render --to markdown in.crv'])]
    #[TestWith(['ast in.crv'])]
    #[TestWith(['ast --view render in.crv'])]
    #[TestWith(['import --from markdown in.md'])]
    #[TestWith(['import --from html in.html in.html'])]
    #[TestWith(['import --from gfm --directory tree --output out'])]
    #[TestWith(['fmt in.crv'])]
    #[TestWith(['fmt --diff lint.crv'])]
    #[TestWith(['flatten in.crv'])]
    #[TestWith(['lint lint.crv'])]
    #[TestWith(['lint --json lint.crv'])]
    #[TestWith(['lint --llms lint.crv'])]
    #[TestWith(['merge in.crv in.crv in.crv'])]
    #[TestWith(['merge --help'])]
    #[TestWith(['render --help'])]
    #[TestWith(['--help'])]
    #[TestWith(['--version'])]
    public function testAFullDeviceFailsTheRunWithOneLine(string $arguments): void
    {
        self::assertSame([2, self::LINE], $this->carve($arguments, '/dev/full'));
    }

    /**
     * The first failure stays the one that is reported.
     */
    public function testAFailureBeforeTheSummaryIsReportedAlone(): void
    {
        self::assertSame(
            [2, "carve[input-unreadable]: none.crv: cannot be read\n"],
            $this->carve('lint --llms lint.crv none.crv', '/dev/full'),
        );
    }

    #[TestWith(['render in.crv -o out'])]
    #[TestWith(['import --from markdown in.md -o out'])]
    public function testAnOutputFileNeedsNoStandardOutput(string $arguments): void
    {
        self::assertSame([0, ''], $this->carve($arguments, '/dev/full'));
    }

    /**
     * A reader such as `head` closes the pipe once it has what it wants.
     */
    public function testAClosedPipeEndsQuietly(): void
    {
        $source = $this->dir . '/long.crv';
        file_put_contents($source, str_repeat("a long line of text for the pipe\n\n", 20000));
        foreach (['render ', 'fmt ', ''] as $command) {
            $process = proc_open(
                PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/carve') . ' ' . $command . escapeshellarg($source),
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            fread($pipes[1], 10);
            fclose($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame([0, ''], [proc_close($process), $error], $command);
        }
    }

    /**
     * @return array{int, string}
     */
    private function carve(string $arguments, string $out): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', ...explode(' ', $arguments)];
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['pipe', 'w']], $pipes, $this->dir);
        self::assertIsResource($process);
        $err = (string)stream_get_contents($pipes[2]);

        return [proc_close($process), $err];
    }
}
