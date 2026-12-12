<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class PlainEditorFastPathTest extends TestCase
{
    public function testPlainExportOfDecoratedReadonlyContent(): void
    {
        $tree = new Document([new Div([new Paragraph([new Span([new Text('Saved value')])])])]);

        $result = (new PlainTextExporter())->export($tree);

        self::assertSame("Saved value\n", $result->output);
        self::assertSame([], $result->diagnostics);
    }

    public function testPlainExportOfEditorHeadingsListsTablesAndDirectLinks(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'text' => $value];
        $paragraph = static fn (string $value): array => ['type' => 'paragraph', 'content' => [$text($value)]];
        $doc = [
            'type' => 'doc',
            'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$text('Project notes')]],
                [

                    'type' => 'paragraph',
                    'content' => [
                        $text('Read '),
                        [

                            'type' => 'text',
                            'text' => 'this page',
                            'marks' => [
                                ['type' => 'link', 'attrs' => ['href' => 'https://example.com']],
                            ],
                        ],
                        $text(' first.'),
                    ],
                ],
                [

                    'type' => 'bulletList',
                    'content' => [
                        ['type' => 'listItem', 'content' => [$paragraph('First item')]],
                        ['type' => 'listItem', 'content' => [$paragraph('Second item')]],
                    ],
                ],
                [

                    'type' => 'table',
                    'content' => [
                        [

                            'type' => 'tableRow',
                            'content' => [
                                ['type' => 'tableHeader', 'content' => [$paragraph('Name')]],
                                ['type' => 'tableHeader', 'content' => [$paragraph('Value')]],
                            ],
                        ],
                        [

                            'type' => 'tableRow',
                            'content' => [
                                ['type' => 'tableCell', 'content' => [$paragraph('Alpha')]],
                                ['type' => 'tableCell', 'content' => [$paragraph('One')]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $tree = (new ProseMirrorToCarve())->toTree($doc);

        $result = (new PlainTextExporter())->export($tree);

        $expected = "Project notes\n\nRead this page first.\n\n"
            . "- First item\n- Second item\n\nName | Value\nAlpha | One\n";
        self::assertSame($expected, $result->output);
        self::assertSame([], $result->diagnostics);
    }
}
