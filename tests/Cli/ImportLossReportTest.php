<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\ImportedFile;
use MarkupCarve\Carve\Cli\ImportLossReport;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Option\ImportFormat;
use PHPUnit\Framework\TestCase;

final class ImportLossReportTest extends TestCase
{
    /**
     * The tree text is no tree, so a read of it fails the test.
     */
    public function testKeepsTheEntriesOfAFileButNotTheFile(): void
    {
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($err);
        $report = new ImportLossReport('-', $err);
        $entry = static fn (string $message): Diagnostic => new Diagnostic(
            new RecordCode('link-fragment-case-rewritten'),
            Severity::Hint,
            Channel::Parse,
            $message,
        );
        $size = 4 * 1024 * 1024;
        $before = memory_get_usage();
        foreach (['a', 'b'] as $name) {
            $result = new ImportResult(str_repeat($name, $size), [$entry($name)], str_repeat($name, $size), 1);
            $report->add(new ImportedFile($name . '.md', $result, ImportFormat::Gfm, str_repeat($name, $size)));
        }
        unset($result);
        $report->extend([[], [$entry('late')]]);
        self::assertLessThan($size, memory_get_usage() - $before);

        $report->write();
        rewind($err);
        $record = static fn (string $message): string => json_encode($entry($message), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        self::assertSame(
            '{"files":[{"file":"a.md","diagnostics":[' . $record('a') . '],"suppressed":1},'
                . '{"file":"b.md","diagnostics":[' . $record('b') . ',' . $record('late') . "],\"suppressed\":1}]}\n",
            stream_get_contents($err),
        );
    }
}
