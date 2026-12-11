<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use JsonException;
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

        self::assertSame(
            Carve::encodeTree(TreeReader::document($json)),
            Carve::encodeTree((new TreeReader())->documentFromArray($tree)),
        );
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
