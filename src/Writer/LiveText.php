<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088, C2-W-112: where the writer joins, drops or moves a node, the text behind it can read back as a construct that
 * the tree does not hold. Such a construct takes a backslash. Only a write with a loss is read here.
 *
 * @internal
 */
final readonly class LiveText
{
    /**
     * Each round reads the whole source once, so the cost stays linear.
     *
     * @var int
     */
    private const ROUNDS = 8;

    /**
     * `$written` with a source where no text or value reads back as a construct that `$tree` does not hold. A write
     * without a loss reads back as its tree and stays as it is.
     */
    public function escaped(Document $tree, WriteResult $written): WriteResult
    {
        return $this->read($tree, $written)->result;
    }

    /**
     * `escaped()` with what the source reads as.
     */
    public function read(Document $tree, WriteResult $written): ReadWrite
    {
        if ($written->diagnostics === []) {
            return new ReadWrite($written);
        }
        $live = new LiveTree($tree, $written->diagnostics);
        $reading = $this->safest($live, $written->source);
        if ($live->hasEscapedCitation()) {
            $reading = $this->besideCitations($tree, $reading, $written);
        }
        $escaped = new ReadWrite(new WriteResult($reading->source, $written->diagnostics), $reading->read);

        return $escaped->reporting(
            (new StandingNodes(new NodeRead()))->without($tree, $escaped->result, $reading->source !== $written->source),
        );
    }

    /**
     * `$reading`, where a citation took a backslash before it, or the one without that. Where not all beside the citation reads
     * back in `$reading`, its closing bracket or a text can take part, and `KeptNodes` writes what is lost. A loss that has
     * a report leaves the backslash if nothing else takes one, or if what does splits the citation or loses a node.
     */
    private function besideCitations(Document $tree, LiveReading $reading, WriteResult $written): LiveReading
    {
        $cited = new CitedReading($tree);
        if ($cited->isWhole($tree, $reading->read)) {
            return $reading;
        }
        $live = new LiveTree($tree, $written->diagnostics, false);
        $bare = $this->safest($live, $written->source);
        $holds = static fn (LiveReading $of): bool => $cited->holdsNodes($tree, $of->read, $written->diagnostics);
        // C2-W-117: a backslash in a copied citation changes what the tree holds; one in front of it does not.
        $isWorse = !$bare->isSaferThan($reading)
            && ($live->wholeCitations($bare->source) < $live->wholeCitations($reading->source) || !$holds($bare));
        $isKept = ($isWorse || $bare->source === $written->source) && $holds($reading);

        return $isKept ? $reading : $bare;
    }

    /**
     * An escaped construct can uncover another one, so a round that gains nothing is followed by one more.
     */
    private function safest(LiveTree $tree, string $source): LiveReading
    {
        $reading = $tree->read($source);
        $best = $reading;
        $idle = 0;
        for ($round = 0; $round < self::ROUNDS && $idle < 2 && $best->live !== []; $round++) {
            $reading = $this->next($tree, $reading);
            if ($reading === null) {
                break;
            }
            $idle++;
            if ($reading->isSaferThan($best)) {
                $best = $reading;
                $idle = 0;
            }
        }

        if ($best->activeConstructs() !== []) {
            $source = (new LivePlaces($best->source, LinkMark::Open))->blanket($best->activeConstructs());
            $reading = $source === null ? $best : $tree->read($source);
            $best = $reading->isSaferThan($best) ? $reading : $best;
        }

        return $best;
    }

    /**
     * The safest of the ways to escape `$reading`, or null where nothing in it takes a backslash.
     */
    private function next(LiveTree $tree, LiveReading $reading): ?LiveReading
    {
        $active = $reading->activeConstructs();
        $hasImage = array_filter($reading->live, static fn (LiveConstruct $construct): bool => $construct->type === NodeType::Image) !== [];
        $marks = $hasImage ? LinkMark::cases() : [LinkMark::Open, LinkMark::Close];
        $best = null;
        foreach (count($active) === count($reading->live) ? [$active] : [$reading->live, $active] as $chosen) {
            foreach ($marks as $mark) {
                $source = (new LivePlaces($reading->source, $mark))->escaped($chosen, $tree);
                $next = $source === null ? null : $tree->read($source);
                if ($next !== null && ($best === null || $next->isSaferThan($best))) {
                    $best = $next;
                }
            }
        }

        return $best;
    }
}
