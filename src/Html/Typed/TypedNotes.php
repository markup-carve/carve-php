<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * The notes of a readonly document in number order and the ids of their marks, as RenderState computes them
 * (C2-H-087, C2-H-088, C2-H-202): the marks of the body first, then those inside each note in number order, every
 * generated id clear of the ids the document already takes.
 *
 * @internal
 */
final class TypedNotes
{
    /**
     * Notes by number: a footnote definition, or the inline footnote itself.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Generated\Footnote|\MarkupCarve\Carve\Ast\Generated\InlineFootnote>
     */
    public array $notes = [];

    /**
     * @var array<int, string>
     */
    public array $noteIds = [];

    /**
     * The ids of the marks of each note, in the order they were given.
     *
     * @var array<int, array<string>>
     */
    public array $backlinks = [];

    /**
     * @var array<int, string>
     */
    private array $refIds = [];

    /**
     * Generated title ids of titled admonitions their author did not name, by node.
     *
     * @var array<int, string>
     */
    private array $titleIds = [];

    private int $admonitions = 0;

    /**
     * Authored ids and heading ids.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * The first definition of each key among the document's blocks (C2-B-085).
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private array $definitions = [];

    public function __construct(Document $doc)
    {
        foreach ($doc->children as $child) {
            if ($child instanceof Footnote) {
                $this->definitions[$child->key] ??= $child;
            }
        }
        $this->scan($doc->children, true);
        ksort($this->notes);
        // C2-H-156: the admonition ids come first, the body before the footnote bodies in number order.
        foreach ($doc->children as $child) {
            if (!$child instanceof Footnote) {
                $this->titles([$child]);
            }
        }
        foreach ($this->notes as $note) {
            if ($note instanceof Footnote) {
                $this->titles([$note]);
            }
        }
        foreach ($doc->children as $child) {
            if (!$child instanceof Footnote) {
                $this->assign([$child]);
            }
        }
        foreach ($this->notes as $note) {
            $this->assign($note->children);
        }
    }

    public function refId(FootnoteRef|InlineFootnote $mark): ?string
    {
        return $this->refIds[spl_object_id($mark)] ?? null;
    }

    public function titleId(Admonition $admonition): ?string
    {
        return $this->titleIds[spl_object_id($admonition)] ?? null;
    }

    /**
     * Whether the author labeled an admonition, which then takes no generated title id (C2-H-155).
     */
    private function namedByAuthor(?Attributes $attrs): bool
    {
        foreach ($attrs->keyValues ?? [] as [$key]) {
            $lower = strtolower($key);
            if ($lower === 'aria-label' || $lower === 'aria-labelledby') {
                return true;
            }
        }

        return false;
    }

