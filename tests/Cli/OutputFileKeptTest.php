<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-053: a run that ends before it has a product leaves the file `--output` names as it was.
 */
final class OutputFileKeptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-kept-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        file_put_contents($this->dir . '/out', "old\n");
        file_put_contents($this->dir . '/good.crv', "good\n");
        file_put_contents($this->dir . '/loss.crv', "[x](javascript:x)\n");
        file_put_contents($this->dir . '/loss.html', '<p>a<script>x</script></p>');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    /**
     * @param int $status
     * @param array<string> $args
     */
    #[TestWith([2, ['render', 'missing.crv']])]
    #[TestWith([2, ['render', 'missing.crv', 'good.crv']])]
    #[TestWith([2, ['fmt', 'missing.crv']])]
    #[TestWith([2, ['flatten', 'missing.crv']])]
    #[TestWith([2, ['render', '--from-ast', 'good.crv']])]
    #[TestWith([1, ['render', '--strict-losses', 'loss.crv']])]
    #[TestWith([2, ['import', '--from', 'html', 'missing.html']])]
    #[TestWith([1, ['import', '--from', 'html', '--strict-losses', 'loss.html']])]
    public function testAFailedRunKeepsTheFile(int $status, array $args): void
    {
        self::assertSame($status, $this->carve($args));
        self::assertSame("old\n", file_get_contents($this->dir . '/out'));
    }

    /**
     * C2-T-017: what the files before a failure gave is written.
     */
    public function testTheProductsBeforeAFailureAreWritten(): void
    {
        self::assertSame(2, $this->carve(['render', 'good.crv', 'missing.crv']));
        self::assertSame("<p>good</p>\n", file_get_contents($this->dir . '/out'));
    }

    public function testAnEmptyProductBeforeAFailureIsWrittenToo(): void
    {
        file_put_contents($this->dir . '/empty.crv', '');

        self::assertSame(2, $this->carve(['render', '--to', 'markdown', 'empty.crv', 'missing.crv']));
        self::assertSame('', file_get_contents($this->dir . '/out'));
    }

    public function testAnIncompleteWriteIsAnError(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('needs /dev/full');
        }
        unlink($this->dir . '/out');
        symlink('/dev/full', $this->dir . '/out');

        self::assertSame(2, $this->carve(['render', 'good.crv']));
    }

    public function testTheInputMayBeTheOutput(): void
    {
        file_put_contents($this->dir . '/out', "* a\n");

        self::assertSame(0, $this->carve(['fmt', 'out']));
        self::assertNotSame('', file_get_contents($this->dir . '/out'));
    }

    /**
     * @param int $status
     * @param array<string> $files
     */
    #[TestWith([1, ['ok.html', 'out']])]
    #[TestWith([1, ['out', 'ok.html']])]
    #[TestWith([2, ['ok.html', 'missing.html', 'out']])]
    public function testAnImportKeepsAnInputWithoutProduct(int $status, array $files): void
    {
        $source = (string)file_get_contents($this->dir . '/loss.html');
        file_put_contents($this->dir . '/out', $source);
        file_put_contents($this->dir . '/ok.html', '<p>ok</p>');

        self::assertSame($status, $this->carve(['import', '--from', 'html', '--strict-losses', ...$files]));
        self::assertSame($source, file_get_contents($this->dir . '/out'));
    }

    public function testAnImportMayReplaceItsInput(): void
    {
        file_put_contents($this->dir . '/out', '<b>out</b>');
        file_put_contents($this->dir . '/ok.html', '<i>ok</i>');

        self::assertSame(0, $this->carve(['import', '--from', 'html', 'ok.html', 'out']));
        self::assertSame("/ok/\n*out*\n", file_get_contents($this->dir . '/out'));
    }

    /**
     * Standard input that the shell redirects from the output file is read before the file is replaced.
     *
     * @param array<string> $args
     * @param string $before
     * @param string $after
     */
    #[TestWith([['import', '--from', 'html', 'ok.html', '-'], '<b>out</b>', "/ok/\n*out*\n"])]
    #[TestWith([['import', '--from', 'html', '-', 'ok.html'], '<b>out</b>', "*out*\n/ok/\n"])]
    #[TestWith([['import', '--from', 'html'], '<b>out</b>', "*out*\n"])]
    #[TestWith([['render', 'good.crv', '-'], "*out*\n", "<p>good</p>\n<p><strong>out</strong></p>\n"])]
    public function testRedirectedInputMayBeTheOutput(array $args, string $before, string $after): void
    {
        file_put_contents($this->dir . '/ok.html', '<i>ok</i>');
        file_put_contents($this->dir . '/out', $before);

        self::assertSame(0, $this->carve($args, $this->dir . '/out'));
        self::assertSame($after, file_get_contents($this->dir . '/out'));
    }

    /**
     * @param int $status
     * @param array<string> $files
     */
    #[TestWith([1, ['ok.html', '-']])]
    #[TestWith([2, ['ok.html', 'missing.html', '-']])]
    public function testRedirectedInputWithoutProductIsKept(int $status, array $files): void
    {
        $source = (string)file_get_contents($this->dir . '/loss.html');
        file_put_contents($this->dir . '/out', $source);
        file_put_contents($this->dir . '/ok.html', '<p>ok</p>');

        self::assertSame($status, $this->carve(['import', '--from', 'html', '--strict-losses', ...$files], $this->dir . '/out'));
        self::assertSame($source, file_get_contents($this->dir . '/out'));
    }

    #[TestWith(['php://stdin'])]
    #[TestWith(['php://fd/0'])]
    public function testAStreamNameOfStandardInputMayBeTheOutput(string $name): void
    {
        file_put_contents($this->dir . '/ok.html', '<i>ok</i>');
        file_put_contents($this->dir . '/out', '<b>out</b>');
        $command = [
            PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'import', '--from', 'html', '-o', $this->dir . '/out',
            $this->dir . '/ok.html', $name,
        ];
        $process = proc_open($command, [['file', $this->dir . '/out', 'r']], $pipes);
        self::assertIsResource($process);

        self::assertSame(0, proc_close($process));
        self::assertSame("/ok/\n*out*\n", file_get_contents($this->dir . '/out'));
    }

    /**
     * A name of the output that no comparison has to recognize: every input is read before the file is opened.
     *
     * @param string $name With DIR for the test's folder.
     */
    #[TestWith(['php://filter/resource=DIR/out'])]
    #[TestWith(['php://filter/read=string.tolower/resource=file://DIR/out'])]
    #[TestWith(['DIR/missing/../out'])]
    #[TestWith(['file://DIR/missing/../out'])]
    public function testAnyNameOfTheOutputIsReadFirst(string $name): void
    {
        file_put_contents($this->dir . '/ok.html', '<i>ok</i>');
        file_put_contents($this->dir . '/out', '<b>out</b>');

        self::assertSame(0, $this->carve(['import', '--from', 'html', 'ok.html', str_replace('DIR', $this->dir, $name)]));
        self::assertSame("/ok/\n*out*\n", file_get_contents($this->dir . '/out'));
    }

    /**
     * @param string $command
     */
    #[TestWith(['render'])]
    #[TestWith(['flatten'])]
    #[RequiresPhpExtension('zlib')]
    public function testTheOtherCommandsReadEveryInputFirst(string $command): void
    {
        file_put_contents($this->dir . '/out', "*out*\n");
        $name = 'compress.zlib://' . $this->dir . '/out';

        self::assertSame(0, $this->carve([$command, '--include-root', $this->dir, 'good.crv', $name]));
        self::assertStringContainsString('out', (string)file_get_contents($this->dir . '/out'));
    }

    public function testAnIncludedFileMayBeTheOutput(): void
    {
        file_put_contents($this->dir . '/out', "old\n");
        file_put_contents($this->dir . '/main.crv', "{{ out }}\n");

        self::assertSame(0, $this->carve(['flatten', 'good.crv', 'main.crv']));
        self::assertSame("good\nold\n", file_get_contents($this->dir . '/out'));
    }

    public function testLargeProductsDoNotFillTheMemory(): void
    {
        $line = str_repeat('w', 20000) . "\n";
        file_put_contents($this->dir . '/big.crv', "```\n" . str_repeat($line, 50) . "```\n");
        $command = [PHP_BINARY, '-d', 'memory_limit=48M', dirname(__DIR__, 2) . '/bin/carve', 'render', '-o', $this->dir . '/out'];
        $process = proc_open([...$command, ...array_fill(0, 60, $this->dir . '/big.crv')], [], $pipes);
        self::assertIsResource($process);

        self::assertSame(0, proc_close($process));
        self::assertGreaterThan(60 * 50 * 20000, filesize($this->dir . '/out'));
    }

    /**
     * `link/../out` is beside the target of the link, where the segments alone name the output.
     */
    public function testAFileBehindALinkIsNotTheOutput(): void
    {
        mkdir($this->dir . '/a/b', 0777, true);
        symlink($this->dir . '/a/b', $this->dir . '/link');
        copy($this->dir . '/loss.html', $this->dir . '/a/out');
        file_put_contents($this->dir . '/ok.html', '<p>ok</p>');

        $status = $this->carve(['import', '--from', 'html', '--strict-losses', 'ok.html', $this->dir . '/link/../out']);
        $kept = (string)file_get_contents($this->dir . '/out');
        unlink($this->dir . '/a/out');
        rmdir($this->dir . '/a/b');
        rmdir($this->dir . '/a');

        self::assertSame(1, $status);
        self::assertSame("ok\n", $kept);
    }

    /**
     * @param int $status
     * @param array<string> $files
     */
    #[TestWith([1, ['ok.html', 'DIR/missing/../out']])]
    #[TestWith([2, ['ok.html', 'missing.html', 'DIR/missing/../out']])]
    #[TestWith([1, ['ok.html', 'php://filter/resource=DIR/out']])]
    #[TestWith([1, ['ok.html', 'file://localhostDIR/out']])]
    #[TestWith([2, ['ok.html', 'missing.html', 'php://filter/string.tolower/resource=DIR/missing/../out']])]
    public function testAnInputWithoutProductIsKeptUnderAnotherName(int $status, array $files): void
    {
        $source = (string)file_get_contents($this->dir . '/loss.html');
        file_put_contents($this->dir . '/out', $source);
        file_put_contents($this->dir . '/ok.html', '<p>ok</p>');
        $files = str_replace('DIR', $this->dir, $files);

        self::assertSame($status, $this->carve(['import', '--from', 'html', '--strict-losses', ...$files]));
        self::assertSame($source, file_get_contents($this->dir . '/out'));
    }

    public function testAMissingInputThatIsTheOutputIsNotCreated(): void
    {
        unlink($this->dir . '/out');
        file_put_contents($this->dir . '/ok.html', '<p>ok</p>');

        self::assertSame(2, $this->carve(['import', '--from', 'html', 'ok.html', $this->dir . '/missing/../out']));
        self::assertFileDoesNotExist($this->dir . '/out');
    }

    /**
     * Opening a pipe to look at it would block, or end its writer.
     */
    public function testAPipeBehindAFilterIsOpenedOnce(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('needs posix_mkfifo');
        }
        posix_mkfifo($this->dir . '/pipe', 0600);
        $reader = proc_open(['cat', $this->dir . '/pipe'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($reader);
        $carve = proc_open([
            PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'render',
            '-o', 'php://filter/resource=' . $this->dir . '/pipe', $this->dir . '/good.crv',
        ], [], $none);
        self::assertIsResource($carve);

        self::assertSame([0, 0], $this->exitCodes([$carve, $reader]));
        self::assertSame("<p>good</p>\n", stream_get_contents($pipes[1]));
    }

    public function testInputRedirectedFromAnotherFileHoldsNothingBack(): void
    {
        file_put_contents($this->dir . '/ok.html', '<p>ok</p>');

        self::assertSame(
            1,
            $this->carve(['import', '--from', 'html', '--strict-losses', 'ok.html', '-'], $this->dir . '/loss.html'),
        );
        self::assertSame("ok\n", file_get_contents($this->dir . '/out'));
    }

    /**
     * @param array<string> $command
     */
    #[TestWith([['import', '--from', 'html']])]
    #[TestWith([['render']])]
    public function testAnEmptyOutputPathIsUnwritable(array $command): void
    {
        [$in, $out, $err] = array_map(static fn () => fopen('php://memory', 'r+'), range(0, 2));
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);

        self::assertSame(2, Command::main([...$command, '--output=', $this->dir . '/good.crv'], $in, $out, $err));
        rewind($err);
        self::assertStringContainsString("carve[output-unwritable]: : cannot be written\n", (string)stream_get_contents($err));
    }

    public function testALinkAndThePermissionsStay(): void
    {
        rename($this->dir . '/out', $this->dir . '/target');
        chmod($this->dir . '/target', 0640);
        symlink($this->dir . '/target', $this->dir . '/out');

        self::assertSame(0, $this->carve(['render', 'good.crv']));
        self::assertTrue(is_link($this->dir . '/out'));
        self::assertSame("<p>good</p>\n", file_get_contents($this->dir . '/target'));
        self::assertSame(0640, fileperms($this->dir . '/target') & 0777);
    }

    /**
     * Waits ten seconds at most, then ends what still runs.
     *
     * @param array<resource> $processes
     *
     * @return array<int|null> The exit code of each, or null where it had to be ended.
     */
    private function exitCodes(array $processes): array
    {
        $codes = array_fill_keys(array_keys($processes), null);
        $deadline = microtime(true) + 10;
        while ($processes !== [] && microtime(true) < $deadline) {
            foreach ($processes as $key => $process) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $codes[$key] = $status['exitcode'];
                    unset($processes[$key]);
                }
            }
            usleep(10000);
        }
        foreach ($processes as $process) {
            proc_terminate($process, 9);
        }

        return $codes;
    }

    /**
     * @param array<string> $args The command with files of the test's folder, which hold a dot or name the output.
     * @param string|null $stdin The file standard input reads.
     */
    private function carve(array $args, ?string $stdin = null): int
    {
        $args = array_map(fn (string $arg): string => preg_match('/^\w+\.\w+$|^out$/', $arg) ? $this->dir . '/' . $arg : $arg, $args);
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = $i === 0 && $stdin !== null ? fopen($stdin, 'rb') : fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }

        return Command::main([...$args, '-o', $this->dir . '/out'], ...$streams);
    }
}
