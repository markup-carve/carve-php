<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use PHPUnit\Framework\TestCase;

final class TypedLeafFactoryTest extends TestCase
{
    public function testClosedFramesBecomeGeneratedReadonlyLeaves(): void
    {
        $source = "***\nabc\nnext\n";
        $factory = new TypedLeafFactory($source);

        $thematic = new Frame(Frame::THEMATIC, 0);
        $thematic->end = 3;
        $thematic->attrs = new Attrs();
        $thematic->attrs->id = 'rule';
        $rule = $factory->create($thematic);
        self::assertInstanceOf(ThematicBreak::class, $rule);
        self::assertSame('rule', $rule->attrs?->id);
        self::assertSame(3, $rule->pos?->endOffset);

        $frontmatter = new Frame(Frame::FRONTMATTER, 4);
        $frontmatter->end = 8;
        $frontmatter->value = 'yaml';
        $frontmatter->spans = [4, 7];
        $front = $factory->create($frontmatter);
        self::assertInstanceOf(Frontmatter::class, $front);
        self::assertSame("abc\n", $front->value);
        self::assertSame('yaml', $front->format);

        $comment = new Frame(Frame::COMMENT_BLOCK, 4);
        $comment->end = 12;
        $comment->spans = [4, 7, 8, 12];
        $block = $factory->create($comment);
        self::assertInstanceOf(Comment::class, $block);
        self::assertSame("abc\nnext", $block->value);

        $raw = new Frame(Frame::CODE, 4);
        $raw->end = 8;
        $raw->raw = 'html';
        $raw->spans = [4, 7];
        $rawBlock = $factory->create($raw);
        self::assertInstanceOf(RawBlock::class, $rawBlock);
        self::assertSame("abc\n", $rawBlock->value);
    }

    public function testUnsupportedCodeFrameIsNotMisclassifiedAsRaw(): void
    {
        $frame = new Frame(Frame::CODE, 0);
        $frame->end = 3;
        $this->expectException(LogicException::class);
        (new TypedLeafFactory('abc', withPositions: false))->create($frame);
    }
}
