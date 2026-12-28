<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * A tree with what the copied raw of each citation group reads as in the place of the group.
 *
 * @internal
 */
final readonly class CitedReading
{
    private NodeRead $read;

    private ReadonlyInput $input;

    private LentDefinitions $definitions;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree The tree with the definitions that a citation can name.
     */
    public function __construct(Document $tree)
    {
        $this->definitions = new LentDefinitions($tree);
        $this->read = new NodeRead();
        $this->input = new ReadonlyInput(kinds: true, nodeIds: false);
    }

    /**
     * Whether all that stands beside a citation of `$tree` reads back in `$back`. Blocks without one count only
     * where `$isStrict`.
     */
    public function isWhole(Document $tree, Document $back, bool $isStrict = false): bool
    {
        $holders = [];
        if (!$this->addHolders($tree, $holders)) {
            return false;
        }
        $pending = [[$tree, $back]];
        while ($pending !== []) {
            [$node, $other] = array_pop($pending);
            [$nodes] = $this->expanded($this->read->childList($node));
            $read = array_values($this->read->childList($other));
            if (count($nodes) !== count($read)) {
                return false;
            }
            foreach ($nodes as $at => $child) {
                if (isset($holders[spl_object_id($child)])) {
                    if ($child->type() !== $read[$at]->type()) {
                        return false;
                    }
                    $pending[] = [$child, $read[$at]];
                } elseif (($isStrict || $child instanceof InlineContent) && !$this->isEqual($child, $read[$at])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether `$back` holds the inline nodes of `$tree` and no other ones. Those with a report can be gone.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Ast\Node\Document $back
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function holdsNodes(Document $tree, Document $back, array $diagnostics): bool
    {
        $leaves = new WrittenLeaves();
        $paths = new NodePaths();
        $left = [];
        foreach ($leaves->in($back) as $leaf) {
            foreach ($leaf->nodes as $node) {
                $left[$node] = ($left[$node] ?? 0) + 1;
            }
        }
        $reported = array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $diagnostics), true);
        $lost = [];
        foreach ($leaves->in($tree) as $leaf) {
            foreach ($leaf->nodes as $path => $node) {
                if (!isset($leaf->citedPaths[$path]) && $paths->isIn($path, $reported)) {
                    $lost[] = $node;
                } elseif (($left[$node] ?? 0) === 0) {
                    return false;
                } else {
                    $left[$node]--;
                }
            }
        }
        foreach ($lost as $node) {
            $left[$node] = max(0, ($left[$node] ?? 0) - 1);
        }

        return array_filter($left) === [];
    }

    /**
     * Adds each node with a citation below it to `$holders`, by its object id.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, true> $holders
     *
     * @return bool Whether all of them stand among children, and not in a title or another field.
     */
    private function addHolders(Node $node, array &$holders): bool
    {
        $children = $this->read->childList($node);
        foreach ($this->read->walkedValues($node) as $value) {
            foreach (is_array($value) ? $value : [$value] as $child) {
                if (!$child instanceof Node) {
                    continue;
                }
                if (!$child instanceof CitationGroup && !$this->addHolders($child, $holders)) {
                    return false;
                }
                if ($child instanceof CitationGroup || isset($holders[spl_object_id($child)])) {
                    $holders[spl_object_id($node)] = true;
                    if ($value !== $children) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function isEqual(Node $node, Node $back): bool
    {
        return TreeEquality::equal($this->input->subtree($node), $this->input->subtree($back));
    }

    /**
     * `$supplied` with what the copied raw of each citation group reads as in its place, texts side by side joined.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $supplied
     *
     * @return array{array<int, \MarkupCarve\Carve\Ast\Node>, array<int, array<int>>} The nodes, and the places in the tree that
     *     each stands for: none for a node of a citation.
     */
    public function expanded(array $supplied): array
    {
        $isCited = array_filter($supplied, static fn (Node $child): bool => $child instanceof CitationGroup) !== [];
        if (!$isCited) {
            return [array_values($supplied), array_map(static fn (int $at): array => [$at], array_keys($supplied))];
        }
        $nodes = [];
        $places = [];
        $texts = [];
        foreach ($supplied as $at => $child) {
            $own = $child instanceof CitationGroup ? [] : [$at];
            foreach ($child instanceof CitationGroup ? $this->cited($child) : [$child] as $node) {
                $last = count($nodes) - 1;
                if ($node instanceof Text && isset($texts[$last])) {
                    $texts[$last][] = $node->value;
                    array_push($places[$last], ...$own);
                } else {
                    $nodes[] = $node;
                    $places[] = $own;
                    if ($node instanceof Text) {
                        $texts[$last + 1] = [$node->value];
                    }
                }
            }
        }
        foreach ($texts as $at => $values) {
            $nodes[$at] = count($values) === 1 ? $nodes[$at] : new Text(implode('', $values));
        }

        return [$nodes, $places];
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function cited(CitationGroup $group): array
    {
        $blocks = array_values(array_filter(
            $this->read->childList($this->definitions->read($group->raw)),
            static fn (Node $block): bool => !$block instanceof LinkReferenceDefinition
                && !$block instanceof AbbreviationDef,
        ));

        return count($blocks) === 1 ? $this->read->childList($blocks[0]) : [$group];
    }
}
