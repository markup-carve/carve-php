<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\NodeSlots;

/**
 * One walk over a supplied tree for what the writer takes out before the write: fields without a spelling
 * (`UnhostedFields`) and nodes without one (`OmittedNodes`, `LineBlockComments`), and for texts it joins.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SuppliedScan
{
    private bool $hasUnhosted = false;

    private bool $mayOmit = false;

    private bool $hasSection = false;

    private bool $holdsCr = false;

    private bool $hasSplitTexts = false;

    private bool $mayHoldBlankBody = false;

    private bool $endsLineBlank = false;

    private bool $feedsCellLine = false;

    private bool $hasSpans = false;

    /**
     * Whether a cell has a `colspan` above the limit of C2-W-145.
     */
    private bool $hasWideSpans = false;

    private readonly EmptyBodies $bodies;

    /**
     * Whether the walk stands in a line of a line block.
     */
    private bool $inLine = false;

    /**
     * Whether the walk stands in a table cell.
     */
    private bool $inCell = false;

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
        $this->bodies = new EmptyBodies($read);
        $this->below($tree);
    }

    /**
     * Whether this is the scan of `$tree`.
     */
    public function isOf(Document $tree): bool
    {
        return $this->tree === $tree;
    }

    /**
     * Whether a node carries a field of `UnhostedFields`.
     */
    public function hasUnhosted(): bool
    {
        return $this->hasUnhosted;
    }

    /**
     * Whether a node may be one of `OmittedNodes` or `LineBlockComments`.
     */
    public function mayOmit(): bool
    {
        return $this->mayOmit || $this->hasUncheckedSection();
    }

    /**
     * C2-W-088: whether a section can stand around a CR at a line end. The writer checks the escapes beside such a CR block by
     * block, and a section, which no source holds, would be one block that never reads back.
     */
    public function hasUncheckedSection(): bool
    {
        return $this->hasSection && $this->holdsCr;
    }

    /**
     * Whether two texts stand side by side (`SplitTexts`).
     */
    public function hasSplitTexts(): bool
    {
        return $this->hasSplitTexts;
    }

    /**
     * Whether a node may be one that `EmptyBodies` changes, also once the source of an extension gives way.
     */
    public function mayHoldBlankBody(): bool
    {
        return $this->mayHoldBlankBody;
    }

    /**
     * Whether a text that ends in a blank stands before a soft break or last, so that `TrimmedTrees` may change it.
     */
    public function endsLineBlank(): bool
    {
        return $this->endsLineBlank;
    }

    /**
     * Whether an inline value in a table cell holds a line feed (`CellLineFeeds`).
     */
    public function feedsCellLine(): bool
    {
        return $this->feedsCellLine;
    }

    /**
     * Whether a cell has a span count above one.
     */
    public function hasSpans(): bool
    {
        return $this->hasSpans;
    }

    /**
     * The limit on the counts of the tree, null where no cell has a `colspan` that it may change.
     */
    public function spanLimit(): ?SpanLimit
    {
        return $this->hasWideSpans ? new SpanLimit($this->read, $this->tree) : null;
    }

    private function text(Text $text): void
    {
        $this->feedsCellLine = $this->feedsCellLine || ($this->inCell && str_contains($text->value, "\n"));
        $this->mayOmit = $this->mayOmit || $text->value === '';
        $this->holdsCr = $this->holdsCr || str_ends_with($text->value, "\r");
        $this->hasUnhosted = $this->hasUnhosted || $text->attrs !== null || $text->lang !== null || $text->dir !== null
            || $text->data !== null;
    }

    /**
     * Whether `$node` is of a kind that `EmptyBodies` changes.
     */
    private function isBody(Node $node): bool
    {
        return $node instanceof ListItem || $node instanceof DefinitionTerm || $node instanceof DefinitionDescription
            || $node instanceof Footnote || $node instanceof Heading;
    }

    private function node(Node $node): void
    {
        if ($node instanceof Text) {
            $this->text($node);

            return;
        }
        if ($this->inCell && str_contains($this->read->value($node), "\n")) {
            $this->feedsCellLine = true;
        }
        $this->hasSection = $this->hasSection || $node instanceof Section;
        $this->mayOmit = $this->mayOmit || ($this->inLine && $this->read->isLineComment($node))
            || ($node instanceof InlineExtension || $node instanceof BlockExtension
            ? $node->source === null : $node instanceof SmallCaps || isset($node->children) && $node->children === []
                && $this->read->writesNothing($node));
        $this->mayHoldBlankBody = $this->mayHoldBlankBody || ($this->isBody($node) && $this->bodies->mayChange($node))
            || (($node instanceof InlineExtension || $node instanceof BlockExtension) && $node->source !== null);
        $this->hasUnhosted = $this->hasUnhosted || isset($node->data) || isset($node->metadata)
            || (($node instanceof NonBreakingSpace || $node instanceof HardBreak || $node instanceof SoftBreak)
                && ($node->attrs !== null || $node->lang !== null || $node->dir !== null));
        if ($node instanceof TableCell) {
            $this->hasSpans = $this->hasSpans || $node->colspan > 1 || $node->rowspan > 1;
            $this->hasWideSpans = $this->hasWideSpans || $node->colspan > NodeRead::WRITTEN_COLSPAN;
        }
        $outer = $this->inLine;
        $this->inLine = $outer || $node instanceof Line;
        $inCell = $this->inCell;
        $this->inCell = $inCell || $node instanceof TableCell;
        $this->below($node);
        $this->inLine = $outer;
        $this->inCell = $inCell;
    }

    private function below(Node $node): void
    {
        foreach ($this->read->walkedValues($node) as $value) {
            if ($value instanceof NodeSlots) {
                $value = $value->items;
            }
            if ($value instanceof Node) {
                $this->node($value);
            } elseif (is_array($value)) {
                $this->list($value);
            }
        }
        if ($node instanceof Citation && $node->locator !== null) {
            $this->list($node->locator->children);
        }
    }

    /**
     * @param array<DecodedValue> $values Nodes, or lists and maps of them.
     */
    private function list(array $values): void
    {
        $behindText = false;
        $blank = false;
        foreach ($values as $value) {
            if ($value instanceof Text) {
                $last = $value->value[-1] ?? '';
                $blank = $last === ' ' || $last === "\t";
                $this->hasSplitTexts = $this->hasSplitTexts || $behindText;
                $behindText = true;
                $this->text($value);

                continue;
            }
            $this->endsLineBlank = $this->endsLineBlank || ($blank && $value instanceof SoftBreak);
            $blank = false;
            $behindText = false;
            if ($value instanceof Node) {
                $this->node($value);
            } elseif (is_array($value)) {
                $this->list($value);
            }
        }
        $this->endsLineBlank = $this->endsLineBlank || $blank;
    }
}
