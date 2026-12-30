<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-015, C2-T-053: a report path that leads to an input, the output or the other report is refused.
 */
final class OutputPathCollisionTest extends TestCase
{
    private string $dir;

    private string $before;

    protected function setUp(): void
    {
        $this->before = (string)getcwd();
        $this->dir = sys_get_temp_dir() . '/carve-collision-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        chdir($this->dir);
        file_put_contents('b.crv', "b\n");
        file_put_contents('c.crv', "c\n");
        file_put_contents('a.html', '<p>a<script>x</script></p>');
        link('b.crv', 'hard');
        symlink('b.crv', 'blnk');
        symlink('blnk', 'blnk2');
        symlink('out', 'lnk');
        symlink('lnk', 'lnk2');
        symlink('loop', 'loop');
        symlink('/dev/null', 'null');
    }

    protected function tearDown(): void
    {
        chdir($this->before);
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    /**
     * @param array<string> $args
     */
    #[TestWith([['render', '--report-includes', 'r.json', '--report-losses', './r.json', 'missing.crv']])]
    #[TestWith([['render', '-o', 'r.json', '--report-losses', 'r.json', 'missing.crv']])]
    #[TestWith([['render', '--report-losses', 'b.crv', 'b.crv']])]
    #[TestWith([['b.crv', '--report-losses', 'b.crv']])]
    #[TestWith([['render', '--report-includes', 'none/../b.crv', 'b.crv']])]
    #[TestWith([['render', '--report-losses', 'c.crv', 'b.crv', 'c.crv']])]
    #[TestWith([['render', '--report-losses', 'blnk2', 'b.crv']])]
    #[TestWith([['render', '--report-losses', 'b.crv', 'blnk2']])]
    #[TestWith([['render', '--report-losses', 'hard', 'b.crv']])]
    #[TestWith([['render', '--report-losses', 'missing.crv', 'missing.crv']])]
    #[TestWith([['render', '--report-losses', 'loop', 'loop']])]
    #[TestWith([['render', '-o', 'out', '--report-losses', 'lnk2', 'b.crv']])]
    #[TestWith([['render', '-o', 'lnk2', '--report-includes', 'out', 'b.crv']])]
    #[TestWith([['render', '--report-includes', 'out', '--report-losses', 'lnk', 'b.crv']])]
    #[TestWith([['ast', '--report-includes', 'b.crv', 'b.crv']])]
    #[TestWith([['render', '--report-losses', 'hard', 'none/../b.crv']])]
    #[TestWith([['render', '-o', '-', '--report-losses', './-', 'b.crv']])]
    #[TestWith([['import', '--from', 'html', '-o', '-', '--report-losses', './-', 'a.html']])]
    #[TestWith([['import', '--from', 'gfm', '--directory', '.', '-o', 'out', '--report-losses', 'c.crv']])]
    #[TestWith([['import', '--from', 'gfm', '--directory', '.', '-o', 'out', '--report-losses', 'blnk2']])]
    #[TestWith([['import', '--from', 'html', '--strict-losses', '--report-losses', 'a.html', 'a.html']])]
    #[TestWith([['import', '--from', 'html', '-o', 'out', '--report-losses', 'lnk', 'a.html']])]
    #[TestWith([['import', '--from', 'gfm', '--directory', 'b.crv', '-o', 'out', '--report-losses', 'hard']])]
    public function testACollisionIsRefusedBeforeInput(array $args): void
    {
        $files = $this->files();
        [$status, $out, $err] = $this->carve($args);

        self::assertSame([2, ''], [$status, $out]);
        self::assertStringStartsWith('carve[usage]:', $err);
        self::assertSame($files, $this->files());
    }

    public function testAnAliasOfAFolderFileIsRefused(): void
    {
        mkdir('src');
        file_put_contents('src/doc.md', "# a\n");
        link('src/doc.md', 'alias');
        foreach (['src/doc.md', 'src/none/../doc.md', 'file://' . $this->dir . '/src/doc.md', 'alias'] as $report) {
            [$status] = $this->carve(['import', '--from', 'gfm', '--directory', 'src', '-o', 'out', '--report-losses', $report]);

            self::assertSame(2, $status, $report);
            self::assertStringEqualsFile('src/doc.md', "# a\n");
        }
        if (is_dir('/proc/self/fd')) {
            $command = 'exec "$0" "$1" import --from gfm --directory src -o out --report-losses /proc/self/fd/3/doc.md 3<src';
            $process = proc_open(
                ['sh', '-c', $command, PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve'],
                [1 => ['file', 'log', 'w'], 2 => ['redirect', 1]],
                $pipes,
            );
            self::assertIsResource($process);
            self::assertSame(2, proc_close($process));
            self::assertStringEqualsFile('src/doc.md', "# a\n");
        }
        unlink('src/doc.md');
        rmdir('src');
    }

    public function testAReportMayBeTheTargetOfASkippedLink(): void
    {
        mkdir('src');
        file_put_contents('src/doc.md', "# a\n");
        symlink('../r.json', 'src/latest');
        [$status, , $err] = $this->carve(['import', '--from', 'gfm', '--directory', 'src', '-o', 'out', '--report-losses', 'r.json']);
        self::assertSame([0, true], [$status, is_file('r.json')], $err);
        array_map(unlink(...), ['src/doc.md', 'src/latest', ...array_filter((array)glob('out/*'), is_string(...))]);
        rmdir('src');
        rmdir('out');
    }

    public function testAFileUriIsThePathBehindIt(): void
    {
        [$status] = $this->carve(['render', '--report-losses', 'file://' . $this->dir . '/b.crv', 'b.crv']);

        self::assertSame(2, $status);
        self::assertStringEqualsFile('b.crv', "b\n");
    }

    /**
     * @param array<string> $args
     */
    #[TestWith([['render', '-o', 'b.crv', '--report-losses', 'r.json', 'b.crv']])]
    #[TestWith([['render', '-o', 'lnk', '--report-losses', 'r.json', 'b.crv']])]
    #[TestWith([['render', '--report-includes', '-', '--report-losses', '-', 'b.crv']])]
    #[TestWith([['render', '--report-includes', '/dev/null', '--report-losses', 'null', 'b.crv']])]
    public function testOtherPathsAreWritten(array $args): void
    {
        self::assertSame(0, $this->carve($args)[0]);
    }

    /**
     * @param string $output
     * @param string $report
     */
    #[TestWith(['/dev/stdout', '/dev/stderr'])]
    #[TestWith(['/dev/fd/1', '/proc/self/fd/2'])]
    #[TestWith(['/dev/stdout', 'log'])]
    public function testOpenStreamsMayShareAFile(string $output, string $report): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('needs /proc/self/fd');
        }
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'render', 'b.crv', '-o', $output, '--report-losses', $report];
        $process = proc_open($command, [1 => ['file', 'log', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);

        self::assertSame(0, proc_close($process));
        self::assertStringNotContainsString('carve[', (string)file_get_contents('log'));
    }

    /**
     * @return array<string, string|false>
     */
    private function files(): array
    {
        $files = [];
        foreach ((array)scandir('.') as $name) {
            $files[(string)$name] = is_file((string)$name) ? file_get_contents((string)$name) : false;
        }

        return $files;
    }

    /**
     * @param array<string> $args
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
        $status = Command::main($args, ...$streams);
        rewind($streams[1]);
        rewind($streams[2]);

        return [$status, (string)stream_get_contents($streams[1]), (string)stream_get_contents($streams[2])];
    }
}
