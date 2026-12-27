<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @internal
 */
trait RepairPlannerRules5
{
    /**
     * C2-W-125, case five: a `[` escaped in the content of a bracketed node leaves the `]` that closes it in the text
     * bare, which would end that node early, so that `]` takes its backslash in the same round.
     */
    private function escapePartnerClosers(): void
    {
        $pending = [['', $this->tree]];
        while ($pending !== []) {
            [$path, $node] = array_pop($pending);
            if (!in_array($this->nodeRead->kind($node), self::BRACKETED, true)) {
                foreach (self::childrenOf($this->nodeRead, $node) as $index => $child) {
                    $pending[] = [$path . '/children/' . $index, $child];
                }

                continue;
            }
            $open = [];
            $content = [];
            foreach (array_reverse(self::childrenOf($this->nodeRead, $node), true) as $index => $child) {
                $content[] = [$path . '/children/' . $index, $child];
            }
            while ($content !== []) {
                [$at, $child] = array_pop($content);
                $type = $this->nodeRead->kind($child);
                if (in_array($type, self::BRACKETED, true)) {
                    $pending[] = [$at, $child];
                } elseif ($type === NodeType::Text) {
                    $this->pairBrackets($at, $this->nodeRead->value($child), $open);
                } else {
                    foreach (array_reverse(self::childrenOf($this->nodeRead, $child), true) as $index => $inner) {
                        $content[] = [$at . '/children/' . $index, $inner];
                    }
                }
            }
        }
    }

