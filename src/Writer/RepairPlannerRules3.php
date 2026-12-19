<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @internal
 */
trait RepairPlannerRules3
{
    /**
     * C2-I-118: past the depth cap each round frees one entry, so two rounds that each escape the same character at
     * the same offset of successive sibling texts would go on one sibling per round. The run is placed at once and cut
     * to the shortest prefix that reads back, the escapes the rounds would have placed (carve-js `trimCappedRuns`).
     *
     * @param array<string, array<int, true>> $before The escapes of the round.
     * @param array{string, int, int}|null $run The single escape of the round before: parent, index and offset.
     *
     * @return array{string, int, int}|null
     */
    private function followedRun(array $before, ?array $run): ?array
    {
        $added = null;
        foreach ($this->escapes as $path => $offsets) {
            foreach ($offsets as $offset => $_) {
                if (!isset($before[$path][$offset])) {
                    if ($added !== null) {
                        return null;
                    }
                    $added = [$path, $offset];
                }
            }
        }
        if ($added === null) {
            return null;
        }
        $cut = strrpos($added[0], '/');
        $index = substr($added[0], $cut + 1);
        if ($cut === false || !ctype_digit($index)) {
            return null;
        }
        $here = [substr($added[0], 0, $cut), (int)$index, $added[1]];
        if ($run === null || $run[0] !== $here[0] || $run[2] !== $here[2] || $run[1] >= $here[1]) {
            return $here;
        }
        $siblings = $this->listAt($here[0]);
        $value = self::leafValue($this->nodeRead, $this->tree, $added[0]);
        if (!is_array($siblings) || $value === null || !isset($value[$here[2]])) {
            return $here;
        }
        $char = $value[$here[2]];
        $placed = [];
        foreach ($siblings as $at => $sibling) {
            $path = $here[0] . '/' . $at;
            if (
                is_int($at) && $at > $here[1] && $sibling instanceof Node
                && $this->nodeRead->is($sibling, NodeType::Text)
                && ($this->nodeRead->string($sibling, 'value')[$here[2]] ?? '') === $char
                && !isset($this->escapes[$path][$here[2]])
            ) {
                $placed[] = $path;
            }
        }
        $this->escapeRun($placed, $here[2]);

        return null;
    }

