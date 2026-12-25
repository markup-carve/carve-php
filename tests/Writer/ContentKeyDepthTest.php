<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The content key of a node holds its fields however deep they nest: `json_encode()` stops at 512 levels by default, and
 * two nodes with other fields then had the same key.
 */
final class ContentKeyDepthTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function depths(): iterable
    {
        yield 'below the default depth' => [100];
        yield 'past the default depth' => [600];
        yield 'past the ceiling of json_decode()' => [6000];
    }

    #[DataProvider('depths')]
    public function testNodesWithOtherFieldsHaveOtherKeys(int $depth): void
    {
        $w = new WriterState(new TreeSpell());
        $keys = [];
        foreach (['x', 'y', 'y'] as $leaf) {
            $value = $leaf;
            for ($level = 0; $level < $depth; $level++) {
                $value = [$value];
            }
            $node = Node::mirror(['type' => 'strong', 'data' => ['a.b' => $value], 'children' => [['type' => 'text', 'value' => 'a']]]);
            $keys[] = $w->roundState()->contentKey($node);
        }

        self::assertStringContainsString('"a.b"', $keys[0]);
        self::assertNotSame($keys[0], $keys[1]);
        self::assertSame($keys[1], $keys[2]);
    }
}
