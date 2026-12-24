<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * carve#8683: what the coming rounds of a kind rescue ask for in one long list. What a round asks at a child depends on
 * the children near it, so the rounds run on a window of the list, and the window moves with them. The caller confirms
 * the last round with a parse of the group.
 *
 * A round can also ask at children ahead of the first one, some of them behind the window. That is safe to leave to
 * their own rounds only where the order of the rounds changes nothing, which a second run of the window tests. A round
 * that reports a construct asks for its kind in the whole leaf block, so it ends the walk.
 *
 * @internal
 */
final class InlineWindows
{
    /**
     * @var int The children of a window.
     */
    private const WINDOW = 24;

    /**
     * @var int The children at the end of a window whose repair the text behind it can change.
     */
    private const MARGIN = 8;

    private readonly WriterState $probe;

    /**
     * Whether the last round found the window read back.
     */
    private bool $readsBack = false;

    /**
     * Whether a round of the last run asked at more than one child.
     */
    private bool $asksAhead = false;

    public function __construct(private readonly WriterState $w, private readonly InlineList $list)
    {
        $this->probe = Respell::isolatedProbeWriter($w);
    }

    /**
     * The last round the windows foresee from the child `$place` on, or null.
     */
    public function last(int $place): ?InlineStop
    {
        $count = count($this->list->nodes);
        $last = null;
        $from = $place;
        do {
            $start = $this->start($from);
            $end = $start + self::WINDOW;
            // A window that ends just before the end of the list reads the cut there as a fault.
            $end = $count - $end < self::MARGIN ? $count : $end;
            $reach = $end === $count ? $count : $end - self::MARGIN;
            $held = $this->offsets($start, $end);
            $stop = $this->walk($start, $end, $reach, true);
            $next = $this->readsBack ? $reach : ($stop->place ?? $from);
            if ($this->asksAhead && !$this->sameInOrder($stop, $held, $start, $end, $next)) {
                break;
            }
            $last = $stop ?? $last;
            if ($next < $reach || $next <= $from || $next >= $count) {
                break;
            }
            // The end of the window may have changed what the children behind the round ask for.
            $this->reset($held, $next + 1, $end);
            $from = $next;
        } while (!$this->w->exhausted());
        if ($last !== null) {
            $this->probe->escapes = array_replace($this->probe->escapes, $last->before);
        }

        return $last;
    }

    /**
     * The escapes the rounds of the windows placed from the child `$from` on, by the child they stand in.
     *
     * @return array<int, list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function escapes(int $from): array
    {
        $escapes = [];
        foreach ($this->list->texts($from, count($this->list->nodes)) as $text) {
            foreach (array_diff($this->probe->escapesOf($text), $this->w->escapesOf($text)) as $at) {
                $escape = new Escape($text, $at);
                $escapes[$this->list->placeOf($escape) ?? $from][] = $escape;
            }
        }

        return $escapes;
    }

    /**
     * The first child of the window for the rounds at `$place`: a node that starts no block, or the start of the list.
     */
    private function start(int $place): int
    {
        $start = max($place - 2, 0);
        while ($start > 0 && $place - $start < self::MARGIN && $this->isTextOrBreak($this->list->nodes[$start])) {
            $start--;
        }

        return $start;
    }

    private function isTextOrBreak(Node $node): bool
    {
        return $node->kind === NodeType::Text || $node->isBreak();
    }

