<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use JsonException;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class ReaderChecksTest extends TestCase
{
    public function testTheSecondDuplicateIdIsRefusedAcrossEditorBlocks(): void
    {
        $paragraph = [
            'type' => 'paragraph',
            'attrs' => ['carve' => ['id' => 'same']],
            'content' => [['type' => 'text', 'text' => 'x']],
        ];
        $doc = ['type' => 'doc', 'content' => [$paragraph, $paragraph]];

        try {
            (new ProseMirrorToCarve())->toTree($doc);
            self::fail('Duplicate IDs were accepted');
        } catch (CarveTreeError $error) {
            self::assertSame('/children/1/id', $error->path);
            self::assertSame('identity-duplicate at /children/1/id', $error->getMessage());
        }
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
