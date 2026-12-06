<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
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

    public function testDelimitedTableFrameClosesAsReadonlyTable(): void
    {
        $frame = new Frame(Frame::CODE, 0);
        $frame->end = 3;
        $frame->delimited = ',';
        $frame->spans = [0, 3];
        $table = (new TypedLeafFactory('a,b', withPositions: false))->create($frame);
        self::assertInstanceOf(Table::class, $table);
        self::assertSame('a', $table->children[0]->children[0]->children[0]->children[0]->children[0]->value);
    }

    public function testInlineParentsCloseWithTypedChildren(): void
    {
        $factory = new TypedLeafFactory('hello', withPositions: false);
        $text = new Text('hello');

        $paragraph = new Frame(Frame::PARAGRAPH, 0);
        $paragraph->end = 5;
        $para = $factory->inlineParent($paragraph, [$text]);
        self::assertInstanceOf(Paragraph::class, $para);
        self::assertSame($text, $para->children[0]);
        self::assertNull($para->pos);

        $heading = new Frame(Frame::HEADING, 0);
        $heading->end = 5;
        $heading->level = 2;
        $head = $factory->inlineParent($heading, [$text]);
        self::assertInstanceOf(Heading::class, $head);
        self::assertSame(2, $head->level);

        $term = new Frame(Frame::TERM, 0);
        $term->end = 5;
        self::assertInstanceOf(DefinitionTerm::class, $factory->inlineParent($term, [$text]));
    }
}