    /**
     * Whether the window comes to the same round, or reads back the same, where each round asks at its first child only.
     *
     * @param \MarkupCarve\Carve\Writer\Check\InlineStop|null $stop
     * @param array<int, list<int>> $held The offsets of the window before its rounds.
     * @param int $start
     * @param int $end
     * @param int $next The child up to which the outcome counts.
     */
    private function sameInOrder(?InlineStop $stop, array $held, int $start, int $end, int $next): bool
    {
        $readsBack = $this->readsBack;
        $state = $readsBack || $stop === null ? $this->offsets($start, $end) : $stop->before;
        $this->reset($held, $start, $end);
        $ordered = $this->walk($start, $end, $readsBack ? $end : $next, false);
        if ($this->readsBack !== $readsBack || $stop === null || $ordered === null) {
            return false;
        }
        if (!$readsBack && ($ordered->place !== $stop->place || $this->list->keys($ordered->asked) !== $this->list->keys($stop->asked))) {
            return false;
        }
        $settled = $readsBack ? $this->offsets($start, $end) : $ordered->before;
        foreach ($this->list->texts($start, $next + 1) as $text) {
            $id = spl_object_id($text);
            if (($settled[$id] ?? []) !== ($state[$id] ?? [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Runs rounds on the children from `$start` up to `$end` until one asks first at the child `$reach` or behind it.
     * Returns the last round that asked for escapes alone, or null.
     *
     * @param int $start
     * @param int $end
     * @param int $reach
     * @param bool $ahead Whether a round places what it asks for behind its first child too.
     */
    private function walk(int $start, int $end, int $reach, bool $ahead): ?InlineStop
    {
        $this->asksAhead = false;
        $group = [Node::of(NodeType::Paragraph, array_slice($this->list->nodes, $start, $end - $start))];
        $last = null;
        for ($round = 0; $round < 4 * self::WINDOW && !$this->w->exhausted(); $round++) {
            $asked = $this->asked($group);
            $place = $this->list->firstPlace($asked);
            if (
                $place === null || ($last !== null && $place < $last->place)
                || !$this->list->leavesNoneBefore($this->probe, $place, $start)
            ) {
                break;
            }
            $here = array_values(array_filter($asked, fn (Escape $escape): bool => $this->list->placeOf($escape) === $place));
            $ahead = array_values(array_filter($asked, fn (Escape $escape): bool => $this->list->placeOf($escape) !== $place));
            $last = new InlineStop($place, $here, $this->offsets($start, $end), max($reach, $place + 1));
            if ($place >= $reach) {
                break;
            }
            $this->asksAhead = $this->asksAhead || $ahead !== [];
            $this->probe->roundState()->addEscapes($ahead ? $asked : $here);
        }

        return $last;
    }

    /**
     * The escapes a round on the window asks for; none where it asks for anything else.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function asked(array $group): array
    {
        $this->readsBack = false;
        $probe = $this->probe;
        $nodes = $group[0]->children();
        $source = $probe->spell->inlines($probe, $nodes, $this->list->flags) . "\n";
        $probe->lines = explode("\n", substr($source, 0, -1));
        $chars = $probe->shared->chars;
        $reads = $probe->compare->positionedReads;
        $probe->parsed = Compare::parseChunk($probe, $source);
        $probe->compare->windowReads += $probe->compare->positionedReads - $reads;
        // C2-W-133: the budget counts the parse of a window too.
        $this->w->shared->chars += $probe->shared->chars - $chars;
        $blocks = $probe->parsed->children();
        if (count($blocks) !== 1 || $blocks[0]->kind !== NodeType::Paragraph) {
            return [];
        }
        $this->readsBack = $probe->roundState()->groupEqual($group, $blocks);
        if ($this->readsBack) {
            return [];
        }
        $this->list->reread($blocks[0]->children());
        $check = new Check($probe);
        $check->stageB = true;
        $check->rescueRound = true;
        $check->flags = $this->list->flags;
        $check->source = $source;
        $check->compare()->compareInlines($nodes, $blocks[0]->children(), $this->list->owner);

        $asked = $probe->passes()->requestedEscapes($group, $check);
        foreach ($asked as $escape) {
            // C2-W-088: a reported opener takes every opener of its kind in the leaf block with it, outside the window too.
            if (Check::has($check->constructs, $escape)) {
                return [];
            }
        }

        return $asked;
    }

    /**
     * The offsets the texts from `$start` up to `$end` hold, by text node id.
     *
     * @return array<int, list<int>>
     */
    private function offsets(int $start, int $end): array
    {
        $offsets = [];
        foreach ($this->list->texts($start, $end) as $text) {
            $offsets[spl_object_id($text)] = $this->probe->escapesOf($text);
        }

        return $offsets;
    }

    /**
     * Gives the texts from `$from` up to `$end` the offsets `$held` again.
     *
     * @param array<int, list<int>> $held
     * @param int $from
     * @param int $end
     */
    private function reset(array $held, int $from, int $end): void
    {
        foreach ($this->list->texts($from, $end) as $text) {
            $id = spl_object_id($text);
            $this->probe->escapes[$id] = $held[$id];
        }
    }
}
