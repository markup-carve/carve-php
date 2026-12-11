<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\PlusEventStore;
use function is_array;
use function strlen;

/**
 * The source-layout record of a readonly tree from a typed parse, with the facts that parse recorded: the same record
 * `LayoutBuilder` gives for the engine tree of the source.
 *
 * @phpstan-import-type Fact from \MarkupCarve\Carve\Layout\LayoutFacts
 * @phpstan-import-type ParserFact from \MarkupCarve\Carve\Layout\SourceFacts
 *
 * @internal
 */
final class TypedLayoutBuilder
{
    private SourceFacts $out;

    /**
     * @param string $source The input as given: its bytes.
     * @param \MarkupCarve\Carve\Layout\LayoutFacts $facts What the typed parse of `$source` recorded.
     */
    public function __construct(string $source, private LayoutFacts $facts)
    {
        $this->out = new SourceFacts(new SourceLines($source));
    }

    /**
     * @return array{
     *     version: int,
     *     encoding: string,
     *     source: string,
     *     lineEndings: string,
     *     bom: bool,
     *     nodes: array<int, array<string, ParserFact>>,
     * }
     */
    public function build(Document $root): array
    {
        $this->out->plusLines((new PlusEventStore())->of($root));
        $this->walk($root, '', null, 0, false);

        return $this->out->record();
    }

