<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Comments, raw blocks, frontmatter and figures in both editor shapes: text as the `value` attribute and the image line
 * as `carveMedia`, or text as content and the image line as a paragraph.
 */
final class SourceBlocksTest extends TestCase
{
    /**
     * @param array<array<string, mixed>> $content
     */
    private static function convert(array $content): string
    {
        $bridge = new ProseMirrorToCarve();
        $source = $bridge->convert(['type' => 'doc', 'content' => $content]);
        self::assertSame([], $bridge->ignoredAttributes());

        return $source;
    }

    /**
     * @return array<array<string, mixed>>
     */
    private static function text(string $text): array
    {
        return [['type' => 'text', 'text' => $text]];
    }

    /**
     * @return array<string, array{string, array<string, string>, string, string}>
     */
    public static function blocks(): array
    {
        return [
            'line comment' => ['carveComment', ['form' => 'line'], 'note', "%% note\n"],
            'block comment' => ['carveComment', ['form' => 'block'], "a\nb", "%%%\na\nb\n%%%\n"],
            'raw block' => ['carveRawBlock', ['format' => 'html'], "<b>x</b>\n", "```=html\n<b>x</b>\n```\n"],
            'frontmatter' => ['carveFrontmatter', ['format' => 'yaml'], "title: T\n", "---\ntitle: T\n---\n"],
        ];
    }

    /**
     * @param string $type
     * @param array<string, string> $carve
     * @param string $source
     * @param string $value
     */
    #[DataProvider('blocks')]
    public function testTheTextIsReadFromEitherPlace(string $type, array $carve, string $value, string $source): void
    {
        foreach (
            [
                ['type' => $type, 'attrs' => ['value' => $value, 'carve' => $carve]],
                ['type' => $type, 'attrs' => ['carve' => $carve], 'content' => self::text($value)],
                ['type' => $type, 'attrs' => ['value' => null, 'carve' => $carve], 'content' => self::text($value)],
                ['type' => $type, 'attrs' => ['value' => $value, 'carve' => $carve], 'content' => self::text('old')],
            ] as $node
        ) {
            self::assertSame($source, self::convert([$node]));
        }
    }

    public function testAValueThatIsNoStringIsReported(): void
    {
        $bridge = new ProseMirrorToCarve();
        $comment = ['type' => 'carveComment', 'attrs' => ['value' => 123], 'content' => self::text('note')];
        self::assertSame("%% note\n", $bridge->convert(['type' => 'doc', 'content' => [$comment]]));
        self::assertSame(
            [['path' => '/content/0', 'type' => 'carveComment', 'attribute' => 'value', 'value' => 123]],
            IgnoredReport::rows($bridge),
        );
    }

    /**
     * @return array<string, array{string, array<string, string|null>|null, string, string}>
     */
    public static function edits(): array
    {
        return [
            'new comment' => ['carveComment', null, 'new', "%% new\n"],
            'comment whose form is null' => ['carveComment', ['form' => null], 'new', "%% new\n"],
            'new comment of two lines' => ['carveComment', null, "a\nb", "%%%\na\nb\n%%%\n"],
            'space at the end of a line comment' => ['carveComment', ['form' => 'line'], 'a  ', "%% a\n"],
            'second line in a line comment' => ['carveComment', ['form' => 'line'], "a\nb", "%%%\na\nb\n%%%\n"],
            'raw block without a line feed' => ['carveRawBlock', ['format' => 'html'], '<b>', "```=html\n<b>\n```\n"],
            'emptied raw block' => ['carveRawBlock', ['format' => 'html'], '', "```=html\n```\n"],
            'frontmatter without a line feed' => ['carveFrontmatter', ['format' => 'yaml'], 'title: T', "---\ntitle: T\n---\n"],
        ];
    }

