<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use PHPUnit\Framework\TestCase;

/**
 * league/commonmark and php-collective/djot are suggested, not required: without them a hub import fails with an
 * import error and an install hint, and HTML import keeps working.
 */
final class HubWithoutLibrariesTest extends TestCase
{
    public function testHubImportRefusesCleanlyWithoutTheLibraries(): void
    {
        $script = dirname(__DIR__) . '/fixtures/hub-without-libraries/run.php';
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
        $this->assertIsString($output);
        $report = json_decode($output, true);
        $this->assertIsArray($report, $output);

        $commonmark = 'import requires the league/commonmark package: composer require league/commonmark';
        $djot = 'djot import requires the php-collective/djot package: composer require php-collective/djot';
        $this->assertFalse($report['libraries']);
        $this->assertSame('markdown ' . $commonmark, $report['markdown']);
        $this->assertSame('gfm ' . $commonmark, $report['gfm']);
        $this->assertSame($djot, $report['djot']);
        $this->assertSame("Hi\n", $report['html']);
        $this->assertSame("== a\u{A0}[b]{}\n", $report['htmlNoBreakSpace']);
        $this->assertSame([2, '', "carve[import-input-invalid]: <stdin>: $djot\n"], $report['cli']);
        $this->assertSame([2, '', "carve[input-invalid]: gfm $commonmark\n"], $report['directory']);
        $this->assertFalse($report['directoryOutput']);
    }

    public function testDjotImportNeedsNoCommonMark(): void
    {
        $script = dirname(__DIR__) . '/fixtures/djot-without-commonmark/run.php';
        $sources = ["# Hi\n\n{.a}\nText *b*\n", "- a\n- b\n", "- a\n\n- b\n", "x[^n]\n\n[^n]: note\n"];
        $process = proc_open([PHP_BINARY, $script], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
        $this->assertIsResource($process);
        fwrite($pipes[0], json_encode($sources, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $expected = ["= Hi\n\n{.a}\nText *b*\n", "- a\n- b\n", "- a\n\n- b\n", "x[^n]\n\n[^n]: note\n"];
        $this->assertSame($expected, json_decode($output, true), $output);
    }
}
