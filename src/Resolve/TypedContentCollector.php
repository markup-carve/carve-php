<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TableJoin;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Inline\InlineSyntax;
use MarkupCarve\Carve\Utf8;
use function array_slice;
use function count;
use function is_array;

/**
 * Pairs every inline content of the open tree in document order (title, children, caption) and collects the ids
 * authored anywhere in it, so resolution runs before any inline content closes. A block whose own content resolution
 * does not touch closes as soon as it is paired, so the paired builders of the whole document are never alive at once.
 *
 * @internal
 */
final class TypedContentCollector
{
    /**
     * @var array<string, true>
     */
    private const KEYED = [
        'footnote_ref' => true,
        'link' => true,
        'image' => true,
        'xref' => true,
        'abbreviation' => true,
    ];

    /**
     * Authored ids in the whole document (C2-H-024).
     *
     * @var array<string, true>
     */
    public array $taken = [];

    /**
     * The contents of each block, by object id.
     *
     * @var array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    public array $byOwner = [];

    /**
     * The footnote references and inline footnotes directly inside each inline footnote, by object id.
     *
     * @var array<int, list<\MarkupCarve\Carve\Inline\InlineBuilder>>
     */
    public array $innerNotes = [];

    /**
     * The contents of each footnote definition, by object id: those of an included file resolve in its scope. A
     * definition that an include brings into another one keeps its own contents, so each content has one definition.
     *
     * @var array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    public array $byFootnote = [];

    /**
     * The contents that stand in a footnote definition, by object id.
     *
     * @var array<int, true>
     */
    public array $inFootnote = [];

    /**
     * Whether a content is a caption: only then do captions take numbers.
     */
    public bool $numbered = false;

    /**
     * @var list<\MarkupCarve\Carve\Inline\InlineBuilder>
     */
    private array $refs = [];

