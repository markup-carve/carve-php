<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-117: a lost block can read back as several, which moves the blocks behind it, and `LiveText` can write the source
 * anew. A report then names a block that the source holds.
 *
 * @internal
 */
final class StandingNodes
{
    /**
     * @var array<string, true> The nodes that read back as supplied.
     */
    private array $paths = [];

    private readonly CompareSession $compare;

    private readonly ReadonlyInput $input;

    private readonly VanishedBlocks $vanished;

    private CitedReading $cited;

    public function __construct(private readonly NodeRead $read)
    {
        $this->compare = new CompareSession(new TextWriteContext());
        $this->input = new ReadonlyInput(kinds: true, nodeIds: false);
        $this->vanished = new VanishedBlocks($read);
    }

    /**
     * The losses of `$written` without those of a node that its source holds, unless no loss would be left. The reports
     * of a tree without a span and without a block extension were made for its source, unless that is `$respelled`.
     */
    public function without(Document $tree, WriteResult $written, bool $respelled): WriteResult
    {
        if (
            array_filter($written->diagnostics, $this->isContent(...)) === []
            || (!$respelled && !$this->holdsSpanOrExtension($tree))
        ) {
            return $written;
        }
        $limit = new SpanLimit($this->read, $tree);

        // An added mark can stand where the count is still above the limit.
        return $limit->reported($this->withoutStanding($limit->tree() ?? $tree, $written));
    }

    private function withoutStanding(Document $tree, WriteResult $written): WriteResult
    {
        $spans = new SpelledSpans($this->read, $tree);
        $marked = $spans->tree();

        if ($marked === null) {
            return $this->settled($tree, $written);
        }
        $settled = $spans->located($this->settled($marked, $spans->placed($written)));

        return $this->withLostCounts($tree, $spans, $written, $settled);
    }

    /**
     * `$settled` with the reports of `$written` on counts whose cell does not stand: its mark can stand and belong to
     * another cell.
     */
    private function withLostCounts(Document $tree, SpelledSpans $spans, WriteResult $written, WriteResult $settled): WriteResult
    {
        $kept = [];
        foreach ($settled->diagnostics as $entry) {
            $kept[(string)$entry->path] = true;
        }
        $lost = array_filter(
            $written->diagnostics,
            fn (Diagnostic $entry): bool => !isset($kept[(string)$entry->path])
                && preg_match('~^(.*)/(?:col|row)span$~sD', (string)$entry->path, $match) === 1
                && !$this->stands($spans->writtenPath($match[1])),
        );

        return $lost === [] ? $settled
            : new WriteResult($settled->source, EntryOrder::sort($tree, [...$settled->diagnostics, ...array_values($lost)]));
    }

    private function holdsSpanOrExtension(Node $node): bool
    {
        if ($node instanceof BlockExtension) {
            return true;
        }
        if ($node instanceof TableCell) {
            return $node->span !== null || $node->colspan !== null || $node->rowspan !== null;
        }
        foreach ($this->read->childList($node) as $child) {
            if (!$child instanceof InlineContent && $this->holdsSpanOrExtension($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the entry is about a node or its text. An equal node can still lack another field, as a span count.
     */
    private function isContent(Diagnostic $entry): bool
    {
        return $entry->code->value === 'structure-unspellable'
            || ($entry->code->value === 'field-unspellable' && preg_match('~/(?:value|href)$~D', (string)$entry->path) === 1);
    }

    private function settled(Document $tree, WriteResult $written): WriteResult
    {
        $back = $this->compare->withForms($this->compare->unpositioned($written->source));
        $this->cited = new CitedReading($tree);
        $crs = new ReportedCrs($this->read, $tree, $written->diagnostics);
        $this->collect((new ReadExtensions($this->read))->in($crs->cut(), $back, $written->diagnostics), $back, '');
        $kept = $this->paths === [] ? $written->diagnostics : array_values(array_filter(
            $written->diagnostics,
            fn (Diagnostic $entry): bool => !$this->isContent($entry) || !$this->stands((string)$entry->path)
                || $crs->has((string)$entry->path),
        ));

        return $kept === [] ? $written : new WriteResult($written->source, $kept);
    }

    /**
     * Beside the blocks that read back as none, fewer nodes than supplied do not show which one is lost, so only a longer
     * or equally long list counts.
     */
    private function collect(Node $node, Node $back, string $path): void
    {
        $supplied = array_filter($this->read->childList($node), fn (Node $child): bool => !$this->vanished->has($child));
        [$nodes, $at] = $this->cited->expanded($supplied);
        $read = array_values($this->read->childList($back));
        $count = count($nodes);
        $extra = count($read) - $count;
        if ($extra < 0) {
            return;
        }
        for ($head = 0; $head < $count && $this->isEqual($nodes[$head], $read[$head]); $head++) {
            $this->addPaths($path, $at[$head]);
        }
        for ($tail = $count - 1; $tail >= $head && $this->isEqual($nodes[$tail], $read[$tail + $extra]); $tail--) {
            $this->addPaths($path, $at[$tail]);
        }
        for ($i = $head; $extra === 0 && $i <= $tail; $i++) {
            if ($this->isEqual($nodes[$i], $read[$i])) {
                $this->addPaths($path, $at[$i]);
            } elseif ($nodes[$i]->type() === $read[$i]->type() && count($at[$i]) === 1) {
                $this->collect($nodes[$i], $read[$i], "$path/children/{$at[$i][0]}");
            }
        }
    }

    /**
     * @param string $path
     * @param array<int> $children
     */
    private function addPaths(string $path, array $children): void
    {
        foreach ($children as $at) {
            $this->paths["$path/children/$at"] = true;
        }
    }

    private function isEqual(Node $node, Node $back): bool
    {
        return TreeEquality::equal($this->input->subtree($node), $this->compare->form($back));
    }

    private function stands(string $path): bool
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($this->paths[$at])) {
                return true;
            }
        }

        return false;
    }
}