    /**
     * Gives each titled admonition its author did not name an `adm-N` id, in document order.
     *
     * @param array<object> $nodes
     */
    private function titles(array $nodes): void
    {
        foreach ($nodes as $node) {
            [$attrs, $children] = $this->parts($node);
            if ($node instanceof Admonition && $node->title !== null && !$this->namedByAuthor($attrs)) {
                $base = 'adm-' . ++$this->admonitions;
                $id = $base;
                for ($n = 2; isset($this->taken[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $this->taken[$id] = true;
                $this->titleIds[spl_object_id($node)] = $id;
            }
            $this->titles($children);
        }
    }

    /**
     * Takes the authored and heading ids, and collects the note of every mark, in or out of the body.
     *
     * @param array<object> $nodes
     * @param bool $top The document's own blocks, the only place a definition can stand.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function scan(array $nodes, bool $top = false): void
    {
        foreach ($nodes as $node) {
            [$attrs, $children] = $this->parts($node);
            $id = $node instanceof Heading ? $attrs->id ?? $node->generatedId : $attrs?->id;
            if ($id !== null) {
                $this->taken[$id] = true;
            }
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $this->noteOf($node);
            } elseif ($node instanceof Footnote && !$top) {
                throw new UnsupportedNode();
            } elseif ($node instanceof Table) {
                $this->scan($node->columns);
            }
            $this->scan($children);
        }
    }

    /**
     * The attributes and the child nodes of a kind the readonly renderer writes; any other kind takes the engine path.
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function parts(object $node): array
    {
        if ($node instanceof Text || $node instanceof SoftBreak) {
            return [$node->attrs, []];
        }
        if ($node instanceof Paragraph) {
            return [$node->attrs, $node->caption === null ? $node->children : [...$node->children, $node->caption]];
        }
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Link
            || $node instanceof Heading || $node instanceof ListNode || $node instanceof ListItem
            || $node instanceof TableHead || $node instanceof TableBody || $node instanceof TableFoot
            || $node instanceof TableRow || $node instanceof TableCell || $node instanceof CellParagraph
            || $node instanceof Footnote || $node instanceof InlineFootnote || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline || $node instanceof Span || $node instanceof SmallCaps
            || $node instanceof LineBlock || $node instanceof Line || $node instanceof Caption
            || $node instanceof DefinitionList || $node instanceof DefinitionTerm || $node instanceof DefinitionDescription
        ) {
            return [$node->attrs, $node->children];
        }
        if (
            $node instanceof Code || $node instanceof FootnoteRef
            || $node instanceof HardBreak || $node instanceof SmartPunctuation || $node instanceof Comment
            || $node instanceof ThematicBreak || $node instanceof LinkReferenceDefinition
            || $node instanceof TableColumn || $node instanceof RawBlock || $node instanceof RawInline
            || $node instanceof Frontmatter || $node instanceof Mention || $node instanceof Tag || $node instanceof Symbol
            || $node instanceof Autolink || $node instanceof Math
            || $node instanceof NonBreakingSpace || $node instanceof LiteralInline || $node instanceof CriticComment
            || $node instanceof CaptionNumber || $node instanceof Abbreviation || $node instanceof AbbreviationDef
        ) {
            return [$node->attrs, []];
        }

        return $this->captioned($node);
    }

    /**
     * The kinds with a caption, a title or long descriptions besides their children; any other kind takes the engine
     * path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function captioned(object $node): array
    {
        if ($node instanceof BlockQuote || $node instanceof FigureGroup || $node instanceof Table) {
            return [$node->attrs, $node->caption === null ? $node->children : [...$node->children, $node->caption]];
        }
        if ($node instanceof Image) {
            return [$node->attrs, $node->longDescription ?? []];
        }
        if ($node instanceof CodeBlock) {
            return [$node->attrs, $node->caption === null ? $node->title ?? [] : [...$node->title ?? [], $node->caption]];
        }
        if ($node instanceof Div || $node instanceof Admonition || $node instanceof Directive) {
            return [$node->attrs, array_merge($node->title ?? [], $node->children)];
        }
        if ($node instanceof IncludeNode) {
            return [$node->attrs, $node->children ?? ($node->caption === null ? [] : [$node->caption])];
        }

        throw new UnsupportedNode();
    }

    private function noteOf(FootnoteRef|InlineFootnote $mark): void
    {
        if ($mark->number === null) {
            return;
        }
        $note = $mark instanceof InlineFootnote ? $mark : $this->definitions[$mark->key] ?? null;
        if ($note !== null) {
            $this->notes[$mark->number] ??= $note;
        }
    }

    /**
     * Gives the marks of `$nodes` their ids in document order; an inline footnote's own marks wait for its number.
     *
     * @param array<object> $nodes
     */
    private function assign(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $this->mark($node);
                if ($node instanceof InlineFootnote) {
                    continue;
                }
            }
            $this->assign($this->parts($node)[1]);
        }
    }

    /**
     * C2-H-202: a new note takes its id before its first mark.
     */
    private function mark(FootnoteRef|InlineFootnote $mark): void
    {
        $number = $mark->number;
        if ($number === null || !isset($this->notes[$number])) {
            return;
        }
        $this->noteIds[$number] ??= $this->unique('fn' . $number);
        $k = count($this->backlinks[$number] ?? []) + 1;
        $id = $mark->attrs->id ?? $this->unique('fnref' . $number . ($k > 1 ? '-' . $k : ''));
        $this->refIds[spl_object_id($mark)] = $id;
        $this->backlinks[$number][] = $id;
    }

    private function unique(string $base): string
    {
        $id = $base;
        $next = $this->suffix[$base] ?? 2;
        while (isset($this->taken[$id])) {
            $id = $base . '-' . $next++;
        }
        $this->suffix[$base] = $next;
        $this->taken[$id] = true;

        return $id;
    }
}
