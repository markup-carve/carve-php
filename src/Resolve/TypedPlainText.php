<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\Ruby;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Xref;
use function is_array;

/**
 * The plain text of readonly nodes (C2-H-143), as `PlainText` gives it for engine nodes outside a render: smart
 * punctuation writes its glyph and a symbol writes nothing.
 *
 * @internal
 */
final class TypedPlainText
{
    /**
     * The text so far, in pieces joined once: appending to one long string copies it as it grows.
     *
     * @var array<int, string>
     */
    private array $out = [];

    /**
     * What each node class adds to the text; a class not listed adds the text of its children.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, \Closure>
     */
    private array $handlers;

    public function __construct()
    {
        $none = static function (): void {
        };
        $this->handlers = [
            Text::class => fn (Text $node) => $this->out[] = $node->value,
            SoftBreak::class => fn () => $this->out[] = ' ',
            HardBreak::class => fn () => $this->out[] = ' ',
            NonBreakingSpace::class => fn () => $this->out[] = "\u{00A0}",
            Code::class => fn (Code $node) => $this->out[] = $node->value,
            LiteralInline::class => fn (LiteralInline $node) => $this->out[] = $node->value,
            Math::class => fn (Math $node) => $this->out[] = $node->value,
            Image::class => fn (Image $node) => $this->out[] = $node->alt ?? '',
            Abbreviation::class => fn (Abbreviation $node) => $this->out[] = $node->key,
            Mention::class => fn (Mention $node) => $this->out[] = '@' . $node->target,
            Tag::class => fn (Tag $node) => $this->out[] = '#' . $node->name,
            SmartPunctuation::class => fn (SmartPunctuation $node) => $this->out[] = $node->glyph,
            Autolink::class => fn (Autolink $node) => $this->out[] = $node->text ?? $node->href,
            CaptionNumber::class => fn (CaptionNumber $node) => $this->out[] = $node->n === null ? '' : (string)$node->n,
            Ruby::class => $this->ruby(...),
            InlineExtension::class => fn (InlineExtension $node) => $node->name === 'index' ? null : $this->all($node->children),
            FootnoteRef::class => $none,
            InlineFootnote::class => $none,
            Xref::class => $none,
            RawInline::class => $none,
            CriticComment::class => $none,
            Comment::class => $none,
            CitationGroup::class => $none,
            Symbol::class => $none,
            Paragraph::class => fn (Paragraph $node) => $this->all($node->children),
            Emphasis::class => fn (Emphasis $node) => $this->all($node->children),
            Strong::class => fn (Strong $node) => $this->all($node->children),
            Link::class => fn (Link $node) => $this->all($node->children),
            Heading::class => fn (Heading $node) => $this->all($node->children),
            ListNode::class => fn (ListNode $node) => $this->all($node->children),
            ListItem::class => fn (ListItem $node) => $this->all($node->children),
            TableRow::class => fn (TableRow $node) => $this->all($node->children),
            TableCell::class => fn (TableCell $node) => $this->all($node->children),
            CellParagraph::class => fn (CellParagraph $node) => $this->all($node->children),
        ];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function of(array $nodes): string
    {
        $this->out = [];
        $this->all($nodes);

        return implode('', $this->out);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\BlockContent> $nodes
     */
    private function all(array $nodes): void
    {
        foreach ($nodes as $node) {
            $handler = $this->handlers[$node::class] ?? null;
            if ($handler instanceof Closure) {
                $handler($node);

                continue;
            }
            $this->all($this->children($node));
        }
    }

    private function ruby(Ruby $ruby): void
    {
        foreach ($ruby->pairs as $pair) {
            $this->all($pair->base);
            $this->out[] = '(';
            $this->all($pair->annotation);
            $this->out[] = ')';
        }
    }

    /**
     * The children of any other node; the generated constructors admit nodes only.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function children(object $node): array
    {
        $children = get_object_vars($node)['children'] ?? [];

        /** @var array<\MarkupCarve\Carve\Ast\Node> */
        return is_array($children) ? $children : [];
    }
}
