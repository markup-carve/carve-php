<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: the texts of a pair over two lines in a note keep their escapes where the container puts a prefix before the
 * second line and the comment above the note splits the paragraph.
 */
final class WrappedPairInNoteTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a quote in a list item' => [false, '"', "- :: t\n\n  %%  c\n  ^[{-\\\"\n  b-}]\n"];
        yield 'a strong in a list item' => [false, '*c*', "- :: t\n\n  %%  c\n  ^[{-\\*c*\n  b-}]\n"];
        yield 'a strong in a block quote' => [true, '*c*', "> :: t\n>\n> %%  c\n> ^[{-\\*c*\n> b-}]\n"];
    }

    #[DataProvider('texts')]
    public function testKeepsTheEscape(bool $quoted, string $text, string $expected): void
    {
        $note = new InlineFootnote([new Delete([new Text($text), new SoftBreak(), new Text('b')])]);
        $blocks = [
            new DefinitionList([new DefinitionTerm([new Text('t')])]),
            new Paragraph([new Comment(CommentForm::Line, ' c'), new SoftBreak(), $note]),
        ];

        self::assertSame($expected, Carve::writeWithDiagnostics(new Document([$this->host($quoted, $blocks)]))->source);
    }

    /**
     * @param bool $quoted
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $blocks
     */
    private function host(bool $quoted, array $blocks): BlockContent
    {
        return $quoted ? new BlockQuote($blocks)
            : new ListNode([new ListItem($blocks)], new ListNodeMarkerBullet(BulletChar::Hyphen), ListSpacing::Tight);
    }
}