    /**
     * @param array<string> $placed
     * @param int $offset
     */
    private function escapeRun(array $placed, int $offset): void
    {
        $readsBack = function (int $keep) use ($placed, $offset): ?bool {
            $escapes = $this->escapes;
            foreach (array_slice($placed, 0, $keep) as $path) {
                $escapes[$path][$offset] = true;
            }
            $source = $this->writer->bareSource($this->tree, $this->layout, $this->options, $escapes);

            if (!$this->charge($source)) {
                return null;
            }

            return $this->writer->compare->print($this->writer->compare->read($source, $this->options)) === $this->treePrint;
        };
        $low = 0;
        $high = count($placed);
        if ($high === 0) {
            return;
        }
        $full = $readsBack($high);
        if ($full === false) {
            foreach ($placed as $path) {
                $this->addEscape($path, $offset);
            }

            return;
        }
        if ($full === null) {
            return;
        }
        // The rounds stop a few escapes short of the end of the run at most, so the search starts there and widens.
        for ($step = 1; $low < $high; $step *= 2) {
            $keep = max($low, $high - $step);
            $read = $readsBack($keep);
            if ($read === null) {
                return;
            }
            if (!$read) {
                $low = $keep + 1;

                break;
            }
            $high = $keep;
        }
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            $read = $readsBack($middle);
            if ($read === null) {
                return;
            }
            if ($read) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }
        foreach (array_slice($placed, 0, $high) as $path) {
            $this->addEscape($path, $offset);
        }
    }

    /**
     * C2-W-088, C2-W-125 case five: the first round reads the brackets of link text bare, so a bare closer reports the
     * kinds of what it lets form (carve-js `compareWithLinkFallback`). Where the round reports no construct, it is
     * written again with every lone link bracket escaped: the source and escapes to compare instead. Where it reports
     * one and asks nothing inside a link, the round stands and those brackets take their backslash from the next round
     * on (true); where it asks a repair inside a link, the round is written with the fallback too. Null where the tree
     * has no lone link bracket left bare.
     *
     * @param array<string, array<int, true>> $escapes
     * @param array{
     *     array{
     *         source: string,
     *         text: array<int, int>,
     *         paths: array<int, string>,
     *         nodes: array<int, array{string, string, int, int}>,
     *         ranges: array<string, array{int, int}>
     *     },
     *     array{
     *         equal: bool,
     *         openers: array<string, array<int, true>>,
     *         moved: array<int, array{string, string, int, int, int}>,
     *         read: \MarkupCarve\Carve\Ast\Node\Document
     *     }
     * } $compared
     *
     * @return array{string, array<string, array<int, true>>}|true|null
     */
    private function linkFallback(array $escapes, array $compared): array|bool|null
    {
        [$positions, $links] = (new LinkFallback($this->nodeRead))->positions($this->tree);
        $placed = [];
        foreach ($positions as $path => $offsets) {
            $offsets = array_diff_key($offsets, $this->escapes[$path] ?? []);
            if ($offsets !== []) {
                $placed[$path] = $offsets;
            }
        }
        if ($placed === []) {
            return null;
        }
        [$candidate, $comparison] = $compared;
        unset($compared);
        $reports = $comparison['openers'];
        $oneGroup = $this->oneLinkGroup($links);
        if ($reports !== []) {
            if ($oneGroup && $this->gluedCloser($placed)) {
                return null;
            }
            // A reported construct keeps its kind round when it asks for no repair inside a link. A repair inside
            // the link takes the link-text fallback and compares that spelling again (C2-W-125 case five).
            $behind = $oneGroup && $this->reportsBehindUnformedLink($candidate, $comparison);
            $breaks = $this->breaksLink($candidate, $comparison, $links);
            if ($breaks && !$oneGroup) {
                return null;
            }
            if (!$breaks || $behind) {
                $state = get_object_vars($this);
                $this->appliedRound($escapes, $candidate, $comparison);
                $repair = $this->linkRepairRequested();
                if (!$repair && !($oneGroup && $this->bareTextOpener($placed))) {
                    $this->addAsked($placed);
                    $this->notePlaced($placed);

                    return true;
                }
                foreach ($state as $name => $value) {
                    $this->{$name} = $value;
                }
                if ($oneGroup && !$repair) {
                    return null;
                }
            }
        }
        $this->addAsked($placed);
        $this->notePlaced($placed);

        return [$this->writer->bareSource($this->tree, $this->layout, $this->options, $this->escapes), $this->escapes];
    }

    /**
     * @param array<mixed> $links
     */
    private function oneLinkGroup(array $links): bool
    {
        $children = self::childrenOf($this->nodeRead, $this->tree);
        $first = $children[0] ?? null;

        return count($children) === 1 && (($this->nodeRead->is($first, NodeType::Paragraph)) || count($links) === 1);
    }

    /**
     * @param array<string, array<int, true>> $placed
     */
    private function notePlaced(array $placed): void
    {
        foreach ($placed as $path => $offsets) {
            $this->linkPlaced[$path] = ($this->linkPlaced[$path] ?? []) + $offsets;
        }
    }

    /**
     * Whether a leaf block that holds a lone link bracket still holds a bare text `[` outside every link after the
     * round: the link backslashes change which `]` it can pair with, so the rounds decide it one round at a time.
     *
     * @param array<string, array<int, true>> $placed
     */
    private function bareTextOpener(array $placed): bool
    {
        $inLink = $this->linkTexts();
        $leafOf = [];
        foreach ($this->leafTexts() as $leaf => $texts) {
            foreach ($texts as $text) {
                $leafOf[$text] = $leaf;
            }
        }
        $leaves = [];
        foreach ($placed as $path => $_) {
            $leaves[$leafOf[$path] ?? $this->leafOf($path)] = true;
        }
        $texts = $this->leafTexts();
        foreach ($leaves as $leaf => $_) {
            foreach ($texts[$leaf] ?? [] as $text) {
                if (isset($inLink[$text])) {
                    continue;
                }
                $value = self::leafValue($this->nodeRead, $this->tree, $text) ?? '';
                for ($at = strpos($value, Atom::OPEN); $at !== false; $at = strpos($value, Atom::OPEN, $at + 1)) {
                    if (!isset($this->escapes[$text][$at])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether the round reports an opener in or behind the first link of the tree that its parse did not form.
     *
     * @param array{nodes: array<int, array{string, string, int, int}>} $candidate
     * @param array{openers: array<string, array<int, true>>, read: \MarkupCarve\Carve\Ast\Node\Document} $comparison
     */
    private function reportsBehindUnformedLink(array $candidate, array $comparison): bool
    {
        [$starts] = $this->bracketedSpans($comparison['read']);
        $link = null;
        $at = PHP_INT_MAX;
        foreach ($candidate['nodes'] as [$packed, $type, $start, $end]) {
            if ($type === 'link' && $start < $at && !isset($starts[$start]['link ' . $end])) {
                $at = $start;
                $link = RepairTrace::unpackPath($packed) . '/';
            }
        }
        if ($link === null) {
            return false;
        }
        $first = PHP_INT_MAX;
        foreach ($this->textOrder as $text => $order) {
            if ($order < $first && str_starts_with($text, $link)) {
                $first = $order;
            }
        }
        foreach ($comparison['openers'] as $path => $_) {
            if (($this->textOrder[$path] ?? -1) >= $first) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a lone `]` of link text stands right before `[`, `{` or `(`, where read bare it opens another construct.
     *
     * @param array<string, array<int, true>> $placed
     */
    private function gluedCloser(array $placed): bool
    {
        foreach ($placed as $path => $offsets) {
            $value = self::leafValue($this->nodeRead, $this->tree, $path) ?? '';
            foreach ($offsets as $at => $_) {
                if ($value[$at] === Atom::CLOSE && str_contains('[{(', $value[$at + 1] ?? 'x')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the bare round broke a link with a lone bracket where carve-js, which compares in source order, reports
     * a repair inside it: another node opens at the link's own opener (`[g]{h}](x)` reads a span), or a link before
     * the first reported opener ends at no link of the read-back. A link whose closer the reported construct took
     * still ends there.
     *
     * @param array{nodes: array<int, array{string, string, int, int}>} $candidate
     * @param array{openers: array<string, array<int, true>>, read: \MarkupCarve\Carve\Ast\Node\Document} $comparison
     * @param array<string, array<string, true>> $links The text paths with a lone bracket, by link path.
     */
    private function breaksLink(array $candidate, array $comparison, array $links): bool
    {
        $first = PHP_INT_MAX;
        foreach ($comparison['openers'] as $path => $_) {
            $first = min($first, $this->textOrder[$path] ?? PHP_INT_MAX);
        }
        [$starts, $ends] = $this->bracketedSpans($comparison['read']);
        foreach ($candidate['nodes'] as [$packed, $type, $start, $end]) {
            if ($type !== 'link') {
                continue;
            }
            $texts = $links[RepairTrace::unpackPath($packed)] ?? null;
            if ($texts === null) {
                continue;
            }
            if (isset($starts[$start]) && !isset($starts[$start]['link ' . $end])) {
                return true;
            }
            if (isset($ends[$end])) {
                continue;
            }
            foreach ($texts as $text => $_) {
                if (($this->textOrder[$text] ?? PHP_INT_MAX) < $first) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The list of nodes at `$path` in the tree, null where none stands there.
     *
     * @return array<mixed>|null
     */
    private function listAt(string $path): ?array
    {
        $value = $this->tree;
        foreach (explode('/', trim($path, '/')) as $part) {
            $value = $this->nodeRead->step($value, $part);
            if ($value === null) {
                return null;
            }
        }

        return is_array($value) ? $value : null;
    }

    /**
     * The bracketed nodes of a read-back by start offset, keyed `type end`, and the end offsets of its links.
     *
     * @return array{array<int, array<string, true>>, array<int, true>}
     */
    private function bracketedSpans(Node $read): array
    {
        $starts = [];
        $ends = [];
        $pending = [$read];
        while ($pending !== []) {
            $node = array_pop($pending);
            $type = $this->nodeRead->kind($node);
            if ($type instanceof NodeType && in_array($type, self::BRACKETED, true)) {
                [$start, $end] = $this->nodeRead->offsets($node) ?? [-1, -1];
                $starts[$start][$type->value . ' ' . $end] = true;
                if ($type === NodeType::Link) {
                    $ends[$end] = true;
                }
            }
            foreach (self::childrenOf($this->nodeRead, $node) as $child) {
                $pending[] = $child;
            }
        }

        return [$starts, $ends];
    }

    /**
     * Whether the round's comparison asks for a backslash in a link or below one (carve-js `linkRepairRequested`):
     * the kind and partner escapes the round adds after it do not count.
     */
    private function linkRepairRequested(): bool
    {
        $inLink = $this->linkTexts();
        foreach ($this->compareAsks as $path => $_) {
            if (isset($inLink[$path])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text paths in a link or below one.
     *
     * @return array<string, true>
     */
    private function linkTexts(): array
    {
        if ($this->linkTexts === null) {
            $this->linkTexts = [];
            $pending = [['', $this->tree, false]];
            while ($pending !== []) {
                [$path, $node, $inside] = array_pop($pending);
                $inside = $inside || $this->nodeRead->is($node, NodeType::Link);
                if ($inside && $this->nodeRead->is($node, NodeType::Text)) {
                    $this->linkTexts[$path] = true;
                }
                foreach (self::childrenOf($this->nodeRead, $node) as $index => $child) {
                    $pending[] = [$path . '/children/' . $index, $child, $inside];
                }
            }
        }

        return $this->linkTexts;
    }

    /**
     * The candidate of a bare source and its comparison, or null where the source reads back as the tree: only a round
     * that goes on needs the positions of the marked write.
     *
     * @param string $source
     * @param array<string, array<int, true>> $escapes The escapes the source was written with.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return array{
     *     array{
     *         source: string,
     *         text: array<int, int>,
     *         paths: array<int, string>,
     *         nodes: array<int, array{string, string, int, int}>,
     *         ranges: array<string, array{int, int}>
     *     },
     *     array{
     *         equal: bool,
     *         openers: array<string, array<int, true>>,
     *         moved: array<int, array{string, string, int, int, int}>,
     *         read: \MarkupCarve\Carve\Ast\Node\Document
     *     }
     * }|null
     */
    private function compared(string $source, array $escapes, ?Layout $layout): ?array
    {
        $read = $this->readOf($source);
        $this->singleParagraph = count($read->children) === 1 && $read->children[0] instanceof Paragraph;
        [$print, $parts] = $this->writer->compare->parts($read);
        if ($print === $this->treePrint) {
            return null;
        }
        $this->readParts = $parts;
        $candidate = $this->writer->markedCandidate($this->tree, $layout, $this->options, $escapes, $source);

        return [$candidate, $this->writer->compare->compare($candidate, $read, $this->tree, $this->treePrint, false)];
    }

    /**
     * The read-back of a source: the one a trial of the last round read, where it wrote this same source.
     */
    private function readOf(string $source): Document
    {
        $next = $this->nextRead;
        $this->nextRead = null;
        if ($next !== null && $next[0] === $source) {
            return $next[1];
        }
        unset($next);

        return $this->writer->compare->read($source, $this->options);
    }

    /**
     * `applyRound()` with the round's read-back at hand for its trials.
     *
     * @param-out array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>
     * } $comparison
     *
     * @param array<string, array<int, true>> $escapes The escapes the candidate was written with.
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>,
     *     read: \MarkupCarve\Carve\Ast\Node\Document
     * } $comparison
     */
    private function appliedRound(array $escapes, array &$candidate, array &$comparison): bool
    {
        $this->roundSource = [$escapes, $candidate['source']];
        try {
            return $this->applyRound($candidate, $comparison);
        } finally {
            $this->roundSource = null;
        }
    }

    /**
     * A comparison that stopped inside an inline list has not reached later siblings of that list. A reported-opener
     * pass takes only the repairs reached by the comparison, as carve-js `compareList` does.
     *
     * @param string $path
     * @param array<array{string, int}> $stops
     */
    private static function behindStop(string $path, array $stops): bool
    {
        foreach ($stops as [$prefix, $stop]) {
            if (!str_starts_with($path, $prefix)) {
                continue;
            }
            $rest = substr($path, strlen($prefix));
            $cut = strpos($rest, '/');
            $index = $cut === false ? $rest : substr($rest, 0, $cut);
            if (ctype_digit($index) && (int)$index > $stop) {
                return true;
            }
        }

        return false;
    }

    /**
     * A stop on a missing node is the comparison's loss boundary. A stop elsewhere can still be crossed by a later
     * respelling of that node, so it must not suppress the reports beyond it.
     *
     * @param array<array{string, string}> $missing
     * @param array<array{string, int}> $stops
     *
     * @return array<array{string, int}>
     */
    private static function stopsOnMissing(array $missing, array $stops): array
    {
        $matched = [];
        foreach ($stops as [$prefix, $index]) {
            foreach ($missing as [$path]) {
                if ($path === $prefix . $index) {
                    $matched[] = [$prefix, $index];

                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * @param array<string, array<int, true>> $openers
     * @param array<array{string, string}> $missing
     * @param array<array{string, int}> $stops
     *
     * @return array<string, array<int, true>>
     */
    private function reachedOpeners(array $openers, array $missing, array $stops): array
    {
        $missingStops = self::stopsOnMissing($missing, $stops);
        if ($this->kindRounds || $this->parent !== null || $missingStops === []) {
            return $openers;
        }

        return array_filter(
            $openers,
            static fn (string $path): bool => !self::behindStop($path, $missingStops),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The characters the rounds have read so far, the measure of C2-W-133.
     */
    public function charactersRead(): int
    {
        return $this->read;
    }
}
