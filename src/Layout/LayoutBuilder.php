<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\PlusEventStore;
use MarkupCarve\Carve\Node;
use function is_array;
use function strlen;

/**
 * Builds the source-layout record (source-layout.md) of an engine tree: the ranges, the blank lines of C2-L-047 and the
 * facts the parser recorded on its nodes. The measured facts of the section "Measured facts carried over" other than
 * the blank lines are not measured, which C2-L-014 allows: an absent fact means unknown.
 *
 * @internal
 */
final class LayoutBuilder
{
    private function __construct(private SourceFacts $facts)
    {
    }

    /**
     * @param string $source The input as given: its bytes.
     * @param \MarkupCarve\Carve\Node $root
     *
     * @return array<string, mixed>
     */
    public static function build(string $source, Node $root): array
    {
        $builder = new self(new SourceFacts(new SourceLines($source)));
        $builder->facts->plusLines((new PlusEventStore())->of($root));
        $builder->walk($root, '', null, 0, false);

        return $builder->facts->record();
    }

    /**
     * C2-L-011: a node before the nodes inside it, the slots in the order title, children, caption, then the others.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $path
     * @param array{0: int, 1: int}|null $blanks The floor and the limit of the blank lines around a block, or null.
     * @param int $quotes The open quotes of `>` lines.
     * @param bool $inCaption
     *
     * @return void
     */
    private function walk(Node $node, string $path, ?array $blanks, int $quotes, bool $inCaption): void
    {
        $this->entry($node, $path, $blanks, $quotes);
        if ($node->kind === NodeType::BlockQuote && ($node->layout['fenced'] ?? null) === false) {
            $quotes++;
        }
        $inner = $inCaption || $node->kind === NodeType::Caption;
        $title = $node->f['title'] ?? null;
        if (is_array($title)) {
            $this->list($title, $path . '/title', $node, $quotes, false, $inner);
        }
        // C2-N-082: the blocks of an expanded include have no entries.
        if ($node->children !== null && $node->kind !== NodeType::IncludeNode) {
            $blocks = !$inner && isset(SourceFacts::BLOCK_PARENTS[$node->type]);
            $this->list($node->children, $path . '/children', $node, $quotes, $blocks, $inner);
        }
        $caption = $node->caption();
        if ($caption instanceof Node) {
            $around = $inCaption ? null : [max(0, $node->start), $blanks[1] ?? strlen($this->facts->lines->s)];
            $this->walk($caption, $path . '/caption', $around, $quotes, true);
        }
        $short = $node->f['short'] ?? null;
        if (is_array($short)) {
            $this->list($short, $path . '/short', $node, $quotes, false, true);
        }
        $slots = $node->f['slots'] ?? null;
        if (is_array($slots)) {
            $this->slots($slots, $path, $node, $quotes, $inner);
        }
    }

    /**
     * C2-X-020: the named slots in the order of the declaration, which the transform keeps.
     *
     * @param array<mixed> $slots
     * @param string $path
     * @param \MarkupCarve\Carve\Node $node
     * @param int $quotes
     * @param bool $inner
     *
     * @return void
     */
    private function slots(array $slots, string $path, Node $node, int $quotes, bool $inner): void
    {
        foreach ($slots as $name => $list) {
            if (is_array($list)) {
                // C2-X-041: the `title` slot of a tab holds inline nodes, the other standard slots blocks.
                $blocks = !$inner && $node->kind === NodeType::BlockExtension && $name !== 'title';
                $this->list($list, $path . '/slots/' . self::escape((string)$name), $node, $quotes, $blocks, $inner);
            }
        }
    }

    /**
     * @param array<mixed> $list
     * @param string $path
     * @param \MarkupCarve\Carve\Node $parent
     * @param int $quotes
     * @param bool $blocks The nodes are a list of blocks outside a caption.
     * @param bool $inCaption
     *
     * @return void
     */
    private function list(array $list, string $path, Node $parent, int $quotes, bool $blocks, bool $inCaption): void
    {
        $limit = $parent->end >= 0 && $parent->kind !== NodeType::Document && $parent->kind !== NodeType::BlockQuote
            ? $parent->end : strlen($this->facts->lines->s);
        $previousEnd = max(0, $parent->start);
        $list = array_values($list);
        foreach ($list as $i => $child) {
            if (!$child instanceof Node) {
                continue;
            }
            $next = $list[$i + 1] ?? null;
            $nextStart = $next instanceof Node && $next->start >= 0 ? $next->start : $limit;
            $own = $blocks || (!$inCaption && isset(SourceFacts::OWN_BLANKS[$child->type]));
            $this->walk($child, $path . '/' . $i, $own ? [$previousEnd, $nextStart] : null, $quotes, $inCaption);
            if ($child->end >= 0) {
                $previousEnd = $child->end;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param string $path
     * @param array{0: int, 1: int}|null $blanks
     * @param int $quotes
     *
     * @return void
     */
    private function entry(Node $node, string $path, ?array $blanks, int $quotes): void
    {
        $facts = $node->layout;
        unset($facts['parsedSource'], $facts['spanSource']);
        if ($blanks === null && $facts === [] && !isset(SourceFacts::MEASURED[$node->type])) {
            return;
        }
        $cell = [];
        if ($node->kind === NodeType::TableCell) {
            $para = $node->children[0] ?? null;
            $cell = $para instanceof Node ? $para->layout : [];
        }
        $this->facts->entry(
            $node->kind,
            $node->start,
            $node->end,
            $facts,
            $path,
            $blanks,
            $quotes,
            isset(SourceFacts::CONTENT_COLUMN[$node->type]) ? fn (int $offset): bool => $this->paragraphAt($node, $offset) : null,
            $cell,
        );
    }

    private function paragraphAt(Node $node, int $offset): bool
    {
        if ($node->kind === NodeType::Paragraph && $node->start <= $offset && $offset < $node->end) {
            return true;
        }
        foreach ($node->children ?? [] as $child) {
            if ($this->paragraphAt($child, $offset)) {
                return true;
            }
        }

        return false;
    }

    private static function escape(string $part): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $part);
    }
}