    /**
     * C2-L-011: a node before the nodes inside it, the slots in the order title, children, caption, then the others.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array{0: int, 1: int}|null $blanks The floor and the limit of the blank lines around a block, or null.
     * @param int $quotes The open quotes of `>` lines.
     * @param bool $inCaption
     */
    private function walk(Node $node, string $path, ?array $blanks, int $quotes, bool $inCaption): void
    {
        $kind = $node->type();
        $pos = $this->position($node);
        $start = $pos === null ? ($node instanceof Document ? 0 : -1) : $pos->startOffset;
        $end = $pos === null ? -1 : $pos->endOffset;
        $facts = $this->facts->of($node, $kind, $pos);
        $children = $this->nodes($node->children ?? null);
        $this->entry($kind, $start, $end, $facts, $children, $path, $blanks, $quotes);
        if ($kind === NodeType::BlockQuote && ($facts['fenced'] ?? null) === false) {
            $quotes++;
        }
        $inner = $inCaption || $kind === NodeType::Caption;
        $parent = [$kind, $start, $end];
        if (isset($node->title)) {
            $this->list($this->nodes($node->title) ?? [], $path . '/title', $parent, $quotes, false, $inner);
        }
        // C2-N-082: the blocks of an expanded include have no entries.
        if ($children !== null && $kind !== NodeType::IncludeNode) {
            $blocks = !$inner && isset(SourceFacts::BLOCK_PARENTS[$kind->value]);
            $this->list($children, $path . '/children', $parent, $quotes, $blocks, $inner);
        }
        $caption = $node->caption ?? null;
        if ($caption instanceof Node) {
            $this->caption($caption, $path, $inCaption ? null : [max(0, $start), $blanks[1] ?? -1], $quotes);
        }
        if (isset($node->short) || isset($node->slots)) {
            $this->later($node, $path, $parent, $quotes, $inner);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $caption
     * @param string $path
     * @param array{0: int, 1: int}|null $around The blank-line bounds of the captioned block; -1 for the source end.
     * @param int $quotes
     */
    private function caption(Node $caption, string $path, ?array $around, int $quotes): void
    {
        if ($around !== null && $around[1] < 0) {
            $around[1] = strlen($this->out->lines->s);
        }
        $this->walk($caption, $path . '/caption', $around, $quotes, true);
    }

    /**
     * The `short` list and the named slots of an extension (C2-X-020), after the caption.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: int} $parent
     * @param bool $inner
     * @param int $quotes
     */
    private function later(Node $node, string $path, array $parent, int $quotes, bool $inner): void
    {
        $short = $this->nodes($node->short ?? null);
        if ($short !== null) {
            $this->list($short, $path . '/short', $parent, $quotes, false, true);
        }
        $slots = $node->slots ?? null;
        if (!$slots instanceof NodeSlots) {
            return;
        }
        foreach ($slots->items as $name => $list) {
            // C2-X-041: the `title` slot of a tab holds inline nodes, the other standard slots blocks.
            $blocks = !$inner && $parent[0] === NodeType::BlockExtension && $name !== 'title';
            $this->list($list, $path . '/slots/' . str_replace(['~', '/'], ['~0', '~1'], $name), $parent, $quotes, $blocks, $inner);
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $list
     * @param string $path
     * @param array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: int} $parent The kind and range of the list's owner.
     * @param int $quotes
     * @param bool $blocks The nodes are a list of blocks outside a caption.
     * @param bool $inCaption
     */
    private function list(array $list, string $path, array $parent, int $quotes, bool $blocks, bool $inCaption): void
    {
        [$parentKind, $parentStart, $parentEnd] = $parent;
        $limit = $parentEnd >= 0 && $parentKind !== NodeType::Document && $parentKind !== NodeType::BlockQuote
            ? $parentEnd : strlen($this->out->lines->s);
        $previousEnd = max(0, $parentStart);
        foreach ($list as $i => $child) {
            // Text and soft breaks, most of an inline list, have no entry and nothing inside.
            if ($child instanceof Text || $child instanceof SoftBreak) {
                $end = $child->pos->endOffset ?? -1;
                if ($end >= 0) {
                    $previousEnd = $end;
                }

                continue;
            }
            $around = null;
            if ($blocks || (!$inCaption && isset(SourceFacts::OWN_BLANKS[$child->type()->value]))) {
                $next = $list[$i + 1] ?? null;
                $nextStart = $next === null ? -1 : $this->position($next)->startOffset ?? -1;
                $around = [$previousEnd, $nextStart >= 0 ? $nextStart : $limit];
            }
            $this->walk($child, $path . '/' . $i, $around, $quotes, $inCaption);
            $pos = $this->position($child);
            if ($pos !== null && $pos->endOffset >= 0) {
                $previousEnd = $pos->endOffset;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param int $start
     * @param int $end
     * @param array<string, Fact> $facts
     * @param array<int, \MarkupCarve\Carve\Ast\Node>|null $children
     * @param string $path
     * @param array{0: int, 1: int}|null $blanks
     * @param int $quotes
     */
    private function entry(
        NodeType $kind,
        int $start,
        int $end,
        array $facts,
        ?array $children,
        string $path,
        ?array $blanks,
        int $quotes,
    ): void {
        if ($blanks === null && $facts === [] && !isset(SourceFacts::MEASURED[$kind->value])) {
            return;
        }
        $cell = [];
        if ($kind === NodeType::TableCell && isset($children[0])) {
            $para = $children[0];
            $cell = $this->facts->of($para, $para->type(), $this->position($para));
        }
        $paragraphAt = null;
        if (isset(SourceFacts::CONTENT_COLUMN[$kind->value])) {
            $paragraphAt = fn (int $offset): bool => $this->paragraphIn($children ?? [], $offset);
        }
        $this->out->entry($kind, $start, $end, $facts, $path, $blanks, $quotes, $paragraphAt, $cell);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param int $offset
     */
    private function paragraphIn(array $children, int $offset): bool
    {
        foreach ($children as $child) {
            if ($child instanceof Text || $child instanceof SoftBreak) {
                continue;
            }
            $pos = $this->position($child);
            if ($child->type() === NodeType::Paragraph && $pos !== null && $pos->startOffset <= $offset && $offset < $pos->endOffset) {
                return true;
            }
            if ($this->paragraphIn($this->nodes($child->children ?? null) ?? [], $offset)) {
                return true;
            }
        }

        return false;
    }

    private function position(Node $node): ?Position
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos : null;
    }

    /**
     * A node list of a node field: the generated constructors admit nodes only.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<int, \MarkupCarve\Carve\Ast\Node>|string|null $list
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function nodes(Node|array|string|null $list): ?array
    {
        if (!is_array($list)) {
            return null;
        }

        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $list */
        return $list;
    }
}