    public function __construct(private TypedLeafFactory $leaves, private TypedDefinitions $scope)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node $item Replaced by its node when
     *     the block closed on the way.
     *
     * @return list<\MarkupCarve\Carve\Resolve\TypedContent>
     */
    public function collect(TypedFrameBuilder|AstNode &$item): array
    {
        $out = [];
        $item = $this->visit($item, $out) ?? $item;

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     *
     * @return \MarkupCarve\Carve\Ast\Node|null The node a block closed to.
     */
    private function visit(TypedFrameBuilder|AstNode $item, array &$out): ?AstNode
    {
        if ($item instanceof AstNode) {
            $this->reserveClosed($item);

            return null;
        }
        // A released block holds no id, caption, title or expansion and is no include, snippet definition or footnote.
        if ($item->released && $item->leaves === null && !$item->claimable) {
            if ($item->inline) {
                return $this->own($out, $item, $item->hardBreaks ? InlineSyntax::HARD_BREAKS : 0) ? $item->toNode($this->leaves) : null;
            }
            $open = $item->children;
            $item->children = [];
            $item->children = $this->visitAll($open, $out);

            return null;
        }
        if ($item->kind !== Frame::INCLUDE) {
            $this->reserveId($item->authoredId());
        }
        if ($item->kind === Frame::SNIPPET_DEF) {
            $this->snippetReferences($item, $out);

            return null;
        }
        $leaves = $this->leaves;
        $this->leaves = $item->leaves ?? $leaves;
        $from = count($out);
        $closed = $item->claimable ? $this->visitClaimable($item, $out) : $this->visitBuilder($item, $out);
        if ($item->kind === Frame::FOOTNOTE) {
            $this->byFootnote[spl_object_id($item)] = $this->claimed(array_slice($out, $from));
        }
        $this->leaves = $leaves;

        return $closed;
    }

    /**
     * The contents of a footnote definition that no definition inside it holds.
     *
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $contents
     *
     * @return list<\MarkupCarve\Carve\Resolve\TypedContent>
     */
    private function claimed(array $contents): array
    {
        $own = [];
        foreach ($contents as $content) {
            $id = spl_object_id($content);
            if (!isset($this->inFootnote[$id])) {
                $this->inFootnote[$id] = true;
                $own[] = $content;
            }
        }

        return $own;
    }

    /**
     * C2-N-090: a snippet definition renders nothing, so its notes take no number and its ids are not reserved, but its
     * reference links and images resolve where it is defined, as carve-js does.
     *
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function snippetReferences(TypedFrameBuilder $item, array &$out): void
    {
        $leaves = $item->leaves ?? $this->leaves;
        $nodes = $leaves->parseInline($item->spans(), $item->hardBreaks ? InlineSyntax::HARD_BREAKS : 0);
        $refs = [];
        $pending = $nodes;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof InlineBuilder) {
                continue;
            }
            if (($node->kind === NodeType::Link || $node->kind === NodeType::Image) && $node->key !== null) {
                $refs[] = $node;
            }
            array_push($pending, ...$node->children ?? []);
        }
        $item->paired = $nodes;
        if ($refs !== []) {
            $out[] = new TypedContent($nodes, $item, refs: $refs, scope: $this->scope);
        }
    }

    /**
     * Content a claim transform may be handed closes with positions (`ClaimScope`).
     *
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function visitClaimable(TypedFrameBuilder $item, array &$out): ?AstNode
    {
        $scope = $this->leaves->claimScope();
        if ($scope === null) {
            return $this->visitBuilder($item, $out);
        }
        $scope->depth++;
        try {
            return $this->visitBuilder($item, $out);
        } finally {
            $scope->depth--;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function visitBuilder(TypedFrameBuilder $item, array &$out): ?AstNode
    {
        $hard = $item->hardBreaks ? InlineSyntax::HARD_BREAKS : 0;
        if ($item->inline) {
            if ($this->own($out, $item, $hard)) {
                return $item->toNode($this->leaves);
            }
        } elseif ($item->leaf && $item->closed !== null) {
            $this->reserveClosed($item->closed);
        } elseif ($item->leaf) {
            $this->leafContents($item, $out);
        } elseif ($item->kind === Frame::DIV && $item->frame()->title !== null) {
            $this->add($out, $item, $item->frame()->title, 0);
        }
        if ($item->expansion !== null) {
            $scope = $this->scope;
            $this->scope = $item->expansion->scope;
            $open = $item->expansion->children;
            $item->expansion->children = [];
            $item->expansion->children = $this->visitAll($open, $out);
            $this->scope = $scope;
        }
        $open = $item->children;
        $item->children = [];
        $item->children = $this->visitAll($open, $out);
        // C2-N-074: the caption of an expanded include is not walked; that of a code or table include is, as the copy
        // its child carries (C2-N-072).
        if ($item->caption !== null && ($item->expansion === null || $item->expansion->copiesCaption)) {
            $this->add($out, $item, $item->caption->spans, $hard | InlineSyntax::CAPTION, true);
        }

        return null;
    }

    /**
     * Visits blocks taken out of their parent and empties the list as it goes, so a block that closes here leaves no
     * builder behind.
     *
     * @param array<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $open
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     *
     * @return list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node>
     */
    private function visitAll(array &$open, array &$out): array
    {
        $blocks = [];
        for ($at = 0, $count = count($open); $at < $count; $at++) {
            $block = $open[$at];
            unset($open[$at]);
            $blocks[] = $this->visit($block, $out) ?? $block;
        }

        return $blocks;
    }

    /**
     * Pairs a block's own content. True when resolution has nothing to do in it or around it, so it can close now.
     *
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $item
     * @param int $mode
     */
    private function own(array &$out, TypedFrameBuilder $item, int $mode): bool
    {
        $closes = $item->kind !== Frame::HEADING && $item->caption === null && $item->expansion === null
            && $item->children === [];
        if ($closes) {
            $item->frozen = $this->leaves->inlines->plainText($item->spans(), $mode);
            if ($item->frozen !== null) {
                return true;
            }
        }
        $nodes = $this->leaves->parseInline($item->spans(), $mode);
        $notes = $this->index($nodes);
        $item->paired = $nodes;
        if ($closes && $notes === [] && $this->refs === []) {
            return true;
        }
        $this->register($out, $item, $nodes, $notes);

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $leaf
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function leafContents(TypedFrameBuilder $leaf, array &$out): void
    {
        $frame = $leaf->frame();
        if ($frame->kind === Frame::LINE_BLOCK) {
            for ($at = 0, $count = count($frame->spans); $at + 1 < $count; $at += 2) {
                if ($frame->spans[$at + 1] > $frame->spans[$at]) {
                    $this->add($out, $leaf, [$frame->spans[$at], $frame->spans[$at + 1]], InlineSyntax::LINE_BLOCK);
                }
            }

            return;
        }
        (new TableJoin())->rows($frame);
        foreach ($frame->rows as $row) {
            if (!$row->isRow) {
                continue;
            }
            if ($row->attrs !== null) {
                $this->reserveAttrs($row->attrs);
            }
            foreach ($row->cells as $cell) {
                if ($cell->attrs !== null) {
                    $this->reserveAttrs($cell->attrs);
                }
                if ($cell->joined) {
                    for ($at = 0, $count = count($cell->lines); $at + 1 < $count; $at += 2) {
                        $this->add($out, $leaf, [$cell->lines[$at], $cell->lines[$at + 1]], InlineSyntax::CELL);
                    }
                } elseif ($cell->ce > $cell->cs) {
                    $cell->inline = $this->leaves->parseInline([$cell->cs, $cell->ce], InlineSyntax::CELL);
                    $this->collected($out, $leaf, $cell->inline);
                }
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $owner
     * @param array<int> $spans
     * @param int $mode
     * @param bool $caption
     */
    private function add(array &$out, TypedFrameBuilder $owner, array $spans, int $mode, bool $caption = false): void
    {
        $this->collected($out, $owner, $this->leaves->pair($spans, $mode), $caption);
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $owner
     * @param list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $caption
     */
    private function collected(array &$out, TypedFrameBuilder $owner, array $nodes, bool $caption = false): void
    {
        $notes = $this->index($nodes);
        // Resolution reads a content for its notes, references or caption mark; a cell or line without them
        // closes from the pairing alone.
        if ($caption || $notes !== [] || $this->refs !== []) {
            $this->register($out, $owner, $nodes, $notes, $caption);
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $owner
     * @param list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param list<\MarkupCarve\Carve\Inline\InlineBuilder> $notes
     * @param bool $caption
     */
    private function register(array &$out, TypedFrameBuilder $owner, array $nodes, array $notes, bool $caption = false): void
    {
        $content = new TypedContent($nodes, $owner, $caption, $notes, $this->refs, $this->scope);
        $this->numbered = $this->numbered || $caption;
        $out[] = $content;
        $this->byOwner[spl_object_id($owner)][] = $content;
    }

    private function reserveAttrs(?Attrs $attrs): void
    {
        $this->reserveId($attrs?->id);
    }

    private function reserveId(?string $id): void
    {
        if ($id !== null) {
            $this->taken[Utf8::repairIfNeeded($id)] = true;
        }
    }

    /**
     * Lists the nodes resolution visits in one content, and reserves the ids authored in it.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Inline\InlineBuilder> Footnote references and inline footnotes outside any inline footnote.
     */
    private function index(array $nodes): array
    {
        $this->refs = [];
        $notes = [];
        foreach ($nodes as $node) {
            if ($node instanceof InlineBuilder) {
                $this->walk($nodes, $notes);

                break;
            }
        }

        return $notes;
    }

    /**
     * One walk per content: reserves authored ids and lists the nodes resolution visits, so its passes skip the
     * rest of the tree.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param list<\MarkupCarve\Carve\Inline\InlineBuilder> $notes
     */
    private function walk(array $nodes, array &$notes): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof InlineBuilder) {
                // A node that closed as it was paired holds no key, note or attribute.
                continue;
            }
            $this->reserveAttrs($node->attrs);
            $kind = $node->kind;
            if ($kind === NodeType::InlineFootnote) {
                $notes[] = $node;
                $inner = [];
                $this->walk($node->children ?? [], $inner);
                $this->innerNotes[spl_object_id($node)] = $inner;

                continue;
            }
            if (isset(self::KEYED[$node->type]) && $node->key !== null) {
                if ($kind === NodeType::FootnoteRef) {
                    $notes[] = $node;
                } else {
                    $this->refs[] = $node;
                }
            }
            if ($node->children !== null) {
                $this->walk($node->children, $notes);
            }
        }
    }

    /**
     * Closed nodes hold their child nodes directly in properties; only metadata needs the slot walker.
     */
    private function reserveClosed(AstNode $node): void
    {
        $vars = get_object_vars($node);
        if (($vars['metadata'] ?? null) !== null) {
            $this->reserveWalked($node);

            return;
        }
        $attrs = $vars['attrs'] ?? null;
        if ($attrs instanceof Attributes && $attrs->id !== null && $node->type() !== NodeType::IncludeNode) {
            $this->taken[$attrs->id] = true;
        }
        foreach ($vars as $value) {
            if ($value instanceof AstNode) {
                $this->reserveClosed($value);
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof AstNode) {
                        $this->reserveClosed($item);
                    }
                }
            }
        }
    }

    private function reserveWalked(AstNode $root): void
    {
        foreach ((new NodeWalker($root))->walk() as $node) {
            if ($node->type() === NodeType::IncludeNode) {
                continue;
            }
            $attrs = get_object_vars($node)['attrs'] ?? null;
            if ($attrs instanceof Attributes && $attrs->id !== null) {
                $this->taken[$attrs->id] = true;
            }
        }
    }
}
