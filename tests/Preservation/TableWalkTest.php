<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Preservation;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Preservation\TableTarget;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-074 on the readonly tree: tables in every block slot, metadata maps by code point (C2-A-024, C2-A-025).
 */
final class TableWalkTest extends TestCase
{
    public function testTablesInSlotsAndMetadataInSlotOrder(): void
    {
        $image = ['type' => 'image', 'src' => 'a.png', 'alt' => 'x', 'longDescription' => [self::table('desc')]];
        $doc = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                self::table('body'),
                ['type' => 'paragraph', 'children' => [$image]],
            ],
            'metadata' => [
                'fields' => [
                    'zeta' => ['kind' => 'blocks', 'value' => [self::table('zeta')]],
                    'alpha' => [
                        'kind' => 'map',
                        'value' => [
                            'y' => ['kind' => 'blocks', 'value' => [self::table('y')]],
                            'x' => ['kind' => 'list', 'value' => [['kind' => 'blocks', 'value' => [self::table('x')]]]],
                        ],
                    ],
                ],
                'abstract' => [self::table('abstract')],
                'headers' => [['placement' => 'default', 'children' => [self::table('header')]]],
            ],
        ];
        $report = Carve::assessTablePreservation(Carve::decodeTree((string)json_encode($doc)), TableTarget::Plain);
        $ids = [];
        foreach ($report->diagnostics as $finding) {
            if (str_ends_with($finding->path, '/attrs/id')) {
                $ids[] = $finding->path;
            }
        }

        $this->assertSame([
            '/children/0/attrs/id',
            '/children/1/children/0/longDescription/0/attrs/id',
            '/metadata/headers/0/children/0/attrs/id',
            '/metadata/abstract/0/attrs/id',
            '/metadata/fields/alpha/value/x/value/0/value/0/attrs/id',
            '/metadata/fields/alpha/value/y/value/0/attrs/id',
            '/metadata/fields/zeta/value/0/attrs/id',
        ], $ids);
    }

    public function testSourceRenderReportsTheAssessmentOfItsParse(): void
    {
        $source = "|= a {#h} |= b |\n| x {.c} | y |\n";
        $output = Carve::renderWithTablePreservation($source, TableTarget::Html);

        $this->assertEquals(Carve::assessTablePreservation(Carve::parse($source), TableTarget::Html), $output->preservation);
        $this->assertSame(Carve::renderWithDiagnostics($source)->html, $output->output);
    }

    /**
     * @return array<string, mixed>
     */
    private static function table(string $id): array
    {
        $cell = [
            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $id]]],
            ],
        ];

        return [
            'type' => 'table',
            'attrs' => ['id' => $id],
            'columns' => [['type' => 'table_column']],
            'children' => [['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]]],
        ];
    }
}
