<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

/**
 * C2-W-117: the inline nodes of a tree that a write loses without a report.
 *
 * @internal
 */
final class SilentLosses
{
    private readonly NodeRead $read;

    /**
     * @var array<int, true> The nodes with a report, by object id.
     */
    private array $reported = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(Document $tree, array $diagnostics)
    {
        $this->read = new NodeRead();
        foreach ($diagnostics as $entry) {
            $path = (string)$entry->path;
            $isNode = $entry->knownCode() === DiagnosticCode::StructureUnspellable;
            $node = $isNode || str_ends_with($path, '/value') ? $this->read->nodeAt($tree, $path) : null;
            // A comment that takes in more text is still a comment, so the report of its value covers no lost node.
            if ($node !== null && ($isNode || $this->isKeyedByValue($node))) {
                $this->reported[spl_object_id($node)] = true;
            }
        }
    }

    /**
     * How many nodes of the leaf `$held` have no report and do not stand in the leaf `$back`.
     */
    public function in(WrittenLeaf $held, WrittenLeaf $back): int
    {
        $wanted = [];
        foreach ($held->nodes as $node) {
            if (!isset($this->reported[spl_object_id($node)])) {
                $key = $this->key($node);
                $wanted[$key] = ($wanted[$key] ?? 0) + 1;
            }
        }
        foreach ($back->nodes as $node) {
            $key = $this->key($node);
            if (($wanted[$key] ?? 0) > 0) {
                $wanted[$key]--;
            }
        }

        return array_sum($wanted);
    }

    private function key(Node $node): string
    {
        return $node->type()->value . ($this->isKeyedByValue($node) ? ' ' . $this->read->value($node) : '');
    }

    /**
     * Whether another value makes another node: a stray span is no node of the tree.
     */
    private function isKeyedByValue(Node $node): bool
    {
        return WrittenLeaves::isSpan($node);
    }
}
