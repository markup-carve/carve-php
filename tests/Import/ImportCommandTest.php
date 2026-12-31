<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Option\ImportFormat;
use PHPUnit\Framework\TestCase;

/**
 * `carve import`: the categories and exit codes of C2-M-006 and C2-W-101.
 */
final class ImportCommandTest extends TestCase
{
    /**
     * @var array<string>
     */
    private static array $inputs = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), self::$inputs);
        self::$inputs = [];
    }

    /**
     * @param array<string> $args
     * @param string $stdin
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function call(array $args, string $stdin = ''): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $stdin);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testImportWritesTheDiagnosticsToStandardError(): void
    {
        [$status, $out, $err] = self::call(['import', '--from=html'], '<p onclick="x()">a</p>');
        $this->assertSame(0, $status);
        $this->assertSame("<stdin>:1:1: warning import-attribute-dropped Attribute onclick dropped: an event handler\n", $err);
        $this->assertNotSame('', $out);
    }

    /**
     * carve-php#5965: the command line skips the tree check and writes the source the library writes.
     */
    public function testDjotImportWritesTheLibrarySource(): void
    {
        $djot = str_repeat('[a [b] c](x) ', 40) . "\n\n- _x_ [y](z)\n";
        $result = HubImporter::import($djot, ImportFormat::Djot);
        [$status, $out, $err] = self::call(['import', '--from', 'djot'], $djot);

        $this->assertSame(0, $status, $err);
        $this->assertSame($result->source, $out);
        $this->assertStringStartsWith('\\[a [b\\] c](x) ', $out);
    }

    /**
     * C2-T-085: a GFM table row with more cells than its header fails under `--strict-losses`.
     */
    public function testExcessGfmCellsAreALoss(): void
    {
        $gfm = "| a | b |\n|---|---|\n| 1 | `x | y` |\n";
        [$status, $out, $err] = self::call(['import', '--from', 'gfm'], $gfm);
        $this->assertSame([0, "|= a |= b |\n| 1 | `x |\n"], [$status, $out]);
        $this->assertSame(
            "<stdin>:3:1: warning import-structure-repaired Table row 2 has more cells than its header; dropped: y`\n",
            $err,
        );

        [$status, $out, $err] = self::call(['import', '--from', 'gfm', '--strict-losses'], $gfm);
        $this->assertSame([1, ''], [$status, $out]);
        $this->assertStringStartsWith('carve[render-loss]: ', $err);
    }

    /**
     * The mark takes no column, so the line reads as for the file without it.
     */
    public function testAByteOrderMarkMovesNoReportedColumn(): void
    {
        $gfm = "```js title\nx\n```\n\n| ü |\n|---|\n| 1 | 2 |\n";
        $plain = self::call(['import', '--from', 'gfm'], $gfm);
        $this->assertStringStartsWith('<stdin>:1:7: warning import-attribute-dropped ', $plain[2]);
        $this->assertSame($plain, self::call(['import', '--from', 'gfm'], "\u{FEFF}" . $gfm));
    }

    public function testRawHtmlFlagKeepsComments(): void
    {
        [$status, $out] = self::call(['import', '--from', 'html', '--raw-html', '-'], '<!--c-->');
        $this->assertSame(0, $status);
        $this->assertStringContainsString('<!--c-->', $out);
    }

    public function testBbcodeImportUsesSupportedPhpArrayOperations(): void
    {
        [$status, $out, $err] = self::call(['import', '--from', 'bbcode'], "[b]x[/b]\n");
        $this->assertSame(0, $status, $err);
        $this->assertSame("*x*\n", $out);
        $this->assertSame('', $err);

        [$status, $out, $err] = self::call(['import', '--from', 'bbcode', '--raw-html', '--list-table'], '[b]x[/b]');
        $this->assertSame(2, $status);
        $this->assertSame('', $out);
        $this->assertSame("carve[usage]: option rawHtml: HTML only\n", $err);
    }

    public function testMathIsOptInForMarkdownAndGfmOnTheCommandLine(): void
    {
        foreach (['markdown', 'gfm'] as $format) {
            [$status, $source, $err] = self::call(['import', '--from', $format], "costs \$5-\$10 today\n");
            $this->assertSame(0, $status, $err);
            $this->assertSame("costs \$5-\$10 today\n", $source);
            [$status, $source, $err] = self::call(['import', '--from', $format, '--math'], "value \$x\$\n");
            $this->assertSame(0, $status, $err);
            $this->assertSame("value \$`x`\n", $source);
            [$status, $source, $err] = self::call(['import', '--from', $format, '--no-math'], "value \$x\$\n");
            $this->assertSame(0, $status, $err);
            $this->assertSame("value \$x\$\n", $source);
        }
        $this->assertSame(2, self::call(['import', '--from', 'html', '--math'], 'text')[0]);
    }

    public function testUsageAndInputErrors(): void
    {
        $this->assertSame(2, self::call(['import'])[0]);
        $this->assertSame(2, self::call(['import', '--from=rst'])[0]);
        $this->assertSame(2, self::call(['import', '--from=html', '--bogus'])[0]);
        [$status, , $err] = self::call(['import', '--from=html', '/nonexistent/x.html']);
        $this->assertSame(2, $status);
        $this->assertStringStartsWith('carve[input-unreadable]: ', $err);
    }

    public function testC2M006TooDeepInputExitsWithTwo(): void
    {
        [$status, , $err] = self::call(['import', '--from=html'], str_repeat('<div>', 300));
        $this->assertSame(2, $status);
        $this->assertStringStartsWith('carve[import-input-invalid]: <stdin>: ', $err);
    }

    /**
     * C2-T-011: the outputs follow each other in argument order, and each diagnostic names its own file.
     */
    public function testImportsSeveralFilesInOrder(): void
    {
        $a = self::input('<b>x</b>');
        $b = self::input('<i onclick="y()">y</i>');
        $lost = ':1:1: warning import-attribute-dropped Attribute onclick dropped: an event handler' . "\n";

        $this->assertSame(
            [0, "*x*\nz\n/y/\n", '<stdin>' . $lost . $b . $lost],
            self::call(['import', '--from', 'html', $a, '-', $b], '<p onclick="z()">z</p>'),
        );
    }

    /**
     * C2-T-017: a failure of status 2 stops the run at its file.
     */
    public function testUnreadableOrInvalidFileStopsTheRun(): void
    {
        $a = self::input('<b>x</b>');
        $b = self::input('<i>y</i>');
        $deep = self::input(str_repeat('<div>', 300));
        $report = self::input('unchanged');
        foreach (['/nonexistent/x.html' => 'input-unreadable', $deep => 'import-input-invalid'] as $bad => $category) {
            [$status, $out, $err] = self::call(['import', '--from', 'html', '--report-losses', $report, $a, $bad, $b]);
            $this->assertSame([2, "*x*\n"], [$status, $out]);
            $this->assertStringStartsWith('carve[' . $category . ']: ' . $bad . ': ', $err);
            $this->assertStringEqualsFile($report, 'unchanged');
        }
    }

    /**
     * C2-T-017, C2-T-026: a refused loss fails its own file, and the run goes on. C2-T-021: one report entry per file.
     */
    public function testRefusedLossGoesOnWithTheNextFile(): void
    {
        $a = self::input('<p onclick="x()">x</p>');
        $b = self::input('<i>y</i>');
        $report = self::input('');
        [$status, $out, $err] = self::call(['import', '--from', 'html', '--strict-losses', '--report-losses', $report, $a, $b]);

        $this->assertSame([1, "/y/\n"], [$status, $out]);
        $this->assertStringStartsWith('carve[render-loss]: ' . $a . ': ', $err);
        $record = json_decode((string)file_get_contents($report), true);
        $this->assertIsArray($record);
        $this->assertIsArray($record['files']);
        $this->assertSame([$a, $b], array_column($record['files'], 'file'));
    }

    /**
     * C2-T-053: `--output` takes the products of all files, those before a failure of status 2 included.
     */
    public function testOutputTakesTheProductsOfAllFiles(): void
    {
        $a = self::input('<b>x</b>');
        $b = self::input('<i>y</i>');
        $target = self::input('');

        $this->assertSame([0, '', ''], self::call(['import', '--from', 'html', '-o', $target, $a, $b]));
        $this->assertStringEqualsFile($target, "*x*\n/y/\n");
        [$status, $out] = self::call(['import', '--from', 'html', '-o', $target, $b, '/nonexistent/x.html', $a]);
        $this->assertSame([2, ''], [$status, $out]);
        $this->assertStringEqualsFile($target, "/y/\n");
    }

    public function testDirectoryImportTakesNoFiles(): void
    {
        [$status, , $err] = self::call(['import', '--from', 'gfm', '--directory', 'src', '--output', 'dst', 'a.md', 'b.md']);
        $this->assertSame(2, $status);
        $this->assertStringStartsWith('carve[usage]: directory import requires ', $err);
    }

    public function testHelpNamesSeveralFiles(): void
    {
        $this->assertStringContainsString("carve import --from FORMAT [flags] [file ...]\n", self::call(['--help'])[1]);
    }

    private static function input(string $text): string
    {
        $path = tempnam(sys_get_temp_dir(), 'carve-import');
        self::assertNotFalse($path);
        file_put_contents($path, $text);
        self::$inputs[] = $path;

        return $path;
    }
}
