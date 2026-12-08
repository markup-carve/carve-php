<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * @internal
 */
trait RepairPlannerRules6
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_TEXT_SOFT_BREAK_HARD_BREAK = [NodeType::Text, NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * The trials that change how their leaf reads. Several trials of one round are tested together: one source without
     * them and one with all of them, each leaf compared on its own, so a round costs two reads and not two per leaf.
     *
     * @param array<array<array{string, int}>> $trials
     *
     * @return array<array<array{string, int}>>
     */
    private function keptTrials(array $trials): array
    {
        $small = array_filter($trials, static fn (array $trial): bool => count($trial) <= 4);
        // When the first parse holds a construct the tree does not, its reported kind runs before C2-W-125 decides
        // whether several trials together are idle. Keep those trials for the next comparison, as carve-js
        // `dropIdleTrials` does; the local leaf comparison cannot prove them needless yet.
        if ($this->needsKindBeforeTrials($trials)) {
            $this->roundRead = null;

            return $trials;
        }
        if (count($small) < 2) {
            // Only the fingerprint of the round's read-back is kept, so it is not held beside the trial reads.
            if ($small !== [] && $this->roundRead !== null) {
                [$escapes, $source, $read] = $this->roundRead;
                $this->roundPrint = [$escapes, $source, $this->writer->compare->print($read)];
                unset($read);
            }
            $this->roundRead = null;
            try {
                return array_values(array_filter($trials, fn (array $trial): bool => $this->keepTrial($trial)));
            } finally {
                $this->roundPrint = null;
            }
        }
        $first = [];
        foreach ($small as $k => $trial) {
            $first[$this->leafOf($trial[0][0])] = $k;
        }
        $left = [];
        foreach ($this->escapes as $owner => $offsets) {
            $k = $first[$this->leafOf($owner)] ?? null;
            foreach ($offsets as $at => $_) {
                if ($k === null || $this->before($owner, $at, $small[$k][0])) {
                    $left[$owner][$at] = true;
                }
            }
        }
        $with = $left;
        foreach ($small as $trial) {
            foreach ($trial as [$path, $offset]) {
                $with[$path][$offset] = true;
            }
        }
        $this->clearStaleRoundRead($left);
        [$count, $prints] = $this->leafPrints($left, $small);
        $read = $count < 0 ? null : $this->readTree($with, true);
        $read = self::matchingRootBlockRead($this->nodeRead, $read, $count);
        if ($read === null) {
            return array_values(array_filter($trials, fn (array $trial): bool => $this->keepTrial($trial)));
        }
        $kept = [];
        foreach ($trials as $k => $trial) {
            $leaf = $this->leafOf($trial[0][0]);
            if (!isset($small[$k]) || $prints[$leaf] !== TreeEquality::fingerprint(self::nodeAt($read, $leaf))) {
                $kept[] = $trial;
            }
        }

        return $kept;
    }

    /**
     * @param array<string, array<int, true>> $escapes
     */
    private function clearStaleRoundRead(array $escapes): void
    {
        if ($this->roundRead !== null && $this->roundRead[0] !== $escapes) {
            $this->roundRead = null;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed>|null $read
     * @param int $count
     *
     * @return array<mixed>|null
     */
    private static function matchingRootBlockRead(NodeRead $nodeRead, ?array $read, int $count): ?array
    {
        return $read !== null && $count === count(self::childrenOf($nodeRead, $read)) ? $read : null;
    }

    /**
     * @param array<array<array{string, int}>> $trials
     */
    private function needsKindBeforeTrials(array $trials): bool
    {
        $count = count($trials);
        if ($count < 2 || $count > self::MAX_RETESTED_TRIALS || $this->roundRead === null) {
            return false;
        }

        return !self::readsNoOtherNode($this->nodeRead, $this->tree, $this->writer->compare->tree($this->roundRead[2]));
    }

    /**
     * Whether every read-back inline construct belongs to the same leaf block, including a caption, and occurs in
     * the same order as a construct of the tree. A different construct gives its kind before the trials of that round
     * are tested.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $expected
     * @param array<mixed> $actual
     */
    private static function readsNoOtherNode(NodeRead $nodeRead, Node|array $expected, array $actual): bool
    {
        $wanted = self::inlineLeaves($nodeRead, $expected);
        $read = self::inlineLeaves($nodeRead, $actual);
        if (count($wanted) !== count($read)) {
            return false;
        }
        foreach ($read as $at => $leaf) {
            $held = self::childrenOf($nodeRead, $wanted[$at]);
            $index = 0;
            foreach (self::childrenOf($nodeRead, $leaf) as $node) {
                if (in_array($nodeRead->kind($node), self::KINDS_TEXT_SOFT_BREAK_HARD_BREAK, true)) {
                    continue;
                }
                while (isset($held[$index]) && !$nodeRead->equal($held[$index], $node)) {
                    $index++;
                }
                if (!isset($held[$index])) {
                    return false;
                }
                $index++;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $root
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|array<mixed>>
     */
    private static function inlineLeaves(NodeRead $nodeRead, Node|array $root): array
    {
        $leaves = [];
        $pending = array_reverse(self::childrenOf($nodeRead, $root));
        while ($pending !== []) {
            $node = array_pop($pending);
            $caption = $nodeRead->node($node, 'caption');
            if ($caption !== null) {
                $pending[] = $caption;
            }
            if (in_array($nodeRead->kind($node), self::INLINE_LEAF_TYPES, true)) {
                $leaves[] = $node;
            } else {
                foreach (array_reverse(self::childrenOf($nodeRead, $node)) as $child) {
                    $pending[] = $child;
                }
            }
        }

        return $leaves;
    }

    /**
     * The block count of the source these escapes write and the fingerprint of each trial's leaf in it; -1 past the
     * budget. Only the fingerprints are kept, so the read is not held beside the next one.
     *
     * @param array<string, array<int, true>> $escapes
     * @param array<array<array{string, int}>> $trials
     *
     * @return array{int, array<string, string>}
     */
    private function leafPrints(array $escapes, array $trials): array
    {
        $parts = $this->roundRead !== null && $this->roundRead[0] === $escapes ? $this->roundParts ?? [] : [];
        $read = $this->readTree($escapes);
        if ($read === null) {
            return [-1, []];
        }
        $prints = [];
        foreach ($trials as $trial) {
            $leaf = $this->leafOf($trial[0][0]);
            $prints[$leaf] = ($leaf !== '' ? $parts[$leaf] ?? null : null) ?? TreeEquality::fingerprint(self::nodeAt($read, $leaf));
        }

        return [count(self::childrenOf($this->nodeRead, $read)), $prints];
    }

    /**
     * Whether the escape at `$at` of `$owner` stands before the escape `$trial` in the order of the texts.
     *
     * @param string $owner
     * @param int $at
     * @param array{string, int} $trial
     *
     * @return bool
     */
    private function before(string $owner, int $at, array $trial): bool
    {
        $order = $this->textOrder[$owner] ?? -1;
        $rank = $this->textOrder[$trial[0]] ?? -1;

        return $order < $rank || ($owner === $trial[0] && $at < $trial[1]);
    }

    /**
     * The tree the source written with these escapes reads back as, or null past the budget.
     *
     * @param array<string, array<int, true>> $escapes
     * @param bool $keep Keep the read for the next round, which takes it where it writes the same source.
     *
     * @return array<mixed>|null
     */
    private function readTree(array $escapes, bool $keep = false): ?array
    {
        // The source of the round's own escapes is the round's candidate, read already; it is charged all the same.
        if ($this->roundRead !== null && $this->roundRead[0] === $escapes) {
            [, $source, $read] = $this->roundRead;
            $this->roundRead = null;

            return $this->charge($source) ? $this->writer->compare->tree($read) : null;
        }
        $source = $this->writer->bareSource($this->tree, $this->layout, $this->options, $escapes);
        if (!$this->charge($source)) {
            return null;
        }
        $read = $this->writer->compare->read($source, $this->options);
        if ($keep) {
            $this->nextRead = [$source, $read];
        }

        return $this->writer->compare->tree($read);
    }

    /**
     * @param array<array{string, int}> $trial
     */
    private function keepTrial(array $trial): bool
    {
        if (count($trial) > 4) {
            return true;
        }
        if (count($trial) > 1) {
            $rank = $this->textOrder[$trial[0][0]] ?? -1;
            $left = [];
            foreach ($this->escapes as $owner => $offsets) {
                $order = $this->textOrder[$owner] ?? -1;
                foreach ($offsets as $at => $_) {
                    if ($order < $rank || ($owner === $trial[0][0] && $at < $trial[0][1])) {
                        $left[$owner][$at] = true;
                    }
                }
            }
            $without = $this->sourceTree($left);
            foreach ($trial as [$path, $offset]) {
                $left[$path][$offset] = true;
            }
            $with = $this->sourceTree($left);

            return $without !== null && $with !== null && $without !== $with;
        }
        foreach ($trial as [$path, $offset]) {
            if ($this->trialChangesTree($path, $offset)) {
                return true;
            }
        }

        return false;
    }

    private function charge(string $source): bool
    {
        if ($this->parent !== null) {
            return $this->parent->charge($source);
        }
        $this->read += strlen($source);

        return $this->read <= $this->limit;
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges?: array<string, array{int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $actual
     * @param bool $sourceBacked
     *
     * @return array<array{string, string}>
     */
    private static function missingSiblings(NodeRead $nodeRead, array $candidate, array $actual, bool $sourceBacked): array
    {
        // Two flat maps, not an array per node: these are held beside the candidate and the read-back.
        $ends = [];
        $parents = [];
        self::actualSpans($nodeRead, $actual, null, $ends, $parents);
        $byPath = [];
        foreach ($candidate['nodes'] as $id => [$packed]) {
            $byPath[$packed] = $id;
        }
        $nodes = $candidate['nodes'];
        $missing = [];
        foreach ($byPath as $packed => $id) {
            [, $type, $start] = $nodes[$id];
            [$index, $parent, $prior] = self::packedNeighbors((string)$packed);
            $priorId = $index > 0 ? $byPath[$prior] ?? null : null;
            if ($priorId !== null) {
                [, $priorType, $priorStart, $priorEnd] = $nodes[$priorId];
                if (($ends[$priorType . ':' . $priorStart] ?? $priorEnd) > $start) {
                    $missing[] = [RepairTrace::unpackPath((string)$packed), RepairTrace::unpackPath($prior)];

                    continue;
                }
            }
            if (
                self::heldAsText($candidate['ranges'] ?? [], $ends, [$type, $start, $prior], $priorId !== null)
                // A parsed source proves its first child can form. A supplied tree may name an unspellable first node;
                // its following text must not create a speculative trial for that node.
                || ($sourceBacked && $index === 0 && !isset($ends[$type . ':' . $start]) && ($ends['text:' . $start] ?? $start) > $start)
            ) {
                $missing[] = [RepairTrace::unpackPath((string)$packed), RepairTrace::unpackPath($prior)];

                continue;
            }
            $key = $type . ':' . $start;
            $parentId = isset($ends[$key]) ? $byPath[$parent] ?? null : null;
            if ($parentId === null) {
                continue;
            }
            [, $parentType, $parentStart] = $nodes[$parentId];
            if ($parents[$key] !== $parentType . ':' . $parentStart) {
                $missing[] = [RepairTrace::unpackPath((string)$packed), RepairTrace::unpackPath($prior)];
            }
        }

        return $missing;
    }

    /**
     * C2-W-091: the node did not form, and the parse holds its markup as text: the text before it reads on into it, or
     * behind a node that formed a text starts where the node would.
     *
     * @param array<string, array{int, int}> $ranges The text ranges of the candidate, by path.
     * @param array<string, int> $ends
     * @param array{string, int, string} $node Its type, its start and the packed path of the sibling before it.
     * @param bool $afterNode Whether the sibling before it is a node of the candidate.
     */
    private static function heldAsText(array $ranges, array $ends, array $node, bool $afterNode): bool
    {
        [$type, $start, $prior] = $node;
        if (isset($ends[$type . ':' . $start])) {
            return false;
        }
        if ($afterNode) {
            return isset($ends['text:' . $start]);
        }
        $priorText = $ranges[RepairTrace::unpackPath($prior)] ?? null;

        return $priorText !== null && ($ends['text:' . $priorText[0]] ?? $priorText[1]) > $start;
    }

    /**
     * The last index of a packed path, and the packed paths before that index (its parent) and of the sibling before.
     *
     * @return array{int, string, string}
     */
    private static function packedNeighbors(string $packed): array
    {
        // `<form>\x01<digits>` is `<path>/children/<digits>`; the parent and prior keep `<form>` as it is.
        $cut = $packed === '' || $packed[0] === "\x02" ? false : strrpos($packed, "\x01");
        if ($cut !== false) {
            $digits = substr($packed, $cut + 1);
            if ($digits !== '' && strspn($digits, '0123456789') === strlen($digits)) {
                $index = (int)$digits;

                return [$index, substr($packed, 0, $cut) . '/children', substr($packed, 0, $cut + 1) . ($index - 1)];
            }
        }
        $path = RepairTrace::unpackPath($packed);
        $cut = strrpos($path, '/');
        $index = (int)($cut === false ? $path : substr($path, $cut + 1));
        $parent = $cut === false ? '' : substr($path, 0, $cut);

        return [$index, RepairTrace::packPath($parent), RepairTrace::packPath($parent . '/' . ($index - 1))];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string|null $parent The `type:start` key of the nearest positioned ancestor.
     * @param array<string, int> $ends The end of each positioned node, by its `type:start` key.
     * @param array<string, string|null> $parents
     */
    private static function actualSpans(NodeRead $nodeRead, Node|array $node, ?string $parent, array &$ends, array &$parents): void
    {
        $pos = $nodeRead->offsets($node);
        $type = Kinds::name($node);
        if ($pos !== null) {
            $key = $type . ':' . $pos[0];
            $ends[$key] = $pos[1];
            $parents[$key] = $parent;
            $parent = $key;
        }
        foreach ($nodeRead->childList($node) as $child) {
            self::actualSpans($nodeRead, $child, $parent, $ends, $parents);
        }
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param array<mixed> $actual
     * @param string $prior
     * @param string $path
     * @param int $step
     * @param array{array<string, array{int, int}>, array<int, int>}|null $across The round's `acrossIndex()`, built on first use.
     *
     * @return array<array{string, int}>|null
     */
    private function trial(array $candidate, array $actual, string $path, string $prior, int &$step, ?array &$across = null): ?array
    {
        $node = self::nodeAt($this->tree, $path);
        if ($node === null) {
            return null;
        }
        $parts = explode('/', $path);
        $index = (int)array_pop($parts);
        $parent = implode('/', $parts);
        while ($step < 14) {
            $case = $step++;
            if ($case === 1 && $this->nodeRead->is($node, NodeType::InlineFootnote)) {
                $last = self::lastText($this->nodeRead, self::nodeAt($this->tree, $prior), $prior);
                $openers = self::priorNoteOpeners($last, $this->escapes);
                if ($openers !== []) {
                    return [...$openers, ...self::loneNoteBrackets($this->nodeRead, $node, $path, $this->escapes)];
                }
            }
            if ($case === 3 || $case === 4) {
                $probed = $case === 3
                    ? $this->contentConstruct($path, $node)
                    : self::acrossCloser($this->nodeRead, $candidate, $actual, $across, $path, $this->escapes);
                if ($probed !== []) {
                    return $probed;
                }

                continue;
            }
            $chosen = match ($case) {
                0, 11 => self::endEscape(self::lastText($this->nodeRead, self::nodeAt($this->tree, $prior), $prior), $this->escapes),
                5, 12 => self::endEscape(self::lastText($this->nodeRead, $node, $path), $this->escapes),
                7 => self::after($this->nodeRead, $this->tree, $parent . '/' . ($index + 1), $this->escapes),
                13 => self::firstMark($this->nodeRead, $node, $path, self::closer($this->nodeRead, $node), $this->escapes),
                default => null,
            };
            if ($chosen !== null) {
                return [$chosen];
            }
        }

        return null;
    }

    /**
     * A missing inline footnote can be swallowed by text `^[` openers before it. Escaping those brackets leaves the
     * footnote's own opener in place; the trial is retained only when its read-back changes the tree.
     *
     * @param array{string, string}|null $last
     * @param array<string, array<int, true>> $escapes
     *
     * @return array<array{string, int}>
     */
    private static function priorNoteOpeners(?array $last, array $escapes): array
    {
        if ($last === null) {
            return [];
        }
        [$path, $value] = $last;
        $openers = [];
        for ($at = strpos($value, '^['); $at !== false; $at = strpos($value, '^[', $at + 2)) {
            if (!isset($escapes[$path][$at + 1])) {
                $openers[] = [$path, $at + 1];
            }
        }

        return $openers;
    }

    /**
     * Brackets left open by the text of a note need the case-five escape before a trial can show whether an earlier
     * text note opener was swallowing this note. Bracketed child nodes have their own independent pair stack.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $path
     * @param array<string, array<int, true>> $escapes
     *
     * @return array<array{string, int}>
     */
    private static function loneNoteBrackets(NodeRead $nodeRead, Node|array $node, string $path, array $escapes): array
    {
        $open = [];
        self::noteBracketWalk($nodeRead, self::childrenOf($nodeRead, $node), $path . '/children', $open);

        return array_values(array_filter($open, static fn (array $entry): bool => !isset($escapes[$entry[0]][$entry[1]])));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $children
     * @param string $path
     * @param array<array{string, int}> $open
     */
    private static function noteBracketWalk(NodeRead $nodeRead, array $children, string $path, array &$open): void
    {
        foreach ($children as $index => $child) {
            if (!$child instanceof Node && !is_array($child)) {
                continue;
            }
            $atPath = $path . '/' . $index;
            $value = $nodeRead->is($child, NodeType::Text) ? $nodeRead->string($child, 'value') : null;
            if ($value !== null) {
                for ($at = 0, $length = strlen($value); $at < $length; $at++) {
                    if ($value[$at] === '[') {
                        $open[] = [$atPath, $at];
                    } elseif ($value[$at] === ']' && $open !== []) {
                        array_pop($open);
                    }
                }
            } elseif (
                !$nodeRead->is($child, NodeType::Image)
                && !in_array($nodeRead->kind($child), self::BRACKETED, true)
                && $nodeRead->children($child) !== null
            ) {
                self::noteBracketWalk($nodeRead, $nodeRead->children($child), $atPath . '/children', $open);
            }
        }
    }
}
