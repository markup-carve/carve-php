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
 * C2-T-053 over every pair of spellings: a failed run changes no file that it refused or never read. What a spelling
 * reads is asked from PHP, not from the code under test.
 */
final class OutputIdentityTest extends TestCase
{
    /**
     * Each spelling with its form after C2-T-015.
     *
     * @var array<string, string>
     */
    private const NAMES = [
        'out' => 'out',
        './out' => 'out',
        'real/../out' => 'out',
        'missing/../out' => 'out',
        'missing/./x/../../out' => 'out',
        'link/../out' => 'out',
        'hop/../out' => 'out',
        'link/missing/../../out' => 'out',
        'gone/../out' => 'out',
        'real/out' => 'real/out',
        'link/../../real/out' => '../real/out',
        'missing/../link/out' => 'link/out',
        'soft' => 'soft',
        'hard' => 'hard',
    ];

    /**
     * @var array
     */
    /**
     * @var list<string>
     */
    private const PREFIXES = ['', 'DIR/', 'file://DIR/', 'FILE://localhostDIR/'];

    /**
     * @var array
     */
    /**
     * @var list<string>
     */
    private const FILES = ['out', 'real/out', 'real/deep/out'];

    private string $dir;

    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string)getcwd();
        $this->dir = (string)realpath(sys_get_temp_dir()) . '/carve-identity-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/real/deep', 0777, true);
        chdir($this->dir);
        symlink('real/deep', 'link');
        symlink('link', 'hop');
        symlink($this->dir . '/real/deep/none', 'gone');
        symlink('out', 'soft');
        touch('out');
        link('out', 'hard');
        file_put_contents('ok.html', '<p>ok</p>');
        file_put_contents('ok.crv', "ok\n");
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
     * @return array<string, array{array<string>, string}> The arguments before the last input, and what it holds.
     */
    public static function runs(): array
    {
        $html = '<p>%s<script>x</script></p>';
        $carve = "%s [x](javascript:x)\n";

        return [
            'import refuses it' => [['import', '--from', 'html', '--strict-losses', 'ok.html'], $html],
            'import never reads it' => [['import', '--from', 'html', 'ok.html', 'none.html'], $html],
            'render refuses it' => [['render', '--include-root', '.', '--strict-losses', 'ok.crv'], $carve],
            'render never reads it' => [['render', '--include-root', '.', 'ok.crv', 'none.crv'], $carve],
            'fmt never reads it' => [['fmt', 'ok.crv', 'none.crv'], $carve],
            'flatten never reads it' => [['flatten', '--include-root', '.', 'ok.crv', 'none.crv'], $carve],
        ];
    }

    /**
     * @param array<string> $args
     * @param string $source
     */
    #[DataProvider('runs')]
    public function testAnInputWithoutProductIsNeverOverwritten(array $args, string $source): void
    {
        $prefixes = $this->prefixes();
        $run = 0;
        foreach (array_keys(self::NAMES) as $input) {
            foreach (array_keys(self::NAMES) as $output) {
                $before = [];
                foreach (self::FILES as $file) {
                    $before[$file] = sprintf($source, $file);
                    file_put_contents($file, $before[$file]);
                }
                // Each pair gets one pair of prefixes; all of them come up for every name.
                $in = $prefixes[$run % 4] . $input;
                $out = $prefixes[intdiv($run++, 4) % 4] . $output;
                $read = $this->read($in);
                $written = $this->read($out);
                $case = $out . ' <- ' . $in;
                self::assertNotFalse($read, $case);
                self::assertNotFalse($written, $case);

                self::assertNotSame(0, $this->carve([...$args, '-o', $out, $in])[0], $case);
                foreach ($before as $file => $bytes) {
                    $after = (string)file_get_contents($file);
                    $replaced = $bytes === $written && $written !== $read;
                    self::assertSame(!$replaced, $after === $bytes, $case . ': ' . $file);
                }
            }
        }
    }

    /**
     * Where neither name leads to a file, the names decide, and a link in them does not.
     */
    public function testAMissingInputUnderTheNameOfTheOutputCreatesNothing(): void
    {
        unlink('hard');
        foreach (array_diff_key(self::NAMES, ['soft' => 1, 'hard' => 1]) as $input => $name) {
            foreach (['out' => 'out', 'real/out' => 'real/out', 'missing/../out' => 'out', 'link/../out' => 'out'] as $output => $own) {
                foreach ($this->prefixes() as $prefix) {
                    array_map(unlink(...), array_filter(self::FILES, is_file(...)));
                    $case = $output . ' <- ' . $prefix . $input;

                    self::assertSame(2, $this->carve(['import', '--from', 'html', '-o', $output, 'ok.html', $prefix . $input])[0], $case);
                    self::assertSame($name !== $own, array_filter(self::FILES, is_file(...)) !== [], $case);
                }
            }
        }
    }

    /**
     * `fopen()` reads nothing behind a file, so the names decide here too.
     */
    #[TestWith(['pointed/../out', 'out', 'real/out'])]
    #[TestWith(['./pointed/x/../../out', 'out', 'real/out'])]
    #[TestWith(['out/../real/out', 'real/out', 'out'])]
    public function testAnInputBehindAFileHasTheNameItSpells(string $input, string $same, string $other): void
    {
        symlink('real/out', 'pointed');
        foreach ($this->prefixes() as $prefix) {
            self::assertFalse(@file_get_contents($prefix . $input), $prefix . $input);
            foreach ([$same => 'kept', $other => "ok\n"] as $output => $expected) {
                file_put_contents($output, 'kept');

                self::assertSame(2, $this->carve(['import', '--from', 'html', '-o', $output, 'ok.html', $prefix . $input])[0]);
                self::assertSame($expected, file_get_contents($output), $output . ' <- ' . $prefix . $input);
            }
        }
    }

    /**
     * C2-T-011: a file is a path or `-`, so PHP's other names are refused before any input is read.
     *
     * @param string $name
     */
    #[TestWith(['php://filter/resource=DIR/out'])]
    #[TestWith(['PHP://filter/read=string.tolower/resource=DIR/out'])]
    #[TestWith(['php://fd/0'])]
    #[TestWith(['php://memory'])]
    #[TestWith(['data:text/html,x'])]
    #[TestWith(['data://text/html,x'])]
    #[TestWith(['glob://DIR/out'])]
    #[TestWith(['http://localhost:1/out'])]
    #[TestWith(['file://php://memory'])]
    public function testAStreamWrapperIsRefused(string $name): void
    {
        file_put_contents('out', 'old');
        $name = str_replace('DIR', $this->dir, $name);
        if (str_starts_with($name, 'file://')) {
            // `file://` without a path names nothing that PHP opens.
            self::assertFalse(@file_get_contents($name));
        }
        $merge = ['merge', $name, 'ok.crv', 'ok.crv'];
        $runs = [
            ['import', '--from', 'html', '-o', 'out', 'ok.html', $name],
            ['import', '--from', 'html', '-o', $name, 'ok.html'],
            ['import', '--from', 'html', '--report-losses', $name, 'ok.html'],
            ['import', '--from', 'gfm', '--directory', $name, '-o', 'new'],
            ['import', '--from', 'gfm', '--directory', 'real', '-o', $name],
            ['render', $name],
            ['render', '-o', 'out', 'ok.crv', $name],
            ['render', '-o', $name, 'ok.crv'],
            ['render', '--report-losses', $name, 'ok.crv'],
            ['render', '--include-root', $name, 'ok.crv'],
            ['fmt', '-o', 'out', 'ok.crv', $name],
            ['fmt', '--write', $name],
            ['flatten', '-o', 'out', 'ok.crv', $name],
            ['lint', $name],
            $merge,
        ];
        foreach ($runs as $args) {
            [$status, $out, $err] = $this->carve($args);
            $line = 'carve[usage]: ' . $name . ': a stream wrapper is not a file path' . "\n";

            self::assertSame([2, '', $line], [$status, $out, $err], implode(' ', $args));
            self::assertSame('old', file_get_contents('out'));
        }
    }

    #[TestWith(['compress.zlib'])]
    #[TestWith(['compress.bzip2'])]
    #[TestWith(['phar'])]
    public function testAWrapperOfAnExtensionIsRefused(string $wrapper): void
    {
        if (!in_array($wrapper, stream_get_wrappers(), true)) {
            self::markTestSkipped('needs ' . $wrapper);
        }
        $this->testAStreamWrapperIsRefused($wrapper . '://DIR/out');
    }

    /**
     * A refused name reaches no wrapper: a `stat()` of `http://` or `ftp://` would ask the server.
     */
    #[TestWith([['render', '--report-losses', 'spy://x', 'ok.crv']])]
    #[TestWith([['render', '--report-losses', 'report', '-o', 'spy://x', 'ok.crv']])]
    #[TestWith([['render', '--report-losses', 'report', '--report-includes', 'spy://x', 'ok.crv']])]
    #[TestWith([['render', '--report-losses', 'report', 'spy://x']])]
    #[TestWith([['import', '--from', 'html', '--report-losses', 'spy://x', 'ok.crv']])]
    #[TestWith([['import', '--from', 'html', '--report-losses', 'report', '-o', 'spy://x', 'ok.crv']])]
    #[TestWith([['import', '--from', 'html', '--report-losses', 'report', 'ok.crv', 'spy://x']])]
    #[TestWith([['import', '--from', 'gfm', '--report-losses', 'report', '--directory', 'spy://x', '-o', 'new']])]
    public function testARefusedWrapperIsNotAsked(array $args): void
    {
        $spy = new class {
            /**
             * @var resource|null
             */
            public $context;

            public static int $calls = 0;

            /**
             * @param string $name
             * @param array<mixed> $arguments
             */
            public function __call(string $name, array $arguments): bool
            {
                self::$calls++;

                return false;
            }
        };
        $spy::$calls = 0;
        stream_wrapper_register('spy', $spy::class);
        try {
            [$status, , $err] = $this->carve($args);
        } finally {
            stream_wrapper_unregister('spy');
        }

        self::assertSame([2, "carve[usage]: spy://x: a stream wrapper is not a file path\n"], [$status, $err]);
        self::assertSame(0, $spy::$calls);
    }

    /**
     * The standard streams stand only where they can be read or written.
     */
    public function testAStandardStreamIsRefusedInTheWrongPlace(): void
    {
        self::assertStringStartsWith('carve[usage]: php://stdout: ', $this->carve(['render', 'php://stdout'])[2]);
        self::assertStringStartsWith('carve[usage]: php://stdin: ', $this->carve(['render', '-o', 'php://stdin', 'ok.crv'])[2]);
        self::assertStringStartsWith('carve[usage]: ', $this->carve(['fmt', '--write', 'php://stdin'])[2]);
    }

    /**
     * C2-T-013: messages keep the path as given.
     */
    public function testAFileUriIsReadAsItsPath(): void
    {
        file_put_contents('main.crv', "{{ ok.crv }}\n[x](javascript:x)\n");
        $uri = 'file://' . $this->dir . '/main.crv';
        foreach ([['render', $uri], [$uri]] as $args) {
            [$status, $out, $err] = $this->carve($args);
            self::assertSame(0, $status, $err);
            self::assertStringStartsWith("<p>ok</p>\n", $out);
            self::assertStringStartsWith($uri . ':2:5: ', $err);
        }
        file_put_contents('main.crv', "**ok**\n");
        self::assertSame(0, $this->carve(['fmt', '--write', $uri])[0]);
        self::assertNotSame("**ok**\n", file_get_contents('main.crv'));
    }

    public function testFoldersAreReadFromAFileUriAsWell(): void
    {
        file_put_contents('real/a.md', "a\n");
        file_put_contents('main.crv', "{{ real/deep/x.crv }}\n");
        file_put_contents('real/deep/x.crv', "x\n");
        $uri = 'file://' . $this->dir;

        self::assertSame([0, "<p>x</p>\n", ''], $this->carve(['render', '--include-root', $uri, 'main.crv']));
        [$status, , $err] = $this->carve(['import', '--from', 'gfm', '--directory', $uri . '/none', '-o', $uri . '/new']);
        self::assertSame(2, $status);
        self::assertStringEndsWith('source is not a directory: ' . $uri . "/none\n", $err);
        [$status, $out] = $this->carve(['import', '--from', 'gfm', '--directory', $uri . '/real', '-o', $uri . '/new']);
        self::assertSame(0, $status);
        self::assertStringContainsString('Report: ' . $this->dir . '/new/', $out);
        self::assertStringEqualsFile('new/a.crv', "a\n");
    }

    /**
     * @param array<string> $args
     */
    #[TestWith([['import', '--from', 'gfm', '--directory', 'real', '-o', 'php://stdout']])]
    #[TestWith([['merge', 'none', 'ok.crv', 'php://stdin']])]
    #[TestWith([['render', '--include-root', 'php://stdin', 'ok.crv']])]
    public function testAStandardStreamIsNoFolderAndNoSideOfAMerge(array $args): void
    {
        file_put_contents('-', "dash\n");
        [$status, $out, $err] = $this->carve($args);

        self::assertSame([2, ''], [$status, $out]);
        self::assertStringStartsWith('carve[usage]: php://std', $err);
    }

    public function testAGitMergeWritesToAFileUri(): void
    {
        file_put_contents('theirs.crv', "new\n");
        copy('ok.crv', 'ours.crv');

        $ours = 'file://localhost' . $this->dir . '/ours.crv';
        self::assertSame([0, '', ''], $this->carve(['git', 'merge', 'ok.crv', $ours, 'theirs.crv']));
        self::assertStringEqualsFile('ours.crv', "new\n");
        self::assertSame([], glob('.carve-*'));
    }

    public function testAnEmptyReportPathIsUnwritable(): void
    {
        [$status, , $err] = $this->carve(['render', '--report-losses=', 'ok.crv']);

        self::assertSame([2, "carve[output-unwritable]: : cannot be written\n"], [$status, $err]);
    }

    public function testProductsReachTheStreamOfStandardOutput(): void
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'render', '-o', 'php://stdout', 'ok.crv'];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        self::assertSame("<p>ok</p>\n", stream_get_contents($pipes[1]));
        self::assertSame(0, proc_close($process));
    }

    /**
     * An existing file that standard output appends to is an input like any other.
     */
    public function testAnInputBehindStandardOutputIsKept(): void
    {
        $source = '<p>a<script>x</script></p>';
        file_put_contents('out', $source);
        $command = [
            PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'import', '--from', 'html', '--strict-losses',
            '-o', 'php://stdout', 'ok.html', 'missing/../out',
        ];
        $process = proc_open($command, [1 => ['file', 'out', 'a'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);

        self::assertSame(1, proc_close($process));
        self::assertSame($source, file_get_contents('out'));
    }

    /**
     * PHP's path cache fails a second open behind a link that leads nowhere, so each one starts without it.
     */
    private function read(string $path): string|false
    {
        clearstatcache(true);
        $bytes = @file_get_contents($path);
        clearstatcache(true);

        return $bytes;
    }

    /**
     * @return list<string>
     */
    private function prefixes(): array
    {
        return str_replace('DIR', $this->dir, self::PREFIXES);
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
