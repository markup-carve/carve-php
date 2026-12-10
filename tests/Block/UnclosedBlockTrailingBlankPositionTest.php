<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-113, C2-A-151: trailing blanks of an unclosed opaque body are outside its position.
 */
final class UnclosedBlockTrailingBlankPositionTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, int>}>
     */
    public static function positions(): array
    {
        return [
            'comment in line block' => ["::: |\n%%%\n\n", ['line_block' => 9, 'comment' => 9]],
            'nested in div' => ["::: outer\n::: |\n%%%\n\n", ['div' => 19, 'line_block' => 19, 'comment' => 19]],
            'nested in list item' => ["- ::: |\n  %%%\n\n", ['list' => 13, 'list_item' => 13, 'line_block' => 13, 'comment' => 13]],
            'comment with several blanks' => ["%%%\nx\n\n\n", ['comment' => 5]],
            'code with several blanks' => ["```\nx\n\n\n", ['code_block' => 5]],
            'line block with several blanks' => ["::: |\nx\n\n\n", ['line_block' => 7]],
            'nested comment body with several blanks' => ["::: |\n%%%\nx\n\n\n", ['line_block' => 11, 'comment' => 11]],
            'line before nested comment' => ["::: |\na\n%%%\n\n\n", ['line_block' => 11, 'comment' => 11]],
            'parent fence has a closer' => ["::: |\n%%%\n\n:::\n", ['line_block' => 14, 'comment' => 10]],
            'attribute before code' => ["{#x}\n```\n\n", ['code_block' => 8]],
            'attribute before comment' => ["{#x}\n%%%\n\n", ['comment' => 8]],
            'attribute before line block' => ["{#x}\n::: |\n\n", ['line_block' => 10]],
        ];
    }

    /**
     * @param string $source
     * @param array<string, int> $expected
     */
    #[DataProvider('positions')]
    public function testEndOffsets(string $source, array $expected): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);
        $actual = self::collect($tree);
        foreach ($expected as $type => $end) {
            self::assertSame($end, $actual[$type] ?? null, $type);
        }
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<string, int>
     */
    private static function collect(array $node): array
    {
        $positions = [];
        $pos = $node['pos'] ?? null;
        if (is_string($node['type'] ?? null) && is_array($pos) && is_int($pos['endOffset'] ?? null)) {
            $positions[$node['type']] = $pos['endOffset'];
        }
        $children = $node['children'] ?? null;
        if (is_array($children)) {
            foreach ($children as $child) {
                if (is_array($child)) {
                    $positions = array_merge($positions, self::collect($child));
                }
            }
        }

        return $positions;
    }
}
