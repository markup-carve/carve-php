<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * An output or report path that names an open stream of the process is that stream, whatever is behind it.
 */
final class OpenStreamPathTest extends TestCase
{
    /**
     * @var string
     */
    private const PRODUCT = "<p><a href=\"\">x</a></p>\n";

    private string $dir;

    protected function setUp(): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('needs /proc/self/fd');
        }
        $this->dir = sys_get_temp_dir() . '/carve-stream-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        file_put_contents($this->dir . '/in.crv', "[x](javascript:x)\n");
        file_put_contents($this->dir . '/in.html', '<b>b</b>');
        symlink('/dev/stdout', $this->dir . '/link');
        symlink('link', $this->dir . '/link2');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            $entries = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME);
            /** @var string $entry */
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                is_dir($entry) && !is_link($entry) ? rmdir($entry) : unlink($entry);
            }
            rmdir($this->dir);
        }
    }

    #[TestWith(['/dev/stdout'])]
    #[TestWith(['/dev/../dev//stdout'])]
    #[TestWith(['file:///dev/stdout'])]
    #[TestWith(['/dev/fd/1'])]
    #[TestWith(['/proc/self/fd/1'])]
    #[TestWith(['/proc/thread-self/fd/1'])]
    #[TestWith(['link'])]
    #[TestWith(['link2'])]
    public function testOutputToAPipe(string $output): void
    {
        self::assertSame($this->pipe('render in.crv'), $this->pipe('render in.crv -o ' . $output));
        self::assertSame([0, self::PRODUCT], array_slice($this->pipe('render in.crv -o ' . $output), 0, 2));
        self::assertSame([0, "*b*\n", ''], $this->pipe('import --from html in.html -o ' . $output));
    }

    public function testNoStreamIsReachedBehindAFile(): void
    {
        symlink('in.crv', $this->dir . '/pointed');

        $error = 'carve[output-unwritable]: pointed/../link: cannot be written';
        self::assertSame([2, '', $error . "\n"], $this->pipe('import --from html in.html -o pointed/../link'));
    }

    public function testALargeOutputToAPipe(): void
    {
        file_put_contents($this->dir . '/in.crv', $text = str_repeat("line of text\n\n", 20_000) . "end\n");

        self::assertSame([0, $text, ''], $this->pipe('fmt in.crv -o /dev/stdout'));
    }

    public function testTheOutputIsAppendedWhereTheShellAppends(): void
    {
        file_put_contents($this->dir . '/log', "before\n");

        self::assertSame(0, $this->pipe('render in.crv -o /dev/stdout >>log')[0]);
        self::assertStringEqualsFile($this->dir . '/log', "before\n" . self::PRODUCT);
    }

    #[TestWith(['render in.crv --report-losses'])]
    #[TestWith(['render in.crv --report-includes'])]
    #[TestWith(['import --from html in.html --report-losses'])]
    public function testAReportToAPipe(string $command): void
    {
        [$status, $out, $err] = $this->pipe($command . ' /dev/stderr', 2);

        self::assertSame(0, $status, $err);
        self::assertStringEndsWith("\n", $out);
        self::assertStringContainsString('{"files":[{"file":"in.', $err);
        self::assertStringNotContainsString('carve[', $err);
    }

    public function testAClosedStreamIsUnwritable(): void
    {
        [$status, , $err] = $this->pipe('render in.crv -o /dev/fd/77');

        self::assertSame([2, "carve[output-unwritable]: /dev/fd/77: cannot be written\n"], [$status, explode('in.crv:', $err)[0]]);
    }

    /**
     * PHP follows a link before the `..` behind it, so the name can look like a stream and be a file.
     */
    public function testAParentSegmentBehindALinkLeavesItsTarget(): void
    {
        $up = substr_count($this->dir, '/') + 1;
        mkdir($this->dir . '/dev');
        mkdir($this->dir . '/deep' . str_repeat('/d', $up - 1), recursive: true);
        symlink('deep' . str_repeat('/d', $up - 1), $this->dir . '/folder');
        $path = 'folder/' . str_repeat('../', $up) . 'dev/stdout';

        self::assertSame([0, ''], array_slice($this->pipe('render in.crv -o ' . $path), 0, 2));
        self::assertStringEqualsFile($this->dir . '/dev/stdout', self::PRODUCT);
    }

    public function testAParentSegmentBehindALinkLeadsToAStream(): void
    {
        symlink('/proc/self', $this->dir . '/process');

        self::assertSame([0, self::PRODUCT], array_slice($this->pipe('render in.crv -o process/../self/fd/1'), 0, 2));
    }

    /**
     * PHP gives the number of a closed stream to the next file it opens, such as the one that holds a large product.
     */
    #[TestWith(['fmt large.crv -o /dev/fd/4'])]
    #[TestWith(['import --from html large.html -o /dev/fd/4'])]
    #[TestWith(['import --from html large.html -o out --report-losses /dev/fd/4'])]
    #[TestWith(['import --from html LOSSES.html --report-losses /dev/fd/4'])]
    #[TestWith(['render LOSSES.crv --report-losses /dev/fd/4'])]
    public function testAClosedStreamIsNotAFileThatPhpOpensLater(string $command): void
    {
        $text = str_repeat('word ', 500_000);
        file_put_contents($this->dir . '/large.crv', $text . "end\n");
        file_put_contents($this->dir . '/large.html', '<p>' . $text . 'end</p>');
        // A long name stands on every line, so few losses fill the memory for the lines that wait.
        file_put_contents($this->dir . '/losses.html', str_repeat('<p>a<script>x</script></p>', 100));
        file_put_contents($this->dir . '/losses.crv', str_repeat("[x](javascript:x)\n\n", 100));
        // PHP reads the program from 3.
        $command = (string)preg_replace_callback(
            '~LOSSES(\S+)~',
            static fn (array $match): string => str_repeat(str_repeat('./', 1900) . 'losses' . $match[1] . ' ', 7),
            $command,
        ) . ' 3>&- 4>&-';
        $line = "carve[output-unwritable]: /dev/fd/4: cannot be written\n";
        [$status, , $err] = $this->pipe($command);

        self::assertSame([2, $line], [$status, substr($err, 0, strlen($line))]);
    }

    /**
     * C2-T-015
     */
    public function testReportsToStandardErrorKeepTheOrderOfTheFlags(): void
    {
        $losses = $this->pipe('render in.crv --report-losses -', 2)[2];
        $includes = $this->pipe('render in.crv --report-includes -', 2)[2];
        [$losses, $includes] = [strstr($losses, '{'), strstr($includes, '{')];

        self::assertNotSame($losses, $includes);
        self::assertStringEndsWith($losses . $includes, $this->pipe('render in.crv --report-losses - --report-includes -', 2)[2]);
        self::assertStringEndsWith($includes . $losses, $this->pipe('render in.crv --report-includes - --report-losses -', 2)[2]);
        // C2-T-009: the last of two equal flags counts, and so does its place.
        $repeated = '--report-includes ignored --report-losses - --report-includes -';
        self::assertStringEndsWith($losses . $includes, $this->pipe('render in.crv ' . $repeated, 2)[2]);
    }

    /**
     * C2-T-039: what the run writes to standard error under a path waits for the failure line, as with `-`.
     */
    #[TestWith(['render in.crv --report-losses %s --report-includes no/report', 'no/report', '{"files":'])]
    #[TestWith(['render in.crv none -o %s', 'none', '<p>'])]
    #[TestWith(['render in.crv -o %s --report-losses no/report', 'no/report', '<p>'])]
    #[TestWith(['import --from html in.html none -o %s', 'none', '*b*'])]
    #[TestWith(['import --from html in.html -o %s --report-losses no/report', 'no/report', '*b*'])]
    public function testTheFailureLineComesBeforeTextForStandardError(string $command, string $failed, string $text): void
    {
        symlink('/dev/stderr', $this->dir . '/error');
        foreach (['/dev/stderr', '/dev/fd/2', '/proc/self/fd/2', 'error'] as $path) {
            [$status, , $err] = $this->pipe(sprintf($command, $path), 2);

            self::assertSame(2, $status);
            self::assertMatchesRegularExpression('~^carve\[[a-z-]+\]: ' . $failed . ': [^{<*]*' . preg_quote($text) . '~', $err);
        }
    }

    #[TestWith(['render in.crv --report-losses'])]
    #[TestWith(['import --from html losses.html --report-losses'])]
    public function testAReportToStandardErrorFollowsTheDiagnostics(string $command): void
    {
        file_put_contents($this->dir . '/losses.html', '<p>a<script>x</script></p>');

        self::assertStringContainsString("\n{\"files\":", $this->pipe($command . ' -', 2)[2]);
        self::assertSame($this->pipe($command . ' -', 2), $this->pipe($command . ' /dev/stderr', 2));
    }

    #[TestWith(['render in.crv --report-losses /dev/stderr'])]
    #[TestWith(['render in.crv --report-losses -'])]
    #[TestWith(['render in.crv -o /dev/stderr'])]
    #[TestWith(['import --from html in.html --report-losses /dev/stderr'])]
    #[TestWith(['import --from html in.html -o /dev/stderr'])]
    public function testTextLostOnStandardErrorFailsTheRun(string $command): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('needs /dev/full');
        }

        self::assertSame(2, $this->pipe($command . ' 2>/dev/full')[0]);
    }

    /**
     * The second tree has a node that Carve cannot spell, so the run ends with an exception and status 1.
     */
    #[TestWith(['2>/dev/full', 2])]
    #[TestWith(['2>&-', 2])]
    #[TestWith(['', 1])]
    public function testAProductLostOnStandardErrorOutranksARefusedFile(string $redirect, int $expected): void
    {
        $paragraph = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]];
        $group = static fn (array $child): array => [
            'type' => 'figure_group',
            'children' => [$child],
            'caption' => ['type' => 'caption', 'children' => [$paragraph]],
        ];
        foreach (['good' => $paragraph, 'refused' => $group($group($paragraph))] as $name => $node) {
            $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$node]];
            file_put_contents($this->dir . '/' . $name . '.json', json_encode($tree));
        }
        [$status, , $err] = $this->pipe('fmt --from-ast good.json refused.json -o /dev/stderr ' . $redirect);

        self::assertSame($expected, $status);
        if ($redirect === '') {
            self::assertMatchesRegularExpression('~^carve\\[writer-refused\\]: .*\\nx\\n$~s', $err);
        }
    }

    /**
     * @param string $command
     * @param int $piped The stream that is a pipe, 1 or 2. The other one is a file.
     *
     * @return array{int, string, string} The status, standard output and standard error.
     */
    private function pipe(string $command, int $piped = 1): array
    {
        $file = $this->dir . '/other';
        $streams = [$piped => ['pipe', 'w'], 3 - $piped => ['file', $file, 'w']];
        $shell = ['sh', '-c', 'exec "$0" "$1" ' . $command, PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve'];
        $process = proc_open($shell, $streams, $pipes, $this->dir);
        self::assertIsResource($process);
        $text = (string)stream_get_contents($pipes[$piped]);
        $status = proc_close($process);
        $other = (string)file_get_contents($file);

        return $piped === 1 ? [$status, $text, $other] : [$status, $other, $text];
    }
}