    /**
     * @param string $path
     * @param string $value
     * @param array<array{string, int}> $open The `[` of the content not yet closed.
     */
    private function pairBrackets(string $path, string $value, array &$open): void
    {
        $n = strlen($value);
        $brackets = Atom::OPEN . Atom::CLOSE;
        for ($i = strcspn($value, $brackets); $i < $n; $i += 1 + strcspn($value, $brackets, $i + 1)) {
            if ($value[$i] === Atom::OPEN) {
                $open[] = [$path, $i];

                continue;
            }
            $partner = array_pop($open);
            if ($partner !== null && isset($this->escapes[$partner[0]][$partner[1]])) {
                $this->addEscape($path, $i);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private static function childrenOf(NodeRead $nodeRead, Node $node): array
    {
        // A typed tree holds `Node` children: an `is_array` filter here dropped them all (carve-php#6906).
        return $nodeRead->childList($node);
    }

    /**
     * @return array<string, array<string>>
     */
    private function leafTexts(): array
    {
        if ($this->leafTexts === null) {
            $this->leafTexts = [];
            foreach ($this->textOrder as $text => $_order) {
                $this->leafTexts[$this->leafOf($text)][] = $text;
            }
        }

        return $this->leafTexts;
    }

    private function leafOf(string $path): string
    {
        if ($this->textLeaf === null) {
            $order = [];
            $this->textLeaf = [];
            self::textLeaves($this->nodeRead, $this->tree, '', '', $order, $this->textLeaf);
        }

        return $this->textLeaf[$path] ?? self::leafOfTree($this->nodeRead, $this->tree, $path);
    }

    /**
     * Find the leaf block of a text path without constructing a repair planner.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $path
     */
    private static function leafOfTree(NodeRead $nodeRead, Node $tree, string $path): string
    {
        // The ancestors are found in one walk down the path: looking each up from the root costs a deep path its
        // depth squared.
        $types = self::typesAlong($nodeRead, $tree, $path);
        while (($cut = strrpos($path, '/children/')) !== false) {
            $path = substr($path, 0, $cut);
            $type = array_key_exists($cut, $types) ? $types[$cut] : $nodeRead->kind(self::nodeAt($tree, $path));
            if (!$type instanceof NodeType || !in_array($type->value, self::INLINE_CONTAINERS, true)) {
                return $path;
            }
        }

        return $path;
    }

    /**
     * The `type` of the node at each prefix of `path` that ends before a `/`, by the prefix length, as `nodeAt()` reads
     * it; empty for a path that does not start with a single `/`.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $path
     *
     * @return array<int, mixed>
     */
    private static function typesAlong(NodeRead $nodeRead, Node $tree, string $path): array
    {
        if (!str_starts_with($path, '/') || str_contains($path, '//')) {
            return [];
        }
        $types = [];
        $node = $tree;
        $length = 0;
        foreach (explode('/', substr($path, 1)) as $part) {
            $length += 1 + strlen($part);
            $node = $node === null ? null : $nodeRead->step($node, $part);
            $types[$length] = $node instanceof Node ? $nodeRead->kind($node) : null;
        }

        return $types;
    }

    private static function kindAt(string $value, int $offset): ?string
    {
        $ch = $value[$offset] ?? '';
        if ($ch === '' || !ctype_punct($ch)) {
            return null;
        }
        $next = $value[$offset + 1] ?? '';
        if ($ch === Marks::LBRACE && ($next === Marks::EDITORIAL || isset(Tables::BRACED_MARKS[$next]))) {
            return Marks::LBRACE . $next;
        }

        return $ch === Atom::HYPHEN ? Tables::SMART_SOURCES['en_dash'] : $ch;
    }

    /**
     * C2-W-088 (carve-js `leavesKindBare`): whether the escapes stand in leaf blocks of text and breaks alone, where no
     * node has an extent the read could move, and leave no potential opener of their kinds bare there. Such a plan
     * reports no kind round.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $escapes
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     */
    public static function settlesKinds(Node $tree, array $escapes, NodeRead $nodeRead = new NodeRead()): bool
    {
        $values = [];
        $leaves = [];
        $mixed = [];
        self::kindTexts($nodeRead, $tree, '', '', $values, $leaves, $mixed);
        $kinds = [];
        foreach ($escapes as $path => $offsets) {
            if (!isset($values[$path]) || isset($mixed[$leaves[$path]])) {
                return false;
            }
            foreach ($offsets as $at => $_) {
                $kind = self::kindAt($values[$path], $at);
                if ($kind !== null) {
                    $kinds[$leaves[$path]][$kind] = true;
                }
            }
        }
        $edges = [];
        foreach ($leaves as $path => $leaf) {
            foreach ($kinds[$leaf] ?? [] as $kind => $_) {
                $kind = (string)$kind;
                if (isset(Tables::BARE_DELIMITERS[$kind])) {
                    $edges[$leaf] ??= self::textEdges($nodeRead, $tree, $leaf);
                }
                foreach (self::kindOffsets($kind, $values[$path], $edges[$leaf][$path] ?? null) as $at) {
                    if (!isset($escapes[$path][$at])) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * The value and leaf block of each text, by path, and the leaf blocks that hold another node than text and breaks.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $leaf
     * @param array<string, string> $values
     * @param array<string, string> $leaves
     * @param array<string, true> $mixed
     */
    private static function kindTexts(
        NodeRead $nodeRead,
        Node $node,
        string $path,
        string $leaf,
        array &$values,
        array &$leaves,
        array &$mixed,
    ): void {
        $type = $nodeRead->kind($node);
        if ($type === NodeType::Text) {
            $values[$path] = $nodeRead->value($node);
            $leaves[$path] = $leaf;
        } elseif ($leaf !== '' && $type !== NodeType::SoftBreak && $type !== NodeType::HardBreak) {
            $mixed[$leaf] = true;
        }
        $inner = $type instanceof NodeType && in_array($type->value, self::INLINE_CONTAINERS, true) ? $leaf : $path;
        foreach ($nodeRead->childList($node) as $index => $child) {
            self::kindTexts($nodeRead, $child, $path . '/children/' . $index, $inner, $values, $leaves, $mixed);
        }
    }

    /**
     * C2-W-088: the potential openers of a kind in a text: the first character of each run of its characters, the
     * brace of a braced opener, the second hyphen of a hyphen run, and a `/` or `*` its neighbors let open.
     *
     * @param string $kind
     * @param string $value
     * @param array{?string, ?string}|null $edges The characters beside the text in its leaf block (`textEdges()`).
     *
     * @return array<int>
     */
    private static function kindOffsets(string $kind, string $value, ?array $edges = null): array
    {
        $offsets = [];
        $n = strlen($value);
        $ch = $kind[0];
        $first = $kind === Tables::SMART_SOURCES['en_dash'] ? Atom::HYPHEN : $ch;
        // A `{#` without any later `#}` cannot open a comment. Find the last possible closer once, so a leaf
        // with many sibling tags still takes one linear scan.
        $commentClose = $kind === Marks::EDITORIAL_OPEN ? strrpos($value, Marks::EDITORIAL_CLOSE) : false;
        for ($i = strpos($value, $first); $i !== false && $i < $n; $i = strpos($value, $value[$i], $i + 1)) {
            // A negative string offset reads from the end, so the first character has no character before it.
            $prev = $i > 0 ? $value[$i - 1] : '';
            $open = match (true) {
                // Every `{` before the mark is a potential opener, a `{` before it included (carve-js#5550).
                strlen($kind) === 2 && $ch === Marks::LBRACE => ($value[$i + 1] ?? '') === $kind[1]
                    && ($kind !== Marks::EDITORIAL_OPEN || ($prev !== Marks::LBRACE && $commentClose !== false && $commentClose > $i + 2)),
                $kind === Tables::SMART_SOURCES['en_dash'] => $prev === Atom::HYPHEN && ($i < 2
                    || $value[$i - 2] !== Atom::HYPHEN) && ($value[$i + 1] ?? '') !== '',
                isset(Tables::BARE_DELIMITERS[$ch]) => self::delimiterOpens($value, $i, $edges),
                default => $prev !== $ch,
            };
            if ($open) {
                $offsets[] = $i;
            }
        }

        return $offsets;
    }

    /**
     * C2-I-047, C2-I-049: whether the `/` or `*` at `$at` can open by the characters written around it; at the edge of
     * the text, by the leaf beside it (carve-js `canOpen`).
     *
     * @param string $value
     * @param int $at
     * @param array{?string, ?string}|null $edges
     */
    private static function delimiterOpens(string $value, int $at, ?array $edges): bool
    {
        $ch = $value[$at];
        $before = $at > 0 ? $value[$at - 1] : ($edges === null ? '' : $edges[0] ?? '');
        $after = $at + 1 < strlen($value) ? $value[$at + 1] : ($edges === null ? ' ' : $edges[1]);
        if ($before === $ch || $after === $ch || $after === null) {
            return false;
        }
        // Interior bytes of a UTF-8 sequence are neither a word nor a space
        // in this byte scan. At a leaf boundary the full neighbor is available.
        $left = $at === 0 ? Chars::at($before, 0) : min(ord($before), 127);
        $right = $at + 1 === strlen($value) ? Chars::at($after, 0) : min(ord($after), 127);

        return Marks::canOpen($left, $right);
    }

    /**
     * The character beside each text of a leaf block, before and after it, as carve-js `edge()` reads the flattened
     * leaves: null at a line edge, `!` beside other markup but a name before the text, `\` before a written hard break (C2-I-047).
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $leaf
     *
     * @return array<string, array{?string, ?string}>
     */
    private static function textEdges(NodeRead $nodeRead, Node $tree, string $leaf): array
    {
        $node = self::nodeAt($tree, $leaf);
        // C2-W-080: in a line block a hard break is the bare line ending.
        $bare = $nodeRead->is($node, NodeType::LineBlock)
            || in_array(NodeType::LineBlock, self::typesAlong($nodeRead, $tree, $leaf), true);
        $items = [];
        self::flattenLeaf($nodeRead, $node === null ? [] : self::childrenOf($nodeRead, $node), $leaf, $bare, $items);
        $edges = [];
        foreach ($items as $k => [$kind, $path]) {
            if ($kind === 'text') {
                $edges[$path] = [self::edgeOf($items[$k - 1] ?? null, false), self::edgeOf($items[$k + 1] ?? null, true)];
            }
        }

        return $edges;
    }

    /**
     * The character a flattened leaf shows toward a text beside it (carve-js `edge()`).
     *
     * @param array{string, string, string, bool}|null $item
     * @param bool $after
     */
    private static function edgeOf(?array $item, bool $after): ?string
    {
        [$kind, , $value, $backslash] = $item ?? ['', '', '', false];
        if (($kind === 'markup' && ($after || $value === '')) || ($kind === 'text' && $value === '')) {
            return '!';
        }
        if ($kind !== 'text' && $kind !== 'markup') {
            return $kind === 'break' && $after && $backslash ? Atom::ESCAPE : null;
        }

        // One code point, as carve-js `codePointAt` reads it, not the grapheme around it.
        if (preg_match($after ? '/^./su' : '/.$/su', $value, $match) === 1) {
            return $match[0];
        }

        return $after ? $value[0] : substr($value, -1);
    }

    /**
     * The leaves of inline content in source order: each text by path and value, each break, and the markup before
     * and after the content of every other node.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $bare
     * @param string $path
     * @param array<int, array{string, string, string, bool}> $items
     */
    private static function flattenLeaf(NodeRead $nodeRead, array $nodes, string $path, bool $bare, array &$items): void
    {
        foreach ($nodes as $index => $node) {
            $type = $nodeRead->kind($node);
            $at = $path . '/children/' . $index;
            if ($type === NodeType::Text) {
                $items[] = ['text', $at, $nodeRead->value($node), false];
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $items[] = ['break', $at, '', $type === NodeType::HardBreak && !$bare];
            } else {
                $items[] = ['markup', $at, '', false];
                self::flattenLeaf($nodeRead, self::childrenOf($nodeRead, $node), $at, $bare, $items);
                $items[] = ['markup', $at, self::writtenName($nodeRead, $node), false];
            }
        }
    }

    /**
     * The name that a node is written as, which ends in a character of the text's line (C2-I-047), or an empty string.
     */
    private static function writtenName(NodeRead $nodeRead, Node $node): string
    {
        foreach (['attrs', 'lang', 'dir'] as $host) {
            if ($nodeRead->has($node, $host)) {
                return '';
            }
        }

        return match ($nodeRead->kind($node)) {
            NodeType::Mention => $nodeRead->str($node, 'target'),
            NodeType::Tag => $nodeRead->str($node, 'name'),
            NodeType::Abbreviation => $nodeRead->str($node, 'key'),
            default => '',
        };
    }

    private function addEscape(string $path, int $offset): bool
    {
        if (isset($this->escapes[$path][$offset])) {
            return false;
        }
        $this->escapes[$path][$offset] = true;
        $this->placedOrder[] = [$path, $offset];

        return true;
    }

    /**
     * @param array<string, array<int, true>> $asked
     */
    private function addAsked(array $asked): bool
    {
        $added = false;
        foreach ($asked as $path => $offsets) {
            foreach ($offsets as $offset => $_) {
                $added = $this->addEscape($path, $offset) || $added;
            }
        }

        return $added;
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param array<string, array{array{int, int}, int}> $across `acrossSpans()` of the candidate.
     * @param array<int, array{string, string, int, int, int}> $moved
     */
    private function probeMoved(array $candidate, array $across, array $moved): bool
    {
        $added = false;
        foreach (self::probedMoves([$moved]) as [$path, , , $end]) {
            foreach ($this->probeAcrossCloser($candidate, $across[$path], $path, $end) as [$owner, $offset]) {
                $added = $this->addEscape($owner, $offset) || $added;
            }
        }

        return $added;
    }

    /**
     * The moved nodes `probeMoved()` probes: past the first of each leaf, those the read-back ends later.
     *
     * @param array<array<int, array{string, string, int, int, int}>> $groups
     *
     * @return array<int, array{string, string, int, int, int}>
     */
    private static function probedMoves(array $groups): array
    {
        $probed = [];
        foreach ($groups as $group) {
            foreach ($group as $position => $entry) {
                if ($position > 0 && $entry[4] > $entry[3]) {
                    $probed[] = $entry;
                }
            }
        }

        return $probed;
    }

    /**
     * The moved nodes grouped by their leaf block, in order, so each leaf repairs its first moved node as its owner.
     *
     * @param array<int, array{string, string, int, int, int}> $moved
     *
     * @return array<array<int, array{string, string, int, int, int}>>
     */
    private function movedByLeaf(array $moved): array
    {
        $groups = [];
        foreach ($moved as $entry) {
            $groups[$this->leafOf($entry[0])][] = $entry;
        }

        return array_values($groups);
    }

    /**
     * @param array<int, array{string, string, int, int, int}> $moved
     */
    private function ownerMoved(array $moved): bool
    {
        [$path, , , $end, $readEnd] = $moved[0] ?? [null, '', 0, 0, 0];
        if ($path === null || $readEnd <= $end || !self::hasLaterOverrun($moved, $path)) {
            return false;
        }
        $parts = explode('/', $path);
        $index = (int)array_pop($parts);
        $nextPath = implode('/', $parts) . '/' . ($index + 1);
        $next = self::nodeAt($this->tree, $nextPath);
        $owner = self::nodeAt($this->tree, $path);
        if ($next === null || $owner === null) {
            return false;
        }
        $mark = $this->firstMark($next, $nextPath, $this->closer($owner), $this->escapes);

        return $mark !== null && $this->addEscape($mark[0], $mark[1]);
    }

    /**
     * @param array<int, array{string, string, int, int, int}> $moved
     * @param string $path
     */
    private static function hasLaterOverrun(array $moved, string $path): bool
    {
        $parent = substr($path, 0, (int)strrpos($path, '/'));
        foreach (array_slice($moved, 1) as [$otherPath, , , $otherEnd, $otherReadEnd]) {
            if ($otherReadEnd > $otherEnd && substr($otherPath, 0, (int)strrpos($otherPath, '/')) === $parent) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Ast\Node $actual
     * @param array<array{string, string}> $missing
     *
     * @return array<array<array{string, int}>>
     */
    private function nextTrials(array $candidate, Node $actual, array $missing): array
    {
        // C2-W-088, C2-W-125: the procedure runs per text in its leaf block, so each leaf takes the trial of its own
        // first missing node in the same round, and a leaf's escapes do not depend on the leaves around it.
        $trials = [];
        $spent = [];
        $across = null;
        foreach ($missing as [$path, $prior]) {
            $leaf = $this->leafOf($path);
            if (isset($trials[$leaf]) || isset($spent[$leaf])) {
                continue;
            }
            $step = $this->attempts[$path] ?? 0;
            $trial = $this->trial($candidate, $actual, $path, $prior, $step, $across);
            $this->attempts[$path] = $step;
            if ($trial !== null) {
                $trials[$leaf] = $trial;
            } elseif (!$this->kindRounds && $this->parent === null) {
                $spent[$leaf] = true;
            }
        }

        return array_values($trials);
    }
}
