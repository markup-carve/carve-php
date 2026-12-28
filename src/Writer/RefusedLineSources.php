<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-X-023: a source that does not read back gives way to the fallback, whose line blocks may hold line comments too. Such
 * an extension is written once more without its source, so that `LineBlockComments` reads the fallback. The same holds for
 * an inline extension with hard breaks in its fallback, which `RowBreakLimit` counts (C2-L-035).
 *
 * @internal
 */
final class RefusedLineSources
{
    /**
     * @var array<string, true> The paths of the lost nodes.
     */
    private array $lost = [];

    public function __construct(private readonly NodeRead $read, WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    /**
     * The tree without these sources, or null where none hides such a comment.
     */
    public function without(Document $tree): ?Document
    {
        $copy = $this->lost === [] ? null : $this->changed($tree, '');

        return $copy instanceof Document ? $copy : null;
    }

    private function changed(Node $node, string $path): ?Node
    {
        $hides = isset($this->lost[$path]) && match (true) {
            $node instanceof BlockExtension => $this->hidesComments($node),
            $node instanceof InlineExtension => $this->hidesBreaks($node),
            default => false,
        };
        $changes = $hides ? ['source' => null] : [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            $isList = !$value instanceof Node;
            foreach ($isList ? $value : [$value] as $at => $child) {
                $copy = $child instanceof Node && !$child instanceof Text
                    ? $this->changed($child, $path . '/' . $field . ($isList ? '/' . $at : '')) : null;
                if ($copy === null) {
                    continue;
                }
                if ($isList) {
                    $value[$at] = $copy;
                }
                $changes[$field] = $isList ? $value : $copy;
            }
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    private function hidesComments(BlockExtension $node): bool
    {
        return $node->source !== null
            && (new LineBlockComments($this->read))->in(new Document([$this->read->with($node, ['source' => null])])) !== [];
    }

    private function hidesBreaks(InlineExtension $node): bool
    {
        return $node->source !== null && $this->holdsHardBreak($this->read->nodes($node, 'fallback') ?? []);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function holdsHardBreak(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof HardBreak || $this->holdsHardBreak($this->read->childList($node))) {
                return true;
            }
        }

        return false;
    }
}
