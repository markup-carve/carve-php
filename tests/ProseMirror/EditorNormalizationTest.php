<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EditorNormalizationTest extends TestCase
{
    #[TestWith(['4.0'])]
    #[TestWith(['2.01'])]
    #[TestWith(['invalid'])]
    public function testIdentityDoesNotAuthorizeUnsupportedVersions(string $version): void
    {
        $fields = ['astVersion' => $version, 'extensions' => [['name' => 'carve.identity', 'version' => '1']]];
        $this->expectException(CarveTreeError::class);
        (new ProseMirrorToCarve())->toTree(['type' => 'doc', 'attrs' => ['carve' => $fields]]);
    }

    public function testJoinedMentionLosesItsLabelWhenItBecomesText(): void
    {
        $paragraph = new Paragraph([new Text('a '), new Mention('bob', 'user', 'Bob')]);
        $doc = (new ProseMirrorRenderer())->render(new Document([$paragraph]));
        $doc['content'][0]['content'][0]['text'] = 'a';
        $tree = (new ProseMirrorToCarve())->toTree($doc);
        self::assertEquals([new Paragraph([new Text('a'), new Text('@bob')])], $tree->children);
    }

    public function testMultilineBracedCommentKeepsItsForm(): void
    {
        $tree = new Document([new Comment(CommentForm::Braced, "foo\nbar")]);
        $doc = (new ProseMirrorRenderer())->render($tree);
        self::assertEquals($tree->children, (new ProseMirrorToCarve())->toTree($doc)->children);
    }

    public function testNewMultilineCommentDefaultsToBlock(): void
    {
        $comment = ['type' => 'carveComment', 'content' => [['type' => 'text', 'text' => "foo\nbar"]]];
        $tree = (new ProseMirrorToCarve())->toTree(['type' => 'doc', 'content' => [$comment]]);
        self::assertEquals([new Comment(CommentForm::Block, "foo\nbar")], $tree->children);
    }

    #[TestWith([CommentForm::Braced])]
    #[TestWith([CommentForm::Line])]
    public function testAddingALineProducesAWritableBlockComment(CommentForm $form): void
    {
        $doc = (new ProseMirrorRenderer())->render(new Document([new Comment($form, 'foo')]));
        $doc['content'][0]['content'][0]['text'] = "foo\nbar";
        $bridge = new ProseMirrorToCarve();
        self::assertEquals([new Comment(CommentForm::Block, "foo\nbar")], $bridge->toTree($doc)->children);
        self::assertSame("%%%\nfoo\nbar\n%%%\n", $bridge->convert($doc));
    }
}
