<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use JsonException;
use MarkupCarve\Carve\Ast\Node\Document;

/**
 * C2-W-117: a loss ends the escape rounds of its block, and the texts beside it can then take in a node that has a
 * spelling. Such a tree is written once more with each lost node in the form that its source gives, which ends no round.
 * What is lost all the same gets a report.
 *
 * @phpstan-import-type SpelledWrite from \MarkupCarve\Carve\Writer\MovedLayout
 *
 * @internal
 */
final readonly class KeptNodes
{
    private WrittenLeaves $leaves;

    public function __construct()
    {
        $this->leaves = new WrittenLeaves();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\ReadWrite $written The write of `$tree`.
     * @param SpelledWrite $write
     */
    public function in(Document $tree, ReadWrite $written, Closure $write): WriteResult
    {
        if ($written->result->diagnostics === []) {
            return $written->result;
        }
        $lost = $this->lost($tree, $written);
        $hasCited = $this->hasCited($tree);
        $isWhole = $hasCited && (new CitedReading($tree))->isWhole($tree, $written->source(), true);
        if ($lost === [] && (!$hasCited || $isWhole)) {
            return $written->result;
        }
        $first = $written;
        $silent = $lost;
        // The report of a hard break can be wrong, so one is left out only beside a node that the write with it loses.
        // Where all beside the citations stands, only reports are missing.
        foreach ($isWhole ? [] : [1, 2] as $attempt) {
            $settled = new SettledTree($tree, $write, $attempt === 1 ? [] : $lost, $hasCited);
            foreach ([1, 2] as $choice) {
                [$second, $hasNoLoss] = $this->settledWrite($settled, $first, $silent, $write);
                $left = $second === null ? [] : $this->lost($tree, $second);
                // The first write names the losses of some lines at a node above them only. A copied citation stands in the
                // second one as what it reads as, so that one has to lose less by its reports.
                $unnamed = $written === $first && !$hasCited ? $settled->unnamed() : 0;
                if ($second !== null && $this->isBetter($tree, [$second, $left], [$written, $lost, $unnamed], $hasNoLoss, $hasCited)) {
                    [$written, $lost] = [$second, $left];
                }
                $isLast = $lost === [] || $choice === 2 || !$hasCited;
                $inner = $isLast ? $silent : $this->innermost([...$silent, ...$left]);
                if ($inner === $silent) {
                    break;
                }
                $silent = $inner;
            }
            if ($lost === [] || !$settled->hasKeptHardBreak()) {
                break;
            }
        }

        $reports = $this->reports($tree, $lost);

        return $reports === [] ? $written->result
            : new WriteResult($written->result->source, EntryOrder::sort($tree, [...$written->result->diagnostics, ...$reports]));
    }

    /**
     * The nodes of `$lost` that hold no other one. A node around a copied citation can be lost only with a link in it, so
     * there the inner nodes are settled alone.
     *
     * @param array<string> $lost
     *
     * @return array<string>
     */
    private function innermost(array $lost): array
    {
        $above = (new NodePaths())->above($lost);

        return array_values(array_unique(array_filter($lost, static fn (string $path): bool => !isset($above[$path]))));
    }

    /**
     * Whether `$tree` holds a citation with a copied source that reads as nodes. The brackets beside one can join it.
     */
    private function hasCited(Document $tree): bool
    {
        foreach ($this->leaves->in($tree) as $leaf) {
            if ($leaf->citedPaths !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$second` loses fewer nodes than `$first`, or as many in a source that `fmt` keeps, and has no more live text.
     * Each stands with the nodes that it loses without a report. One that is whole beside its reports also stands for one
     * that reads as something else beside a citation: there a text is lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array{\MarkupCarve\Carve\Writer\ReadWrite, array<string>} $second
     * @param array{\MarkupCarve\Carve\Writer\ReadWrite, array<string>, int} $first With the number of its unnamed losses.
     * @param bool $isWhole
     * @param bool $hasCited
     */
    private function isBetter(Document $tree, array $second, array $first, bool $isWhole, bool $hasCited): bool
    {
        $before = count($first[0]->result->diagnostics) + count($first[1]) + $first[2];
        $after = count($second[0]->result->diagnostics) + count($second[1]);

        if (count($second[1]) > count($first[1]) || $after > $before) {
            return false;
        }
        if ($isWhole && $hasCited && !(new LostShortcuts($tree))->isSame($first[0]->source(), $second[0]->source())) {
            return true;
        }

        // As many silent losses are no gain where another node is one of them.
        if (!$hasCited && count($second[1]) === count($first[1]) && array_diff($second[1], $first[1]) !== []) {
            return false;
        }

        return (($isWhole && !$hasCited) || [count($second[1]), $after] !== [count($first[1]), $before])
            && !$this->isLessSafe($tree, $second[0]->result, $first[0]->result);
    }

    /**
     * The write of the tree of `$settled` without its losses, null where there is none, and whether that tree has no loss.
     *
     * @param \MarkupCarve\Carve\Writer\SettledTree $settled
     * @param \MarkupCarve\Carve\Writer\ReadWrite $written
     * @param array<string> $lost
     * @param SpelledWrite $write
     *
     * @return array{\MarkupCarve\Carve\Writer\ReadWrite|null, bool}
     */
    private function settledWrite(SettledTree $settled, ReadWrite $written, array $lost, Closure $write): array
    {
        try {
            $copy = $settled->without($written->result->diagnostics, $lost);
            $second = $copy === null ? null : $write($copy, new MovedLayout($settled->settledPath(...)));
        } catch (JsonException) {
            // A text that is no UTF-8 can stop the read-back of another tree than the supplied one.
            return [null, false];
        }

        return $second === null ? [null, false]
            : [$second->reporting($settled->restored($second->result)), $second->result->diagnostics === []];
    }

    /**
     * Whether a text of `$second` reads as a construct that `$tree` does not hold where the one of `$first` does not.
     */
    private function isLessSafe(Document $tree, WriteResult $second, WriteResult $first): bool
    {
        $live = static fn (WriteResult $written): LiveReading => (new LiveTree($tree, $written->diagnostics))->read($written->source);

        return $live($second)->hasMoreLiveThan($live($first));
    }

    /**
     * @return array<string> The paths of the nodes and definitions of `$tree` that are lost without a report.
     */
    private function lost(Document $tree, ReadWrite $written): array
    {
        $source = $written->source();
        $silent = new SilentLosses($written->result);
        $definitions = $this->leaves->definitions($tree);
        $lost = $definitions === [] ? [] : $silent->definitions($definitions, $this->leaves->definitions($source));
        $held = $this->filled($tree);
        $back = $this->filled($source);
        // A paragraph that is gone and one that is split give the same count.
        $isJoined = count($held) !== count($back) || $this->holdsBlankLine($held);
        $pairs = new LeafPairs($held, $back, $source, $isJoined);
        foreach ($pairs->all() as [$held, $back]) {
            foreach ($silent->in($held, $back) as $path) {
                // The writer joins spans side by side, and the report names those behind the first one.
                if (!isset($held->spanPaths[$path])) {
                    $lost[] = $path;
                }
            }
        }

        if ($lost === []) {
            return [];
        }
        $cover = new LossCover($tree, $written->result->diagnostics, $pairs->isJoined());

        return array_values(array_filter($lost, static fn (string $path): bool => !$cover->has($path)));
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     */
    private function holdsBlankLine(array $leaves): bool
    {
        foreach ($leaves as $leaf) {
            if ($leaf->holdsBlankLine) {
                return true;
            }
        }

        return false;
    }

    /**
     * The leaves of `$tree` that hold something: an empty block has no spelling, and those behind it move up.
     *
     * @return array<string, \MarkupCarve\Carve\Writer\WrittenLeaf>
     */
    private function filled(Document $tree): array
    {
        return array_filter($this->leaves->in($tree), static function (WrittenLeaf $leaf): bool {
            if ($leaf->nodes !== [] || $leaf->extensions !== []) {
                return true;
            }
            foreach ($leaf->texts as $text) {
                if ($text->value !== '') {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string> $lost
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic> A report for each node at the paths of `$lost`.
     */
    private function reports(Document $tree, array $lost): array
    {
        $entries = new LossEntry();
        $read = new NodeRead();
        $reports = [];
        foreach ($lost as $path) {
            $node = $read->at($tree, $path);
            if ($node !== null) {
                $reports[] = $entries->node($node, $path);
            }
        }

        return $reports;
    }
}
