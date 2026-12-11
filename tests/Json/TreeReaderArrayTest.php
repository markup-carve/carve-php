<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use JsonException;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\ProseMirror\Kit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The bridge's decoded-tree path has the reader's validation and result.
 */
final class TreeReaderArrayTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function accepted(): array
    {
        return TreeReaderTest::accepted();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return TreeReaderTest::refused();
    }

    #[DataProvider('accepted')]
    public function testAcceptedTreeMatchesJsonReader(string $json): void
    {
        $tree = self::rootArray($json);
        self::assertSame(Carve::encodeTree(TreeReader::document($json)), Carve::encodeTree((new TreeReader())->documentFromArray($tree)));
    }

    #[DataProvider('refused')]
    public function testRefusedTreeHasTheSameError(string $json): void
    {
        try {
            TreeReader::document($json);
            self::fail('JSON reader accepted a refused tree');
        } catch (CarveTreeError $expected) {
        }
        $tree = self::rootArray($json);
        try {
            (new TreeReader())->documentFromArray($tree);
            self::fail('Decoded reader accepted a refused tree');
        } catch (CarveTreeError $error) {
            self::assertSame(
                [$expected::class, $expected->reason, $expected->path, $expected->getMessage()],
                [$error::class, $error->reason, $error->path, $error->getMessage()],
            );
        }
    }

    public function testDerivedTextBudgetMatchesTheJsonReader(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'srcByteLength' => 1,
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'abbreviation', 'key' => 'A', 'namespace' => 'abbr', 'expansion' => str_repeat('e', 600000)],
                        ['type' => 'abbreviation', 'key' => 'B', 'namespace' => 'abbr', 'expansion' => str_repeat('e', 600000)],
                    ],
                ],
            ],
        ];
        $json = Kit::encode($tree);

        $expected = TreeReader::document($json);
        $actual = (new TreeReader())->documentFromArray($tree);
        self::assertSame(Carve::encodeTree($expected), Carve::encodeTree($actual));
        $block = $actual->children[0];
        self::assertInstanceOf(Paragraph::class, $block);
        $abbreviation = $block->children[1];
        self::assertInstanceOf(Abbreviation::class, $abbreviation);
        self::assertNull($abbreviation->expansion);
    }

    public function testUnsafeNumberHasTheSameErrorAsTheJsonReader(): void
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'srcByteLength' => 9007199254740993, 'children' => []];
        $json = Kit::encode($tree);
        try {
            TreeReader::document($json);
            self::fail('JSON reader accepted a number binary64 cannot keep');
        } catch (CarveTreeError $expected) {
        }
        try {
            (new TreeReader())->documentFromArray($tree);
            self::fail('Array reader accepted a number binary64 cannot keep');
        } catch (CarveTreeError $actual) {
            self::assertSame(
                [$expected::class, $expected->reason, $expected->path, $expected->getMessage()],
                [$actual::class, $actual->reason, $actual->path, $actual->getMessage()],
            );
        }
    }

    public function testNonListChildrenHaveTheSameErrorAsTheJsonReader(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [1 => ['type' => 'paragraph', 'children' => []], 0 => ['type' => 'paragraph', 'children' => []]],
        ];
        try {
            TreeReader::document(Kit::encode($tree));
            self::fail('JSON reader accepted a non-list child field');
        } catch (CarveTreeError $expected) {
        }
        try {
            (new TreeReader())->documentFromArray($tree);
            self::fail('Array reader accepted a non-list child field');
        } catch (CarveTreeError $actual) {
            self::assertSame(
                [$expected::class, $expected->reason, $expected->path, $expected->getMessage()],
                [$actual::class, $actual->reason, $actual->path, $actual->getMessage()],
            );
        }
    }

    public function testCaptionSemanticsHaveTheSameErrorAsTheJsonReader(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'children' => [],
                    'caption' => ['type' => 'caption', 'children' => [], 'data' => (object)['foo' => 'bar']],
                ],
            ],
        ];
        self::assertSameReaderError($tree);
    }

    public function testObjectFormChildrenHaveTheSameDepthErrorAsTheJsonReader(): void
    {
        $child = ['type' => 'text', 'value' => 'x'];
        for ($depth = 0; $depth < 202; $depth++) {
            $child = (object)['type' => 'strong', 'children' => [$child]];
        }
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => [$child]]],
        ];
        self::assertSameReaderError($tree);
    }

    public function testAssociativeSegmentsHaveTheSameErrorAsTheJsonReader(): void
    {
        $position = [
            'startLine' => 1,
            'endLine' => 1,
            'startColumn' => 1,
            'endColumn' => 2,
            'startOffset' => 0,
            'endOffset' => 1,
        ];
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => [], 'segments' => ['first' => $position]]],
        ];
        self::assertSameReaderError($tree);
    }

    /**
     * @param array<string, mixed> $tree
     */
    private static function assertSameReaderError(array $tree): void
    {
        try {
            TreeReader::document(Kit::encode($tree));
            self::fail('JSON reader accepted a refused tree');
        } catch (CarveTreeError $expected) {
        }
        try {
            (new TreeReader())->documentFromArray($tree);
            self::fail('Array reader accepted a refused tree');
        } catch (CarveTreeError $actual) {
            self::assertSame(
                [$expected::class, $expected->reason, $expected->path, $expected->getMessage()],
                [$actual::class, $actual->reason, $actual->path, $actual->getMessage()],
            );
        }
    }

    /**
     * Keep empty objects distinguishable from lists, as the bridge does.
     *
     * @return array<string, mixed>
     */
    private static function rootArray(string $json): array
    {
        try {
            $value = Kit::decode($json);
            if (is_array($value)) {
                return $value;
            }
        } catch (JsonException) {
            // The editor's JSON decoder has a lower depth limit than the tree reader.
        }
        $value = json_decode($json, false, TreeReader::JSON_DEPTH, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $value);

        return get_object_vars($value);
    }
}
