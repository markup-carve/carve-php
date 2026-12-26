<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use Closure;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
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

    /**
     * The node count and the text bytes of inline content.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array{0: int, 1: int}
     */
    public function sizeOf(array $nodes): array
    {
        $count = 0;
        $bytes = 0;
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $count++;
            $bytes += $node instanceof Text ? strlen($node->value) : 0;
            array_push($nodes, ...$this->children($node));
        }

        return [$count, $bytes];
    }
}
