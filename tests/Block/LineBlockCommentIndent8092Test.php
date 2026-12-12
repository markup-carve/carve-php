<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-029: comment body stripping uses the opener's column, even across a tab at an item boundary.
 */
final class LineBlockCommentIndent8092Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function bodies(): array
    {
        return [
            'tab straddles list content column' => ["- ::: |\n \t%%%\n\td\n", 'd'],
            'space continuation' => ["- ::: |\n  %%%\n  d\n", 'd'],
            'tab with two body characters' => ["- ::: |\n \t%%%\n\tde\n", 'de'],
            'opener left of ordered item content column' => ["1. ::: |\n  %%%\n    d\n", '  d'],
        ];
    }

    #[DataProvider('bodies')]
    public function testCommentBody(string $source, string $expected): void
    {
        $comments = iterator_to_array((new NodeWalker(Carve::parse($source)))->filter(Comment::class), false);
        self::assertCount(1, $comments);
        self::assertSame($expected, $comments[0]->value);
    }
}
