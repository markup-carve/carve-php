<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterReadonlyRegressionTest extends TestCase
{
    public function testNodeIdsDoNotChangeTheReadbackComparison(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'paragraph',
                    'id' => 'paragraph-id',
                    'children' => [['type' => 'text', 'id' => 'text-id', 'value' => 'hello']],
                ],
            ],
        ];
        $result = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        self::assertSame("hello\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testNestedReadonlyAttributeLineFeedReportsItsField(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        [
                            'type' => 'span',
                            'attrs' => ['keyValues' => [['title', "a\nb"]]],
                            'children' => [['type' => 'text', 'value' => 'hello']],
                        ],
                    ],
                ],
            ],
        ];
        $result = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));
        $paths = array_map(static fn ($diagnostic): string => $diagnostic->path, $result->diagnostics);

        self::assertContains('/children/0/children/0/attrs/keyValues/0/1', $paths);
    }
}
