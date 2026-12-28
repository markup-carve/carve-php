<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Writer\Check\SpanMarkRows;

/**
 * C2-W-145: a supplied tree with the marks of its span counts, so that each comparison of the write has the cells that
 * the source reads back as. An added mark has the place of its covering cell in the supplied tree.
 *
 * @internal
 */
final class SpelledSpans
{
    private readonly SpanMarkRows $marks;

    /**
     * The written place of each supplied cell of a changed row.
     *
     * @var array<string, string>
     */
    private array $written = [];

    /**
     * The added marks by their written place, each with the supplied place of its covering cell.
     *
     * @var array<string, array{\MarkupCarve\Carve\Ast\Node, string}>
     */
    private array $added = [];

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\Diagnostic> The counts that no mark spells.
     */
    private array $lost = [];

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
        $this->marks = new SpanMarkRows($read, $tree);
        foreach ($this->marks->rows as $row => $cells) {
            foreach ($cells as $at => [$cell, $path]) {
                // The added marks of a cell stand behind it, or in a row below.
                if (isset($this->written[$path]) || !str_starts_with($path, $row . '/')) {
                    $this->added[$row . '/children/' . $at] = [$cell, $path];
                } else {
                    $this->written[$path] = $row . '/children/' . $at;
                }
            }
        }
    }

    /**
     * Null where the tree holds the mark of every count, or no mark can spell it.
     */
    public function tree(): ?Document
    {
        if ($this->marks->rows === []) {
            return null;
        }
        $tree = $this->marked($this->tree, '');
        if (!$tree instanceof Document) {
            return null;
        }
        $left = new SpanMarkRows($this->read, $tree);
        if ($left->rows === [] && $left->unspelled === []) {
            return $tree;
        }
        $derived = (new DerivedCounts($this->read))->in($tree);
        $this->lost = $this->lostCounts($this->tree, $derived, '');

        return $derived;
    }

    /**
     * The counts that the marks of `$written` do not give, at their places in the supplied tree.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lostCounts(Node $node, Document $written, string $path): array
    {
        if ($node instanceof TableCell) {
            $read = $this->nodeAt($written, $this->writtenPath($path));
            $lost = [];
            foreach (['colspan', 'rowspan'] as $field) {
                $count = $field === 'colspan' ? $node->colspan : $node->rowspan;
                $back = $field === 'colspan' ? $read?->colspan : $read?->rowspan;
                if (($count ?? 1) !== ($back ?? 1)) {
                    $lost[] = (new LossEntry())->field($node, $path, $field);
                }
            }

            return $lost;
        }
        $lost = [];
        foreach ($this->read->walkedValues($node) as $name => $value) {
            foreach (is_array($value) ? $value : ['' => $value] as $at => $child) {
                if ($child instanceof Node) {
                    array_push($lost, ...$this->lostCounts($child, $written, "{$path}/{$name}" . ($at === '' ? '' : "/{$at}")));
                }
            }
        }

        return $lost;
    }

    private function nodeAt(Document $tree, string $path): ?TableCell
    {
        $node = $tree;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $node = match (true) {
                $node instanceof Node => $this->read->field($node, $step),
                is_array($node) => $node[$step] ?? null,
                default => null,
            };
        }

        return $node instanceof TableCell ? $node : null;
    }

    /**
     * The losses of the supplied tree at their places in the written one.
     */
    public function placed(WriteResult $written): WriteResult
    {
        $entries = new LossEntry();
        $marks = [];
        foreach ($this->added as $place => [$mark, $covering]) {
            $marks[$covering . '/' . $this->read->span($mark)][] = $entries->node($mark, $place);
        }
        $losses = [];
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            // The written tree has a mark for each row and column of a count.
            array_push($losses, ...($marks[$path] ?? [$path === '' ? $entry : $entries->at($entry, $this->writtenPath($path))]));
        }

        return new WriteResult($written->source, $losses);
    }

    /**
     * The losses of the written tree at their places in the supplied one.
     */
    public function located(WriteResult $written): WriteResult
    {
        $entries = new LossEntry();
        $losses = [];
        foreach ($this->lost as $entry) {
            $losses[$entry->code->value . ' ' . $entry->path] = $entry;
        }
        foreach ($written->diagnostics as $entry) {
            [$mark, $covering] = $this->added[(string)preg_replace('~/span$~D', '', (string)$entry->path)] ?? [null, ''];
            $moved = match (true) {
                $entry->path === null => $entry,
                // The supplied tree has the count alone.
                $mark !== null => $entries->field($mark, $covering, $this->read->span($mark) ?? 'span'),
                default => $entries->at($entry, $this->suppliedPath($entry->path)),
            };
            // The marks of one count share its place.
            $losses[$moved->code->value . ' ' . $moved->path] ??= $moved;
        }

        return new WriteResult($written->source, EntryOrder::sort($this->tree, array_values($losses)));
    }

    public function writtenPath(string $path): string
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($this->written[$at])) {
                return $this->written[$at] . substr($path, strlen($at));
            }
        }

        return $path;
    }

    public function suppliedPath(string $path): string
    {
        for ($row = $path; $row !== ''; $row = substr($row, 0, (int)strrpos($row, '/'))) {
            $cells = $this->marks->rows[$row] ?? null;
            if ($cells === null) {
                continue;
            }
            $steps = explode('/', substr($path, strlen($row)), 4);
            $cell = ($steps[1] ?? '') === 'children' ? $cells[(int)($steps[2] ?? 0)][1] ?? null : null;

            return $cell === null ? $path : $cell . (isset($steps[3]) ? '/' . $steps[3] : '');
        }

        return $path;
    }

    private function marked(Node $node, string $path): Node
    {
        $cells = $this->marks->rows[$path] ?? null;
        if ($cells !== null) {
            return $this->read->withChildren($node, array_column($cells, 0));
        }
        $changed = [];
        foreach ($this->read->walkedValues($node) as $name => $value) {
            if ($value instanceof Node && $this->marks->holds("{$path}/{$name}")) {
                $changed[$name] = $this->marked($value, "{$path}/{$name}");
            } elseif (is_array($value)) {
                foreach ($value as $at => $child) {
                    if ($child instanceof Node && $this->marks->holds("{$path}/{$name}/{$at}")) {
                        $value[$at] = $this->marked($child, "{$path}/{$name}/{$at}");
                        $changed[$name] = $value;
                    }
                }
            }
        }

        return $changed === [] ? $node : $this->read->with($node, $changed);
    }
}
