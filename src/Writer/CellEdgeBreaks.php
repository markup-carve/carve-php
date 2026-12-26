<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-067, C2-W-088, C2-W-117: a soft break at the start or end of a table cell has no spelling, so no candidate of the
 * repair reads back beside one. A source that does not read back without these breaks gives way to the write of the tree
 * without them, whose escapes and losses are those of the other nodes.
 *
 * @internal
 */
final class CellEdgeBreaks
{
    /**
     * The slots with no place in the source.
     *
     * @var array<string>
     */
    private const UNWRITTEN = ['longDescription', 'metadata', 'short'];

    /**
     * The indexes of the breaks left out, by the path of their list.
     *
     * @var array<string, array<int>>
     */
    private array $removed = [];

    /**
     * The supplied index of each node that stays in such a list.
     *
     * @var array<string, array<int>>
     */
    private array $kept = [];

    /**
     * The paths that the first write reports.
     *
     * @var array<string, int>
     */
    private array $lost = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param \MarkupCarve\Carve\Writer\WriteResult $written The write of `$tree`.
     * @param \Closure(
     *     \MarkupCarve\Carve\Ast\Node\Document,
     *     \MarkupCarve\Carve\Layout\Layout|null,
     * ): \MarkupCarve\Carve\Writer\WriteResult $write
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document, string): bool $readsBack Whether a source reads back as a tree.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null Null where `$written` stays.
     */
    public function with(Document $tree, ?Layout $layout, WriteResult $written, Closure $write, Closure $readsBack): ?WriteResult
    {
        if ($written->diagnostics === []) {
            return null;
        }
        $this->lost = array_flip(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics));
        $other = $this->without($tree, '');
        if (!$other instanceof Document || $this->removed === [] || $readsBack($other, $written->source)) {
            return null;
        }
        $result = $write($other, LineEndBlanks::remapLayout($layout, $this->removed));
        $entries = array_map($this->moved(...), $result->diagnostics);
        foreach ($this->removed as $path => $breaks) {
            foreach ($breaks as $at) {
                $entries[] = $this->lostBreak($path . '/' . $at);
            }
        }

        return new WriteResult($result->source, EntryOrder::sort($tree, $entries));
    }

    private function without(Node $node, string $path): Node
    {
        if ($node instanceof CellParagraph) {
            return $this->cell($node, $path . '/children');
        }
        $isBlock = $node instanceof BlockExtension;
        if ($node instanceof InlineExtension || $node instanceof IncludeNode || ($isBlock && !isset($this->lost[$path]))) {
            return $node;
        }
        // A lost extension is written as its fallback.
        $only = $isBlock ? 'fallback' : null;
        $changes = [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            if ($value instanceof Node || ($only ?? $field) !== $field || in_array($field, self::UNWRITTEN, true)) {
                continue;
            }
            $children = [];
            foreach ($value as $at => $child) {
                $children[$at] = $child instanceof Node ? $this->without($child, $path . '/' . $field . '/' . $at) : $child;
            }
            if ($children !== $value) {
                $changes[$field] = $children;
            }
        }

        return $changes === [] ? $node : $this->read->with($node, $changes);
    }

    private function cell(CellParagraph $cell, string $path): CellParagraph
    {
        $nodes = $this->read->childList($cell);
        $content = array_keys(array_filter($nodes, static fn (Node $node): bool => !$node instanceof SoftBreak
            && !$node instanceof HardBreak && !($node instanceof Text && trim($node->value, " \t") === '')));
        $first = $content[0] ?? count($nodes);
        $last = $content === [] ? -1 : $content[count($content) - 1];
        $removed = [];
        $kept = [];
        foreach ($nodes as $at => $node) {
            if ($node instanceof SoftBreak && ($at < $first || $at > $last)) {
                $removed[] = $at;
            } else {
                $kept[$at] = $node;
            }
        }
        if ($removed === []) {
            return $cell;
        }
        $this->removed[$path] = $removed;
        $this->kept[$path] = array_keys($kept);

        return $this->read->withChildren($cell, array_values($kept));
    }

    /**
     * The entry at its place in the supplied tree.
     */
    private function moved(Diagnostic $entry): Diagnostic
    {
        $path = '';
        foreach (array_slice(explode('/', (string)$entry->path), 1) as $step) {
            $path .= '/' . (ctype_digit($step) ? $this->kept[$path][(int)$step] ?? $step : $step);
        }

        return $path === (string)$entry->path ? $entry
            : new Diagnostic($entry->code, $entry->severity, $entry->channel, $entry->message, $path);
    }

    private function lostBreak(string $path): Diagnostic
    {
        $message = 'Carve source cannot spell a soft_break node here';

        return new Diagnostic(new RecordCode('structure-unspellable'), Severity::Warning, Channel::RenderLoss, $message, $path);
    }
}
