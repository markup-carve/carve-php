<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-205: a node that the slots and the fallback of a claimed list table share is located in the view that was written.
 */
final class FallbackLossPaths7806Test extends TestCase
{
    #[DataProvider('exporters')]
    public function testALossIsLocatedInTheWrittenView(PlainTextExporter|AnsiExporter|MarkdownExporter $exporter, string $view): void
    {
        $options = new Options(extensions: [Name::ListTable]);
        $source = "::: list-table\n- - a\n- - {{ x.crv }}\n  - `q`{=latex}\n:::\n";
        $result = $exporter->export(Carve::parse($source, $options), $options);

        $row = '/children/0/' . $view . '/0/children/1/children/0/children/';
        self::assertSame(
            [$row . '0/children/0', $row . '1/children/0/children/0'],
            array_slice(array_map(static fn ($entry): ?string => $entry->path, $result->diagnostics), 0, 2),
        );
    }

    /**
     * @return array<string, array{
     *   \MarkupCarve\Carve\Export\PlainTextExporter|\MarkupCarve\Carve\Export\AnsiExporter|\MarkupCarve\Carve\Export\MarkdownExporter,
     *   string,
     * }>
     */
    public static function exporters(): array
    {
        return [
            'plain text' => [new PlainTextExporter(), 'fallback'],
            'ANSI' => [new AnsiExporter(), 'fallback'],
            'Markdown' => [new MarkdownExporter(), 'slots/rows'],
        ];
    }
}
