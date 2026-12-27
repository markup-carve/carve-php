<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A loss in a claimed list table is reported in the view the export writes: the fallback for plain text and ANSI, the
 * slots for Markdown.
 */
final class ListTableLossPathsTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>, string}>
     */
    public static function documents(): array
    {
        $cell = '/children/0/children/0/children/0/children/0';

        return [
            'unresolved include' => ["::: list-table\n- - {{ m.crv }}\n  - b\n:::\n", [], $cell],
            'raw text beside a caption' => [
                "::: list-table \"C `<x>`{=html}\"\n- - a `<b>`{=html}\n  - b\n:::\n",
                ['/children/0/slots/caption/1'],
                $cell . '/children/1',
            ],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $caption
     * @param string $cell
     */
    #[DataProvider('documents')]
    public function testThePathNamesTheWrittenView(string $source, array $caption, string $cell): void
    {
        $tree = Carve::parse($source, new Options(
            extensions: [ListTable::bundle()],
            includes: new Includes(static fn (): null => null),
        ));
        $paths = static fn (array $diagnostics): array => array_values(array_filter(array_map(
            static fn (Diagnostic $one): ?string => $one->code->value === 'markdown-caption-flattened' ? null : $one->path,
            $diagnostics,
        )));

        foreach ([new PlainTextExporter(), new AnsiExporter()] as $exporter) {
            self::assertSame([...$caption, '/children/0/fallback/0' . $cell], $paths($exporter->export($tree)->diagnostics));
        }
        self::assertSame(
            ['/children/0/slots/rows/0' . $cell, ...$caption],
            $paths((new MarkdownExporter())->export($tree)->diagnostics),
        );
    }
}
