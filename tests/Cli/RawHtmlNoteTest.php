<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-052: one line on standard error per run that escaped raw HTML.
 */
final class RawHtmlNoteTest extends TestCase
{
    /**
     * @var string
     */
    private const NOTE = "carve: raw HTML escaped; pass --raw-html to allow it\n";

    /**
     * @var array<string, string>
     */
    private const FILES = [
        'raw.crv' => "Text.\n\n``` =html\n<b>x</b>\n```\n",
        'inline.crv' => "Text `<i>`{=html} end.\n",
        'include.crv' => "{{ raw.crv }}\n",
        'plain.crv' => "Text.\n\n```html\n<b>x</b>\n```\n",
        'latex.crv' => "a `<i>`{=html} `x`{=latex}\n",
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-raw-note-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (self::FILES as $name => $source) {
            file_put_contents($this->dir . '/' . $name, $source);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::FILES) as $name) {
            unlink($this->dir . '/' . $name);
        }
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{array<string>, array<string>, bool}> The flags, the files and whether the note stands.
     */
    public static function runs(): array
    {
        return [
            'block' => [['render'], ['raw.crv'], true],
            'span' => [['render'], ['inline.crv'], true],
            'included' => [['render'], ['include.crv'], true],
            'several files' => [['render'], ['raw.crv', 'plain.crv', 'inline.crv'], true],
            'readonly renderer' => [['render', '--source-lines'], ['raw.crv'], true],
            'roundtrip' => [['render', '--roundtrip'], ['inline.crv'], true],
            'document transform' => [['render', '--extensions', '["carve.cite"]'], ['raw.crv'], true],
            'allowed' => [['render', '--raw-html'], ['raw.crv', 'inline.crv'], false],
            'no raw HTML' => [['render'], ['plain.crv'], false],
            'no HTML output' => [['fmt'], ['raw.crv'], false],
        ];
    }

    /**
     * @param array<string> $flags
     * @param array<string> $files
     * @param bool $noted
     */
    #[DataProvider('runs')]
    public function testTheNoteStandsOncePerRun(array $flags, array $files, bool $noted): void
    {
        [$status, , $err] = $this->callCli([...$flags, ...$this->paths($files)]);

        self::assertSame([0, $noted ? self::NOTE : ''], [$status, $err]);
    }

    public function testTheNoteStandsWhenALaterInputStopsTheRun(): void
    {
        $missing = $this->dir . '/missing.crv';
        [$status, , $err] = $this->callCli(['render', ...$this->paths(['raw.crv']), $missing]);

        self::assertSame([2, 'carve[input-unreadable]: ' . $missing . ": cannot be read\n" . self::NOTE], [$status, $err]);
    }

    public function testAReportOnStandardErrorEndsIt(): void
    {
        [$status, , $err] = $this->callCli(['render', '--report-includes', '-', ...$this->paths(['raw.crv'])]);

        self::assertSame(0, $status);
        self::assertStringStartsWith(self::NOTE . '{', $err);
    }

    public function testAReportThatCannotBeWrittenComesFirst(): void
    {
        $report = $this->dir . '/missing/report.json';
        [$status, , $err] = $this->callCli([
            'render', '--report-losses', '-', '--report-includes', $report, ...$this->paths(['raw.crv']),
        ]);

        self::assertSame(2, $status);
        self::assertSame('carve[output-unwritable]: ' . $report . ": cannot be written\n" . self::NOTE, $err);
    }

    public function testARefusedRenderHasNoNote(): void
    {
        [$status, $out, $err] = $this->callCli(['render', '--strict-losses', ...$this->paths(['latex.crv'])]);

        self::assertSame([1, ''], [$status, $out]);
        self::assertStringNotContainsString(self::NOTE, $err);
    }

    #[DataProvider('coldFiles')]
    public function testTheBinaryPrintsTheNoteForASingleFile(string $file): void
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', $this->dir . '/' . $file], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame([0, self::NOTE], [proc_close($process), $err]);
        self::assertSame("<p>Text.</p>\n<pre><code class=\"language-html\">&lt;b&gt;x&lt;/b&gt;\n</code></pre>\n", $out);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function coldFiles(): array
    {
        return ['source' => ['raw.crv'], 'include' => ['include.crv']];
    }

    /**
     * @param array<string> $files
     *
     * @return array<string>
     */
    private function paths(array $files): array
    {
        return array_map(fn (string $file): string => $this->dir . '/' . $file, $files);
    }

    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private function callCli(array $args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
