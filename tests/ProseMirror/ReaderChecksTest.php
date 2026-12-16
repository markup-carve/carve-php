<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use JsonException;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class ReaderChecksTest extends TestCase
{
    public function testOnlyTheFirstFragmentKeepsAnIdAcrossEditorBlocks(): void
    {
        $paragraph = [
            'type' => 'paragraph',
            'attrs' => ['carve' => ['id' => 'same']],
            'content' => [['type' => 'text', 'text' => 'x']],
        ];
        $doc = ['type' => 'doc', 'content' => [$paragraph, $paragraph]];

        $tree = (new ProseMirrorToCarve())->toTree($doc);
        self::assertInstanceOf(Paragraph::class, $tree->children[0]);
        self::assertInstanceOf(Paragraph::class, $tree->children[1]);
        self::assertSame('same', $tree->children[0]->id);
        self::assertNull($tree->children[1]->id);
    }

    public function testTheBridgeRefusesAnUnsafeJsonNumber(): void
    {
        $doc = [
            'type' => 'doc',
            'attrs' => ['carve' => ['srcByteLength' => 9007199254740993]],
            'content' => [],
        ];

        try {
            (new ProseMirrorToCarve())->toTree($doc);
            self::fail('The bridge accepted a number binary64 cannot keep');
        } catch (CarveTreeError $error) {
            self::assertSame('/srcByteLength', $error->path);
            self::assertSame('number at /srcByteLength', $error->getMessage());
        }
    }

    public function testTheBridgeRefusesMalformedUtf8(): void
    {
        $doc = [
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "\xff"]]]],
        ];

        $this->expectException(JsonException::class);
        (new ProseMirrorToCarve())->toTree($doc);
    }
}
