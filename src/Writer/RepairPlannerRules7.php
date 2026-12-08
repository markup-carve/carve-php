<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait RepairPlannerRules7
{
    /**
     * C2-W-088: the content of the node at `path`, written and parsed on its own, holds a construct that the tree does
     * not, as a closer of an inner node that reads early. The escapes its own rounds ask for are this trial. A content
     * that opens a block is read again behind a word, then with its line breaks as spaces (carve-js
     * `escapeContentConstruct`).
     *
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return array<array{string, int}>
     */
    private function contentConstruct(string $path, Node|array $node): array
    {
        $children = array_values($this->nodeRead->childList($node));
        $type = $this->nodeRead->kind($node);
        if ($children === [] || $type === null || !in_array($type->value, self::INLINE_CONTAINERS, true)) {
            return [];
        }
        $word = $this->nodeRead->text('x');
        $flat = [];
        $kept = [];
        foreach ($children as $index => $child) {
            $break = $this->nodeRead->is($child, NodeType::SoftBreak);
            $flat[] = $break ? $this->nodeRead->text(' ') : $child;
            if (!$break) {
                $kept[$index] = true;
            }
        }
        $all = array_fill_keys(array_keys($children), true);
        $first = $this->nodeRead->kind($children[0]);
        $variants = [[[$word, ...$children], 1, $all], [[$word, ...$flat], 1, $kept]];
        if ($first !== NodeType::SoftBreak && $first !== NodeType::HardBreak) {
            array_unshift($variants, [$children, 0, $all]);
        }
        foreach ($variants as [$inlines, $shift, $mapped]) {
            $found = $this->probeContent($path, $inlines, $shift, $mapped);
            if ($found !== null) {
                return $found;
            }
        }

        return [];
    }

    /**
     * One variant of a content probe: null where its first parse is no single paragraph, which tells nothing.
     *
     * @param string $path
     * @param array<mixed> $inlines
     * @param int $shift
     * @param array<int, true> $mapped The children of `path` that stand in the probe as themselves.
     *
     * @return array<array{string, int}>|null
     */
    private function probeContent(string $path, array $inlines, int $shift, array $mapped): ?array
    {
        $prefix = $path . '/children/';
        $inside = '/children/0/children/';
        $probe = new self(
            $this->nodeRead->document([$this->nodeRead->paragraph($inlines)]),
            null,
            $this->options,
        );
        $probe->parent = $this;
        $probe->kindRounds = false;
        $type = $this->nodeRead->kind(self::nodeAt($this->tree, $path));
        $probe->probed = $type instanceof NodeType ? $type->value : null;
        $probe->escapes = self::moveEscapes($this->escapes, $prefix, $inside, $shift, $mapped);
        if (!$probe->rememberedRounds($inlines)) {
            return null;
        }
        $found = [];
        foreach (self::moveEscapes($probe->escapes, $inside, $prefix, -$shift, $mapped, true) as $original => $offsets) {
            foreach ($offsets as $at => $_) {
                if (!isset($this->escapes[$original][$at])) {
                    $found[] = [$original, $at];
                }
            }
        }

        return $found;
    }

    /**
     * `probeRounds()`, run once per probe of the same content, escapes and write state: a leaf takes the same probe in
     * several rounds.
     *
     * @param array<mixed> $inlines
     */
    private function rememberedRounds(array $inlines): bool
    {
        $flag = $this->writer->repairFlag();
        if ($flag === null) {
            return $this->probeRounds();
        }
        $root = $this->root();
        $read = $root->read;
        $inputs = [$inlines, $this->escapes, $this->probed, $this->options, $flag];
        [[$single, $escapes, $after], $charged] = $this->writer->plan->probe(
            $inputs,
            $root->limit - $read,
            function () use ($root, $read): array {
                $single = $this->probeRounds();

                return [[$single, $this->escapes, $this->writer->repairFlag() ?? false], $root->read - $read];
            },
        );
        $root->read = $read + $charged;
        $this->escapes = $escapes;
        $this->writer->restoreRepairFlag($after);

        return $single;
    }

    /**
     * The rounds of a content probe; false where its first parse is no single paragraph.
     */
    private function probeRounds(): bool
    {
        $root = $this->root();
        $seen = [];
        $states = [];
        $reads = [];
        for ($round = 0; $round < self::MAX_PROBE_ROUNDS; $round++) {
            if ($seen !== null) {
                $state = $this->probeState();
                $key = hash('xxh3', serialize($state));
                $from = $seen[$key] ?? null;
                if ($from !== null && $states[$from] !== $state) {
                    $from = null;
                }
                if ($from === null) {
                    $seen[$key] = $round;
                    $states[$round] = $state;
                    $reads[$round] = $root->read;
                } else {
                    // A round starts from the state of an earlier one, so the rounds left repeat that cycle: the state
                    // and the characters they would read are known without reading them (C2-W-133).
                    $period = $round - $from;
                    $left = self::MAX_PROBE_ROUNDS - $round;
                    $rest = $left % $period;
                    $charged = intdiv($left, $period) * ($root->read - $reads[$from]) + $reads[$from + $rest] - $reads[$from];
                    if ($root->read + $charged <= $root->limit) {
                        $root->read += $charged;
                        $this->restoreProbeState($states[$from + $rest]);

                        return true;
                    }
                    // Past the budget the rounds run, so the charge that fails stops them where it would.
                    $seen = null;
                    $states = [];
                }
            }
            $escapes = $this->escapes;
            $source = $this->writer->bareSource($this->tree, null, $this->options, $escapes);
            if (!$this->charge($source)) {
                return true;
            }
            $compared = $this->compared($source, $escapes, null);
            if ($round === 0 && !$this->singleParagraph) {
                return false;
            }
            if ($compared === null) {
                return true;
            }
            [$candidate, $comparison] = $compared;
            unset($compared);
            if (!$this->appliedRound($escapes, $candidate, $comparison)) {
                return true;
            }
        }

        return true;
    }

    private function root(): self
    {
        return $this->parent === null ? $this : $this->parent->root();
    }

    /**
     * Everything a probe round reads that an earlier round may have changed.
     *
     * @return array{
     *     escapes: array<string, array<int, true>>,
     *     attempts: array<string, int>,
     *     trialEscapes: array<string, array<int, true>>,
     *     kindsDone: array<string, array<string, true>>,
     *     compareAsks: array<string, array<int, true>>,
     *     notesDone: array<string, array<int, true>>,
     *     nextRead: array{string, \MarkupCarve\Carve\Ast\Generated\Document}|null,
     *     roundPrint: array{array<string, array<int, true>>, string, string}|null
     * }
     */
    private function probeState(): array
    {
        return [
            'escapes' => $this->escapes,
            'attempts' => $this->attempts,
            'trialEscapes' => $this->trialEscapes,
            'kindsDone' => $this->kindsDone,
            'compareAsks' => $this->compareAsks,
            'notesDone' => $this->notesDone,
            'nextRead' => $this->nextRead,
            'roundPrint' => $this->roundPrint,
        ];
    }

    /**
     * @param array{
     *     escapes: array<string, array<int, true>>,
     *     attempts: array<string, int>,
     *     trialEscapes: array<string, array<int, true>>,
     *     kindsDone: array<string, array<string, true>>,
     *     compareAsks: array<string, array<int, true>>,
     *     notesDone: array<string, array<int, true>>,
     *     nextRead: array{string, \MarkupCarve\Carve\Ast\Generated\Document}|null,
     *     roundPrint: array{array<string, array<int, true>>, string, string}|null
     * } $state
     */
    private function restoreProbeState(array $state): void
    {
        $this->escapes = $state['escapes'];
        $this->attempts = $state['attempts'];
        $this->trialEscapes = $state['trialEscapes'];
        $this->kindsDone = $state['kindsDone'];
        $this->compareAsks = $state['compareAsks'];
        $this->notesDone = $state['notesDone'];
        $this->nextRead = $state['nextRead'];
        $this->roundPrint = $state['roundPrint'];
    }

    /**
     * The escapes below `from` moved below `to`, each child index shifted by `shift`. Only the children in `mapped`
     * (by their index below the content of the probed node) move.
     *
     * @param array<string, array<int, true>> $escapes
     * @param string $from
     * @param string $to
     * @param int $shift
     * @param array<int, true> $mapped
     * @param bool $back
     *
     * @return array<string, array<int, true>>
     */
    private static function moveEscapes(
        array $escapes,
        string $from,
        string $to,
        int $shift,
        array $mapped,
        bool $back = false,
    ): array {
        $moved = [];
        foreach ($escapes as $owner => $offsets) {
            if (!str_starts_with($owner, $from)) {
                continue;
            }
            $rest = substr($owner, strlen($from));
            $cut = strpos($rest, '/');
            $index = (int)($cut === false ? $rest : substr($rest, 0, $cut));
            if (isset($mapped[$back ? $index + $shift : $index])) {
                $moved[$to . ($index + $shift) . ($cut === false ? '' : substr($rest, $cut))] = $offsets;
            }
        }

        return $moved;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $tree
     * @param string $path
     */
    public static function leafValue(NodeRead $nodeRead, \MarkupCarve\Carve\Ast\Node|array $tree, string $path): ?string
    {
        $node = self::nodeAt($tree, $path);

        return $nodeRead->string($node, 'value');
    }

    /**
     * @param array<mixed> $tree
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<mixed>|null
     */
    private static function nodeAt(\MarkupCarve\Carve\Ast\Node|array $tree, string $path): \MarkupCarve\Carve\Ast\Node|array|null
    {
        $node = $tree;
        $read = new NodeRead();
        foreach (explode('/', trim($path, '/')) as $part) {
            $next = $read->step($node, $part);
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        return $node;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed>|null $node
     * @param string $path
     *
     * @return array{string, string}|null
     */
    private static function lastText(NodeRead $nodeRead, \MarkupCarve\Carve\Ast\Node|array|null $node, string $path): ?array
    {
        if ($node === null) {
            return null;
        }
        if ($nodeRead->is($node, NodeType::Text)) {
            return [$path, $nodeRead->value($node)];
        }
        foreach (array_reverse($nodeRead->childList($node), true) as $index => $child) {
            $last = self::lastText($nodeRead, $child, $path . '/children/' . $index);
            if ($last !== null) {
                return $last;
            }
        }

        return null;
    }

    /**
     * @param array{string, string}|null $last
     * @param array<string, array<int, true>> $escapes
     *
     * @return array{string, int}|null
     */
    private static function endEscape(?array $last, array $escapes): ?array
    {
        if ($last === null) {
            return null;
        }
        [$path, $value] = $last;
        $length = strlen($value);
        if ($length > 0 && str_contains('\\!^$`', $value[$length - 1]) && !isset($escapes[$path][$length - 1])) {
            return [$path, $length - 1];
        }
        $brace = strrpos($value, '{');

        return $brace !== false && !isset($escapes[$path][$brace]) ? [$path, $brace] : null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $tree
     * @param string $path
     * @param array<string, array<int, true>> $escapes
     *
     * @return array{string, int}|null
     */
    private static function after(NodeRead $nodeRead, \MarkupCarve\Carve\Ast\Node|array $tree, string $path, array $escapes): ?array
    {
        $node = self::nodeAt($tree, $path);
        $value = $nodeRead->string($node, 'value');

        return $nodeRead->is($node, NodeType::Text) && is_string($value) && $value !== ''
            && Text::isPunct($value[0]) && !isset($escapes[$path][0]) ? [$path, 0] : null;
    }

    /**
     * C2-W-125, case nine: where the braced spelling reads as an attribute block, its key takes the backslash rather
     * than a trial in the same text, unless that trial escapes the node's closing mark in its content (carve-js
     * `escapeInContent`, an earlier step). A round with another repair asks the key only after it.
     *
     * @param array<array<array{string, int}>> $trials
     * @param array<string, array<int, true>> $keys
     *
     * @return array<array<array{string, int}>>
     */
    private function keyTrials(array $trials, array $keys): array
    {
        if ($keys === []) {
            return $trials;
        }

        return array_values(array_filter($trials, fn (array $trial): bool => !$this->yieldsToKey($trial, $keys)));
    }

    /**
     * Whether a trial gives way to the case-nine key of its text: it escapes a character of that text other than the
     * closing mark of the node the text opens.
     *
     * @param array<int, array{string, int}> $trial
     * @param array<string, array<int, true>> $keys
     */
    private function yieldsToKey(array $trial, array $keys): bool
    {
        foreach ($trial as [$path, $offset]) {
            if (!isset($keys[$path])) {
                continue;
            }
            $owner = self::nodeAt($this->tree, substr($path, 0, (int)strrpos($path, '/children/')));
            $value = self::leafValue($this->nodeRead, $this->tree, $path) ?? '';
            if ($owner !== null && ($value[$offset] ?? '') !== self::closer($this->nodeRead, $owner)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     */
    private static function closer(NodeRead $nodeRead, Node|array $node): string
    {
        return match ($nodeRead->kind($node)) {
            NodeType::Superscript => '^', NodeType::Subscript => ',', NodeType::Emphasis => '/', NodeType::Strong => '*',
            NodeType::Underline => '_', NodeType::Strike => '~', NodeType::Highlight => '=', NodeType::Insert => '+',
            NodeType::Delete => '-',
            NodeType::Link, NodeType::Span, NodeType::InlineFootnote, NodeType::InlineExtension => ']',
            default => '',
        };
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $mark
     * @param string $path
     * @param array<string, array<int, true>> $escapes
     *
     * @return array{string, int}|null
     */
    private static function firstMark(NodeRead $nodeRead, Node|array $node, string $path, string $mark, array $escapes): ?array
    {
        if ($mark === '') {
            return null;
        }
        if ($nodeRead->is($node, NodeType::Text)) {
            $value = $nodeRead->value($node);
            for ($at = 0, $length = strlen($value); $at < $length; $at++) {
                if ($value[$at] === $mark && !isset($escapes[$path][$at])) {
                    return [$path, $at];
                }
            }

            return null;
        }
        foreach ($nodeRead->childList($node) as $index => $child) {
            $found = self::firstMark($nodeRead, $child, $path . '/children/' . $index, $mark, $escapes);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $actual
     *
     * @return array{array<string, array{int, int}>, array<int, int>}
     */
    private static function acrossIndex(NodeRead $nodeRead, array $candidate, array $actual): array
    {
        // Built once per round: every leaf's trial reads the same candidate and read-back.
        $spans = [];
        foreach ($candidate['nodes'] as [$expectedPath, , $start, $end]) {
            $spans[$expectedPath] ??= [$start, $end];
        }
        $ends = [];
        $parents = [];
        self::actualSpans($nodeRead, $actual, null, $ends, $parents);
        unset($parents);
        $endsByStart = [];
        foreach ($ends as $key => $readEnd) {
            if (str_starts_with($key, 'text:')) {
                continue;
            }
            $separator = strrpos($key, ':');
            if ($separator !== false) {
                $start = (int)substr($key, $separator + 1);
                $endsByStart[$start] = max($endsByStart[$start] ?? 0, $readEnd);
            }
        }

        return [$spans, $endsByStart];
    }

    /**
     * @param-out array{array<string, array{int, int}>, array<int, int>} $index
     *
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $actual
     * @param array{array<string, array{int, int}>, array<int, int>}|null $index `acrossIndex()`, built on first use.
     * @param string $path
     * @param array<string, array<int, true>> $escapes
     *
     * @return array<array{string, int}>
     */
    private static function acrossCloser(
        NodeRead $nodeRead,
        array $candidate,
        array $actual,
        ?array &$index,
        string $path,
        array $escapes,
    ): array {
        [$spans, $endsByStart] = $index ??= self::acrossIndex($nodeRead, $candidate, $actual);
        $span = $spans[RepairTrace::packPath($path)] ?? null;
        if ($span === null) {
            return [];
        }
        $found = [];
        for ($position = max(0, $span[0]); $position < $span[1]; $position++) {
            $code = $candidate['text'][$position] ?? null;
            if ($code === null) {
                continue;
            }
            [$owner, $offset] = [$candidate['paths'][$code >> 32], $code & 0xFFFFFFFF];
            if (!str_starts_with($owner, $path . '/') || isset($escapes[$owner][$offset])) {
                continue;
            }
            $mark = $candidate['source'][$position] ?? '';
            if (!Text::isPunct($mark)) {
                continue;
            }
            if (($endsByStart[$position] ?? 0) > $span[1]) {
                $found[] = [$owner, $offset];
            }
        }

        return $found;
    }

    /**
     * A construct inside a paired node may read across its closer only when the content and
     * following inlines are parsed together. Probe that suffix independently so an outer parse
     * does not hide its nested openers. As in C2-W-125, a probe takes at most 32 rounds.
     *
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param array{array{int, int}, int} $across The node's span and the end of its probe, `acrossSpans()`.
     * @param int $end
     * @param string $path
     *
     * @return array<array{string, int}>
     */
    private function probeAcrossCloser(array $candidate, array $across, string $path, int $end): array
    {
        $node = self::nodeAt($this->tree, $path);
        if ($node === null || self::closer($this->nodeRead, $node) === '') {
            return [];
        }
        [$probe, $end] = $this->probeCandidate($candidate, $path, $end);
        if ($probe !== $candidate) {
            $candidate = $probe;
            $across = self::acrossSpans($candidate, [[$path]])[$path];
        }
        [$span, $acrossEnd] = $across;
        $first = null;
        for ($position = $span[0], $stop = $span[1]; $position < $stop; $position++) {
            if (str_starts_with(RepairTrace::owner($candidate, $position)[0] ?? '', $path . '/')) {
                $first = $position;

                break;
            }
        }
        if ($first === null) {
            return [];
        }
        $source = 'x ' . substr($candidate['source'], $first, $acrossEnd - $first);
        if (!$this->charge($source)) {
            return [];
        }
        $compare = $this->writer->compare;
        $read = $compare->tree($compare->positioned($source, $this->parseOptions()));

        return $this->probeOpeners($candidate, $read, $path, $end, $first, self::closer($this->nodeRead, $node));
    }
}
