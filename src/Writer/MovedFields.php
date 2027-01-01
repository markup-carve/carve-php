<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;

/**
 * C2-W-117: the attributes of a paragraph whose attribute line stands above another block in the source. A lost node that
 * starts the paragraph, or its text behind a line comment, can open that block, and the comparison with the read-back
 * stops at the other loss.
 *
 * @internal
 */
final class MovedFields
{
    /**
     * @var string
     */
    private const FIELD = 'attrs';

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * The result of `$spelled`, the write of `$tree`, with the reports that it lacks.
     */
    public function with(Document $tree, ReadWrite $spelled): WriteResult
    {
        $written = $spelled->result;
        $lost = $this->lost($written);
        $hosts = $this->hosts($tree, $written, $lost);
        if ($hosts === []) {
            return $written;
        }
        $missing = $this->counts($tree, $lost);
        foreach ($this->counts($spelled->source(), []) as $key => $count) {
            $missing[$key] = ($missing[$key] ?? 0) - $count;
        }
        $losses = new State([], false, false);
        foreach ($hosts as $key => $paths) {
            // Where fewer are missing, one of them stands, and nothing tells which.
            foreach (count($paths) <= ($missing[$key] ?? 0) ? $paths : [] as $path) {
                $losses->lose($path, Kinds::name($this->read->at($tree, $path)), self::FIELD);
            }
        }

        return $losses->losses === [] ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$losses->losses]));
    }

    /**
     * The paths of the lost nodes and fields, and of the nodes that lose something in their attributes.
     *
     * @return array<string, true>
     */
    private function lost(WriteResult $written): array
    {
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $lost[$path] = true;
            $lost[preg_replace('~/' . self::FIELD . '(?:/.*)?$~', '', $path) ?? $path] = true;
        }
        // The whole document is reported beside what it loses.
        unset($lost['']);

        return $lost;
    }

    /**
     * The paths of the paragraphs with a loss in their content and none of their own, by their attributes.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, true> $lost
     *
     * @return array<string, list<string>>
     */
    private function hosts(Document $tree, WriteResult $written, array $lost): array
    {
        $hosts = [];
        $seen = [];
        foreach ($written->diagnostics as $entry) {
            $at = (string)$entry->path;
            while (($at = substr($at, 0, (int)strrpos($at, '/'))) !== '' && !isset($seen[$at])) {
                $seen[$at] = true;
                $node = $this->read->at($tree, $at);
                $key = $node instanceof Paragraph ? $this->key($node) : null;
                if ($key !== null && !$this->isLost($at, $lost)) {
                    $hosts[$key][] = $at;
                }
            }
        }

        return $hosts;
    }

    /**
     * @param string $path
     * @param array<string, true> $lost
     */
    private function isLost(string $path, array $lost): bool
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($lost[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, true> $lost The paths of the nodes to leave out.
     *
     * @return array<string, int> The number of paragraphs with the same attributes.
     */
    private function counts(Node $tree, array $lost): array
    {
        $counts = [];
        $nodes = ['' => $tree];
        while ($nodes !== []) {
            $path = array_key_last($nodes);
            $node = array_pop($nodes);
            $key = $node instanceof Paragraph ? $this->key($node) : null;
            if ($key !== null) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            foreach ($this->read->fieldValues($node) as $field => $value) {
                foreach ($value instanceof Node ? [$value] : $value as $at => $child) {
                    $here = $path . '/' . $field . ($value instanceof Node ? '' : '/' . $at);
                    if ($child instanceof Node && !isset($lost[$here])) {
                        $nodes[$here] = $child;
                    }
                }
            }
        }

        return $counts;
    }

    private function key(Paragraph $paragraph): ?string
    {
        $attributes = $paragraph->attrs;

        return $attributes === null ? null : serialize([$attributes->id, $attributes->classes, $attributes->keyValues]);
    }
}
