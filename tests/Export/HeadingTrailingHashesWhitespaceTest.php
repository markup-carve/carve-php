<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Port of carve-rs 0.1 tests/a_headings_trailing_hash_run_is_escaped.rs, especially
 * a_tab_before_the_run_is_escaped_too (CARVE-P11-044, carve#7078).
 */
final class HeadingTrailingHashesWhitespaceTest extends TestCase
{
    public function testAuthoredWhitespaceBeforeClosingHashesSurvivesExportAndGfmImport(): void
    {
        $exporter = new MarkdownExporter();
        $count = 0;
        foreach (range(1, 6) as $level) {
            foreach ([' ', "\t", "\t\t", " \t", "\t "] as $gap) {
                foreach ([1, 2, 3, 7] as $length) {
                    foreach (['a', 'word', 'a b', 'x-y', '123'] as $body) {
                        $hashes = str_repeat('#', $length);
                        $source = str_repeat('=', $level) . " {$body}{$gap}{$hashes}\n";
                        $markdown = str_repeat('#', $level) . " {$body}{$gap}\\{$hashes}\n";
                        self::assertSame($markdown, $exporter->export(Carve::parse($source))->output, $source);
                        self::assertSame($source, HubImporter::import($markdown, ImportFormat::Gfm)->source, $source);
                        $count++;
                    }
                }
            }
        }
        self::assertSame(600, $count);
    }

    public function testContainerHeadingsRetainTabs(): void
    {
        $exporter = new MarkdownExporter();
        $cases = [
            "> = a\t##\n" => "> # a\t\\##\n",
            "- = a\t##\n" => "- # a\t\\##\n",
        ];
        foreach ($cases as $source => $markdown) {
            self::assertSame($markdown, $exporter->export(Carve::parse($source))->output);
        }
    }

    public function testEmbeddedLineFeedInHeadingTreeDoesNotStartAnotherHeading(): void
    {
        foreach (["a\n# b", "a\r\n# b"] as $value) {
            $tree = [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    [
                        'type' => 'heading',
                        'level' => 1,
                        'children' => [['type' => 'text', 'value' => $value]],
                    ],
                ],
            ];
            self::assertSame("# a # b\n", (new MarkdownExporter())->export(Opts::document($tree))->output);
        }
    }
}
