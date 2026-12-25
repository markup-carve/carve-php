<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * Tells which nodes of a tree its written source gives as often as the tree holds them, by the fields that tree
 * equality compares.
 *
 * @internal
 */
final class SurvivingNodes
{
    private readonly ReadbackPrint $prints;

    private ?Node $readback = null;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \Closure(): \MarkupCarve\Carve\Ast\Node $parse Reads the source, only where there is a node to look for.
     */
    public function __construct(private readonly NodeRead $read, private readonly Closure $parse)
    {
        $this->prints = new ReadbackPrint(new ReadonlyInput(kinds: true, readBack: true, nodeIds: false));
    }

    /**
     * Whether nodes of this type are compared. A block of blocks is not, since each level would hash the ones below it.
     */
    public static function compares(Node $node): bool
    {
        return self::isBlock($node) || in_array($node->type(), NodeType::INLINE, true);
    }

    public static function isBlock(Node $node): bool
    {
        return $node instanceof Table || $node instanceof Paragraph || $node instanceof Heading;
    }

    /**
     * Those of `$nodes` that the source gives less often than `$tree` holds them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $asRead Whether a CR LF and U+0000 in the tree count as what they read back as (C2-B-010, C2-B-218).
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public function missing(Node $tree, array $nodes, bool $asRead): array
    {
        if ($nodes === []) {
            return [];
        }
        $keys = [];
        $types = [];
        foreach ($nodes as $path => $node) {
            $keys[$path] = $this->key($node, $asRead);
            $types[$node::class] = true;
        }
        $missing = array_fill_keys($keys, 0);
        $this->count($tree, 1, $types, $asRead, $missing);
        $this->count($this->readback ??= ($this->parse)(), -1, $types, false, $missing);

        return array_filter($nodes, static fn (string $path): bool => $missing[$keys[$path]] > 0, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param int $by
     * @param array<class-string, true> $types
     * @param bool $asRead
     * @param array<string, int> $missing
     */
    private function count(Node $root, int $by, array $types, bool $asRead, array &$missing): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset($types[$node::class])) {
                $key = $this->key($node, $asRead);
                if (isset($missing[$key])) {
                    $missing[$key] += $by;
                }
            }
            foreach ($this->read->fieldValues($node) as $value) {
                foreach ($value instanceof Node ? [$value] : $value as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }
    }

    private function key(Node $node, bool $asRead): string
    {
        return 'k' . $this->prints->printNode($asRead ? $this->asRead($node) : $node);
    }

    private function asRead(Node $node): Node
    {
        $value = $this->read->string($node, 'value');
        if ($value !== null) {
            $read = str_replace(["\r\n", "\0"], ["\n", "\u{FFFD}"], $value);

            return $read === $value ? $node : $this->read->withValue($node, $read);
        }
        $children = $this->read->childList($node);
        $changed = array_map($this->asRead(...), $children);

        return $changed === $children ? $node : $this->read->with($node, ['children' => $changed]);
    }
}
