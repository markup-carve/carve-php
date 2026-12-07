<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Utf8;

/**
 * Pairs every inline content of the open tree in document order (title, children, caption) and collects the ids
 * authored anywhere in it, so resolution runs before any inline content closes.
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
     * @var array<int, list<\MarkupCarve\Carve\Node>>
     */
    public array $innerNotes = [];

    /**
     * The contents of each footnote definition, by object id: those of an included file resolve in its scope.
     *
     * @var array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    public array $byFootnote = [];

    /**
     * @var list<\MarkupCarve\Carve\Node>
     */
    private array $maths = [];

    /**
     * @var list<\MarkupCarve\Carve\Node>
     */
    private array $refs = [];

    public function __construct(private TypedLeafFactory $leaves, private TypedDefinitions $scope)
    {
    }

    /**
     * @return list<\MarkupCarve\Carve\Resolve\TypedContent>
     */
    public function collect(TypedFrameBuilder|AstNode $item): array
    {
        $out = [];
        $this->visit($item, $out);

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function visit(TypedFrameBuilder|AstNode $item, array &$out): void
    {
        if ($item instanceof AstNode) {
            $this->reserveClosed($item);

            return;
        }
        $frame = $item->frame;
        $this->reserveFrame($frame);
        // C2-N-090: a snippet definition renders nothing; its content stays out of numbering and resolution.
        if ($frame->kind === Frame::SNIPPET_DEF) {
            return;
        }
        $leaves = $this->leaves;
        $this->leaves = $item->leaves ?? $leaves;
        $from = count($out);
        $this->visitBuilder($item, $out);
        if ($frame->kind === Frame::FOOTNOTE) {
            $this->byFootnote[spl_object_id($item)] = array_slice($out, $from);
        }
        $this->leaves = $leaves;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function visitBuilder(TypedFrameBuilder $item, array &$out): void
    {
        $frame = $item->frame;
        $hard = $item->hardBreaks ? Scanner::HARD_BREAKS : 0;
        if ($item->inline) {
            $item->paired = $this->add($out, $item, $frame->spans, $hard, false, false);
        } elseif ($item->leaf && $item->closed !== null) {
            $this->reserveClosed($item->closed);
        } elseif ($item->leaf) {
            $this->leafContents($item, $out);
        } elseif ($frame->title !== null && $frame->kind === Frame::DIV) {
            $this->add($out, $item, $frame->title, 0);
        }
        if ($item->expansion !== null) {
            $scope = $this->scope;
            $this->scope = $item->expansion->scope;
            foreach ($item->expansion->children as $child) {
                $this->visit($child, $out);
            }
            $this->scope = $scope;
        }
        foreach ($item->children as $child) {
            $this->visit($child, $out);
        }
        // C2-N-074: the caption of an expanded include is not walked.
        if ($item->caption !== null && $item->expansion === null) {
            $this->add($out, $item, $item->caption->spans, $hard | Scanner::CAPTION, true);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $leaf
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function leafContents(TypedFrameBuilder $leaf, array &$out): void
    {
        $frame = $leaf->frame;
        if ($frame->kind === Frame::LINE_BLOCK) {
            for ($at = 0, $count = count($frame->spans); $at + 1 < $count; $at += 2) {
                if ($frame->spans[$at + 1] > $frame->spans[$at]) {
                    $this->add($out, $leaf, [$frame->spans[$at], $frame->spans[$at + 1]], Scanner::LINE_BLOCK);
                }
            }

            return;
        }
        foreach ($frame->rows as $row) {
            if (!$row->isRow) {
                continue;
            }
            $this->reserveAttrs($row->attrs);
            foreach ($row->cells as $cell) {
                $this->reserveAttrs($cell->attrs);
                if ($cell->joined) {
                    for ($at = 0, $count = count($cell->lines); $at + 1 < $count; $at += 2) {
                        $this->add($out, $leaf, [$cell->lines[$at], $cell->lines[$at + 1]], Scanner::CELL);
                    }
                } elseif ($cell->ce > $cell->cs) {
                    $this->add($out, $leaf, [$cell->cs, $cell->ce], Scanner::CELL);
                }
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $owner
     * @param array<int> $spans
     * @param bool $caption
     * @param int $mode
     * @param bool $keep Keep the builders for closure by spans; the owner's own content is handed over instead.
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function add(
        array &$out,
        TypedFrameBuilder $owner,
        array $spans,
        int $mode,
        bool $caption = false,
        bool $keep = true,
    ): array {
        $nodes = $keep ? $this->leaves->pair($spans, $mode) : $this->leaves->parseInline($spans, $mode);
        $notes = [];
        $this->maths = [];
        $this->refs = [];
        $this->index($nodes, $notes);
        $content = new TypedContent($nodes, $owner, $caption, $notes, $this->maths, $this->refs, $this->scope);
        $out[] = $content;
        $this->byOwner[spl_object_id($owner)][] = $content;

        return $nodes;
    }

    private function reserveFrame(Frame $frame): void
    {
        if ($frame->kind !== Frame::INCLUDE) {
            $this->reserveAttrs($frame->attrs);
        }
    }

    private function reserveAttrs(?Attrs $attrs): void
    {
        if ($attrs?->id !== null) {
            $this->taken[Utf8::repairIfNeeded($attrs->id)] = true;
        }
    }

    /**
     * One walk per content: reserves authored ids and lists the nodes resolution visits, so its passes skip the
     * rest of the tree.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param list<\MarkupCarve\Carve\Node> $notes
     */
    private function index(array $nodes, array &$notes): void
    {
        foreach ($nodes as $node) {
            $f = $node->f;
            if (isset($f['attrs']) && $f['attrs'] instanceof Attrs) {
                $this->reserveAttrs($f['attrs']);
            }
            $kind = $node->kind;
            if ($kind === NodeType::InlineFootnote) {
                $notes[] = $node;
                $inner = [];
                $this->index($node->children ?? [], $inner);
                $this->innerNotes[spl_object_id($node)] = $inner;

                continue;
            }
            if (isset(self::KEYED[$node->type]) && isset($f['key']) && is_string($f['key'])) {
                if ($kind === NodeType::FootnoteRef) {
                    $notes[] = $node;
                } else {
                    $this->refs[] = $node;
                }
            } elseif ($kind === NodeType::Math && isset($f['numberPrefix']) && is_string($f['numberPrefix'])) {
                $this->maths[] = $node;
            }
            if ($node->children !== null) {
                $this->index($node->children, $notes);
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