    /**
     * @param string $type
     * @param array<string, string|null>|null $carve
     * @param string $source
     * @param string $value
     */
    #[DataProvider('edits')]
    public function testAnEditedBlockCanBeWritten(string $type, ?array $carve, string $value, string $source): void
    {
        self::assertSame($source, self::convert([['type' => $type, 'attrs' => ['value' => $value, 'carve' => $carve]]]));
    }

    public function testAnImageWithABracedCommentBehindItIsAPlainParagraph(): void
    {
        $paragraph = [

            'type' => 'paragraph',
            'content' => [
                ['type' => 'image', 'attrs' => ['src' => 'a.png', 'alt' => 'a', 'title' => null]],
                ['type' => 'carveSoftBreak'],
                ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'comment', 'form' => 'braced', 'value' => 'c']]],
            ],
        ];
        self::assertSame("![a](a.png)\n{% c %}\n", self::convert([$paragraph]));
        $loaded = $paragraph + ['attrs' => ['carve' => ['role' => 'image']]];
        self::assertSame("![a](a.png)\n{% c %}\n", self::convert([$loaded]));
    }

    public function testALoadedFigureKeepsABracedCommentBehindItsImage(): void
    {
        $tree = new Document([
            new Paragraph(
                [new Image('a.png', 'a'), new SoftBreak(), new Comment(CommentForm::Braced, 'c')],
                role: ParagraphRole::Image,
                caption: new Caption([new Paragraph([new Text('C')])]),
            ),
        ]);
        $loaded = (new ProseMirrorRenderer())->render($tree);
        self::assertEquals($tree->children, (new ProseMirrorToCarve())->toTree($loaded)->children);
        $paragraph = [
            'type' => 'paragraph',
            'attrs' => ['carve' => ['role' => 'image']],
            'content' => [
                ['type' => 'image', 'attrs' => ['src' => 'a.png', 'alt' => 'a', 'title' => null]],
                ['type' => 'carveSoftBreak'],
                ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'comment', 'form' => 'braced', 'value' => 'c']]],
            ],
        ];
        $caption = ['type' => 'carveCaption', 'content' => [['type' => 'paragraph', 'content' => self::text('C')]]];
        $saved = ['type' => 'doc', 'content' => [['type' => 'carveCaptioned', 'content' => [$paragraph, $caption]]]];
        self::assertEquals($tree->children, (new ProseMirrorToCarve())->toTree($saved)->children);

        $plain = new Document([
            new Paragraph(
                [new Text(' '), new Image('a.png', 'a'), new SoftBreak(), new Comment(CommentForm::Braced, 'c')],
            ),
        ]);
        $loaded = (new ProseMirrorRenderer())->render($plain);
        self::assertEquals($plain->children, (new ProseMirrorToCarve())->toTree($loaded)->children);
    }

    public function testAFigureHoldsItsMediumInAMediaNodeOrAParagraph(): void
    {
        $image = ['type' => 'image', 'attrs' => ['src' => 'a.png', 'alt' => 'a', 'title' => null]];
        $math = ['type' => 'carveMath', 'attrs' => ['value' => 'x', 'display' => true]];
        $comment = ['type' => 'carveInline', 'attrs' => ['carve' => ['type' => 'comment', 'form' => 'line', 'value' => 'one']]];
        $caption = ['type' => 'carveCaption', 'content' => [['type' => 'paragraph', 'content' => self::text('C')]]];
        foreach (['carveMedia', 'paragraph'] as $type) {
            foreach (
                [
                    "![a](a.png)\n^ C\n" => [$image],
                    "$$`x`\n^ C\n" => [$math],
                    "![a](a.png)\n%% one\n^ C\n" => [$image, ['type' => 'carveSoftBreak'], $comment],
                ] as $source => $content
            ) {
                $figure = ['type' => 'carveCaptioned', 'content' => [['type' => $type, 'content' => $content], $caption]];
                self::assertSame($source, self::convert([$figure]));
            }
        }
        self::assertSame(NodeType::Paragraph, ProseMirrorToCarve::carveTypeFor('carveMedia'));
    }
}
