<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class LazyCommentPositionTest extends TestCase
{
    public function testTrailingBlanksKeepTheLastLazyComment(): void
    {
        foreach (["- ::: |\n }\n%%", "1. ::: |\n x\n%% a\n%% b"] as $source) {
            $list = Carve::parse($source . "\n\n")->children[0];
            self::assertInstanceOf(ListNode::class, $list);
            $item = $list->children[0];
            $block = $item->children[0];
            self::assertInstanceOf(LineBlock::class, $block);
            self::assertSame(strlen($source), $block->pos?->endOffset);
            self::assertSame(strlen($source), $item->pos?->endOffset);
            self::assertSame(strlen($source), $list->pos?->endOffset);
        }
    }
}
