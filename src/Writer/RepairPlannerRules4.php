<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * @internal
 */
trait RepairPlannerRules4
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LINK_SPAN_INLINE_EXTENSION = [NodeType::Link, NodeType::Span, NodeType::InlineExtension];

    /**
     * @param-out array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>
     * } $comparison
     *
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
    private function applyRound(array &$candidate, array &$comparison): bool
    {
        if (RoundTrace::$hook === null) {
            return $this->applyRoundOnce($candidate, $comparison);
        }
        $source = md5($candidate['source']);
        $escapes = $this->escapes;
        $trials = $this->trialEscapes;
        $applied = $this->applyRoundOnce($candidate, $comparison);
        (RoundTrace::$hook)(
            (new ReadonlyInput(kinds: true, positions: false))->subtree($this->tree),
            $source,
            $comparison['openers'],
            RoundTrace::added($trials, $this->trialEscapes),
            RoundTrace::added($escapes, $this->escapes),
        );

        return $applied;
    }

    /**
     * @param-out array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>
     * } $comparison
     *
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
    private function applyRoundOnce(array &$candidate, array &$comparison): bool
    {
        $firsts = [];
        $differs = [];
        $keys = [];
        $stops = [];
        $read = $this->writer->compare->withForms($comparison['read']);
        $asked = CompareRound::inspect($this->tree, $read, $this->escapes, $candidate, $this->probed, $firsts, $differs, $keys, $stops);
        $missing = $this->missingSiblings($candidate, $read, $this->layout !== null);
        // carve-js compares in source order, so a node missing behind the comparison's stop takes no trial this round.
        $reached = array_values(array_filter($missing, static fn (array $node): bool => !self::behindStop($node[0], $stops)));
        $trials = $this->keyTrials($this->nextTrials($candidate, $read, $reached), $keys);
        // Only a stop at a node that did not form bounds the openers this comparison reached.
        $comparison['openers'] = $this->reachedOpeners($comparison['openers'], $missing, $stops);
        $this->compareAsks = self::mergedEscapes($comparison['openers'], $asked);
        unset($read);
        if ($asked === [] && $trials === [] && $comparison['openers'] === []) {
            $asked = $keys;
        }

        $differences = [];
        // C2-I-028: attribute lines the bare parse attaches or reads apart shift the blocks of the read, so they go
        // before the text differences, which compare by path.
        $attributeLines = $comparison['openers'] === [] && $missing === [] && $asked === []
            && $this->escapeAttributeLinesAbove($this->tree, '');
        if ($comparison['openers'] === [] && $missing === [] && $asked === [] && !$attributeLines) {
            $this->textDifferences($this->tree, $comparison['read'], '', $differences);
        }
        // The trials below read the whole document again; only a trial read of the round's own source keeps the
        // read-back.
        $this->roundRead = $this->roundSource === null ? null : [...$this->roundSource, $comparison['read']];
        $this->roundParts = $this->roundRead === null ? null : $this->readParts;
        $this->readParts = null;
        unset($comparison['read']);
        // The probes behind the trials need only their own spans of the candidate, not all of it beside the trial reads.
        $groups = $this->movedByLeaf($comparison['moved']);
        $across = self::acrossSpans($candidate, self::probedMoves($groups));
        $candidate = [
            'source' => $candidate['source'],
            'text' => $across === [] ? [] : $candidate['text'],
            'paths' => $candidate['paths'],
            'nodes' => [],
            'ranges' => [],
        ];
        $early = $this->escapeEarlyNoteClosers($comparison['openers']);
        // C2-W-125, case eight: the trials and asked escapes of this round read the note that closed early, which the
        // closer escape undoes.
        $kept = $early ? [] : $this->keptTrials($trials);
        $asked = $early ? [] : $asked;
        $this->roundRead = null;
        $this->roundParts = null;
        foreach ($kept as $trial) {
            foreach ($trial as [$path, $offset]) {
                $this->addEscape($path, $offset);
                $this->trialEscapes[$path][$offset] = true;
            }
        }
        $this->addAsked($comparison['openers']);
        if ($this->kindRounds && $comparison['openers'] !== []) {
            // The kind escapes go first; a C2-W-125 trial behind a node gives no kind of its own (ruling B), so the
            // asked escapes below are added after them. A differing character the round reports joins the kinds.
            $reported = self::mergedEscapes($comparison['openers'], $early ? [] : $differs);
            $this->addAsked($reported);
            $this->escapeKinds($reported);
            $this->escapePartnerClosers();
            $this->addAsked($this->lengtheningAsks($asked));
        } else {
            // C2-W-088: a braced opener that starts a node that did not form is an opener of its kind, so the round
            // escapes every potential opener of that kind in the leaf block, not one node per round.
            if ($this->kindRounds && !$early) {
                $this->escapeKinds($this->bracedFirsts($firsts));
            }
            $this->addAsked($asked);
        }
        $moved = false;
        foreach ($groups as $group) {
            $moved = $this->probeMoved($candidate, $across, $group) || $moved;
            $moved = $this->ownerMoved($group) || $moved;
        }
        if ($early || $comparison['openers'] !== [] || $missing !== [] || $asked !== []) {
            return $early || $comparison['openers'] !== [] || $trials !== [] || $asked !== [] || $moved;
        }

        $this->addAsked($differences);

        return $attributeLines || $differences !== [] || $moved;
    }

    /**
     * The bare parse can attach a first line that is a whole attribute block and report nothing, which the local write
     * escapes as a line opener (C2-W-092). A round that finds no other repair places that escape here.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     */
    private function escapeAttributeLinesAbove(Node $node, string $path): bool
    {
        $children = self::childrenOf($this->nodeRead, $node);
        $first = $children[0] ?? null;
        $value = $this->nodeRead->is($first, NodeType::Text) ? rtrim($this->nodeRead->value($first), " \t") : '';
        if ($value !== '' && $value[0] === Marks::LBRACE && isset($children[1]) && !isset($this->escapes[$path . '/children/0'][0])) {
            // C2-I-028, C2-W-125 case one: lines that are all attribute blocks above line comments only move the
            // comment, so the first brace alone takes the backslash.
            if (Text::attributeLinesAboveComment($children)) {
                return $this->addEscape($path . '/children/0', 0);
            }
            $break = in_array($this->nodeRead->kind($children[1]), self::KINDS_SOFT_BREAK_HARD_BREAK, true);
            if ($break && LineShapes::attributeLine($value, 0, strlen($value), new Attrs())) {
                return $this->escapeLineBraces($children, $path);
            }
        }
        $added = false;
        foreach ($children as $i => $child) {
            $added = $this->escapeAttributeLinesAbove($child, $path . '/children/' . $i) || $added;
        }

        return $added;
    }

    /**
     * C2-W-088: the line kind `{` escapes the brace that starts each line of the leaf.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     */
    private function escapeLineBraces(array $children, string $path): bool
    {
        $added = false;
        $start = true;
        foreach ($children as $i => $child) {
            $type = $this->nodeRead->kind($child);
            if ($start && $type === NodeType::Text && str_starts_with($this->nodeRead->value($child), Marks::LBRACE)) {
                $added = $this->addEscape($path . '/children/' . $i, 0) || $added;
            }
            $start = $type === NodeType::SoftBreak || $type === NodeType::HardBreak;
        }

        return $added;
    }

    /**
     * C2-W-125, case eight: a reported inline footnote at a text `^[` whose span keeps a caret pair of the tree ordinary
     * (C2-I-089) stays bare, and the bare `]` that closed it early takes the backslash, which gives no kind. Each later
     * text `^[` before a caret pair takes its early closer in the same round (C2-W-088: the round repairs every note
     * its parse reports, also those behind a node that did not form). The openers it handles leave `$reported`.
     *
     * @param array<string, array<int, true>> $reported
     */
    private function escapeEarlyNoteClosers(array &$reported): bool
    {
        $fired = false;
        $this->notesDone = [];
        // The reported texts of one leaf share their siblings; each list is read and walked once per round.
        $lists = [];
        foreach ($reported as $path => $offsets) {
            $cut = strrpos($path, '/children/');
            if ($cut === false) {
                continue;
            }
            $parent = substr($path, 0, $cut + 10);
            if (!isset($lists[$parent])) {
                $parentNode = self::nodeAt($this->tree, substr($path, 0, $cut));
                $children = $parentNode === null ? [] : self::childrenOf($this->nodeRead, $parentNode);
                $lists[$parent] = [$children, self::lastCaretPair($this->nodeRead, $children)];
            }
            [$siblings, $last] = $lists[$parent];
            $i = (int)substr($path, $cut + 10);
            $value = $this->nodeRead->string($siblings[$i], 'value');
            if (!is_string($value) || $last <= $i) {
                continue;
            }
            foreach ($offsets as $at => $_) {
                if (!$this->isTextNote($siblings, $parent, $i, $value, $at)) {
                    continue;
                }
                if (!isset($this->notesDone[$path][$at])) {
                    $closer = $this->earlyNoteCloser($siblings, $parent, $i, $at + 1);
                    if ($closer === null || !$this->addEscape(...$closer)) {
                        continue;
                    }
                    $this->laterNoteClosers($siblings, $parent, $i, $at + 1, $last);
                    $this->bracketedClosers($siblings, $parent, $i);
                    $fired = true;
                }
                unset($reported[$path][$at]);
            }
            if ($reported[$path] === []) {
                unset($reported[$path]);
            }
        }

        return $fired;
    }

    /**
     * Whether the reported `[` at `$at` follows a bare caret of the text, which may end the text node before.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $siblings
     * @param string $parent
     * @param int $i
     * @param string $value
     * @param int $at
     */
    private function isTextNote(array $siblings, string $parent, int $i, string $value, int $at): bool
    {
        if (($value[$at] ?? '') !== Atom::OPEN || isset($this->escapes[$parent . $i][$at])) {
            return false;
        }
        if ($at > 0) {
            return $value[$at - 1] === Atom::CARET && !isset($this->escapes[$parent . $i][$at - 1]);
        }
        $before = $siblings[$i - 1] ?? null;
        $prior = $this->nodeRead->is($before, NodeType::Text) && $this->nodeRead->string($before, 'value') !== null
            ? $this->nodeRead->string($before, 'value') : '';

        return str_ends_with($prior, Atom::CARET) && !isset($this->escapes[$parent . ($i - 1)][strlen($prior) - 1]);
    }

    /**
     * Each later text `^[` of the siblings that stands before a caret pair takes its early closer.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $siblings
     * @param string $parent
     * @param int $i
     * @param int $from
     * @param int $last The `lastCaretPair()` of the siblings.
     */
    private function laterNoteClosers(array $siblings, string $parent, int $i, int $from, int $last): void
    {
        foreach ($siblings as $k => $text) {
            $value = $this->nodeRead->string($text, 'value');
            if ($k < $i || $k >= $last || !$this->nodeRead->is($text, NodeType::Text) || $value === null) {
                continue;
            }
            for ($at = strpos($value, Atom::NOTE, $k === $i ? $from : 0); $at !== false; $at = strpos($value, Atom::NOTE, $at + 2)) {
                if (isset($this->escapes[$parent . $k][$at]) || isset($this->escapes[$parent . $k][$at + 1])) {
                    continue;
                }
                $closer = $this->earlyNoteCloser($siblings, $parent, $k, $at + 2);
                if ($closer !== null && $this->addEscape(...$closer)) {
                    $this->notesDone[$parent . $k][$at + 1] = true;
                }
            }
        }
    }

    /**
     * C2-W-125, case five, in the round of case eight: the note that closed early hides the links and spans behind it
     * from the comparison, so a lone `]` of their content that would end one early takes its backslash in this round.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $siblings
     * @param string $parent
     * @param int $i
     */
    private function bracketedClosers(array $siblings, string $parent, int $i): void
    {
        foreach ($siblings as $k => $node) {
            // A caret pair inside an inline footnote opens nothing (C2-I-089), so a note's content stays as it is.
            if ($k <= $i || !in_array($this->nodeRead->kind($node), self::KINDS_LINK_SPAN_INLINE_EXTENSION, true)) {
                continue;
            }
            $depth = 0;
            foreach (self::childrenOf($this->nodeRead, $node) as $j => $child) {
                $value = $this->nodeRead->is($child, NodeType::Text) ? $this->nodeRead->value($child) : '';
                $path = $parent . $k . '/children/' . $j;
                $n = strlen($value);
                $brackets = Atom::OPEN . Atom::CLOSE;
                for ($at = strcspn($value, $brackets); $at < $n; $at += 1 + strcspn($value, $brackets, $at + 1)) {
                    if (isset($this->escapes[$path][$at])) {
                        continue;
                    }
                    if ($value[$at] === Atom::OPEN) {
                        $depth++;
                    } elseif ($depth > 0) {
                        $depth--;
                    } else {
                        $this->addEscape($path, $at);
                    }
                }
            }
        }
    }

    /**
     * The bare `]` from sibling `$i` at `$from` on that no bare `[` there pairs with, as a path and an offset. A node of
     * the tree between, as a strong, a code span or a link, holds no bracket of the note.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $siblings
     * @param string $parent
     * @param int $i
     * @param int $from
     *
     * @return array{string, int}|null
     */
    private function earlyNoteCloser(array $siblings, string $parent, int $i, int $from): ?array
    {
        $depth = 0;
        foreach ($siblings as $k => $text) {
            $value = $this->nodeRead->string($text, 'value');
            if ($k < $i || !$this->nodeRead->is($text, NodeType::Text) || $value === null) {
                continue;
            }
            $escaped = $this->escapes[$parent . $k] ?? [];
            $n = strlen($value);
            $start = $k === $i ? min($from, $n) : 0;
            $brackets = Atom::OPEN . Atom::CLOSE;
            for ($at = $start + strcspn($value, $brackets, $start); $at < $n; $at += 1 + strcspn($value, $brackets, $at + 1)) {
                if (isset($escaped[$at])) {
                    continue;
                }
                if ($value[$at] === Atom::OPEN) {
                    $depth++;
                } elseif ($depth-- === 0) {
                    return [$parent . $k, $at];
                }
            }
        }

        return null;
    }

    /**
     * The last sibling that is, or holds below it, link or span text starting with a caret, the bracket of which forms
     * `[^`; -1 for none. One inside an inline footnote opens nothing there (C2-I-089), so it does not count.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $siblings
     */
    private static function lastCaretPair(NodeRead $nodeRead, array $siblings): int
    {
        for ($k = array_key_last($siblings) ?? -1; $k >= 0; $k--) {
            if (isset($siblings[$k]) && self::holdsCaretPair($nodeRead, $siblings[$k])) {
                return $k;
            }
        }

        return -1;
    }

    /**
     * C2-W-125, case eight: whether a text `^[` of the tree stands before a sibling that holds a caret pair, which the
     * span of that `^[` keeps ordinary (C2-I-089). Escaping the bracket of that `^[` would let the caret pair open.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    public static function hasTextNoteBeforeCaretPair(NodeRead $nodeRead, Node $node): bool
    {
        if (self::textNoteBeforeCaretPair($nodeRead, $node)) {
            return true;
        }
        foreach (self::childrenOf($nodeRead, $node) as $child) {
            if (self::hasTextNoteBeforeCaretPair($nodeRead, $child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `hasTextNoteBeforeCaretPair()` for the children of `$node` only.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private static function textNoteBeforeCaretPair(NodeRead $nodeRead, Node $node): bool
    {
        $children = self::childrenOf($nodeRead, $node);
        $prior = '';
        foreach ($children as $k => $child) {
            $value = $nodeRead->is($child, NodeType::Text) ? $nodeRead->string($child, 'value') : null;
            if (
                $value !== null && (str_contains($value, Atom::NOTE)
                || (str_ends_with($prior, Atom::CARET) && str_starts_with($value, Atom::OPEN)))
            ) {
                // The first such text has the most siblings behind it.
                return $k < self::lastCaretPair($nodeRead, $children);
            }
            $prior = $value ?? '';
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private static function holdsCaretPair(NodeRead $nodeRead, Node $node): bool
    {
        $type = $nodeRead->kind($node);
        $first = self::childrenOf($nodeRead, $node)[0] ?? null;
        if (
            ($type === NodeType::Link || $type === NodeType::Span) && $nodeRead->is($first, NodeType::Text)
            && str_starts_with($nodeRead->value($first), Atom::CARET)
        ) {
            return true;
        }
        if ($type === NodeType::InlineFootnote) {
            return false;
        }
        foreach (self::childrenOf($nodeRead, $node) as $child) {
            if (self::holdsCaretPair($nodeRead, $child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-088: each reported opener's kind escapes every potential opener of that kind in its leaf block.
     *
     * @param array<string, array<int, true>> $reported
     */
    private function escapeKinds(array $reported): void
    {
        $escapedHash = [];
        foreach ($reported as $path => $offsets) {
            $value = $this->nodeRead->string(self::nodeAt($this->tree, $path), 'value');
            if (!is_string($value)) {
                continue;
            }
            $leaf = $this->leafOf($path);
            foreach ($offsets as $offset => $_) {
                $kind = self::kindAt($value, $offset);
                if ($kind === null) {
                    continue;
                }
                $hashRound = $kind === Marks::EDITORIAL_OPEN
                    && ($escapedHash[$leaf] ??= self::hasEscapedHash(
                        $this->nodeRead,
                        $this->tree,
                        $this->leafTexts()[$leaf] ?? [],
                        $this->escapes,
                    ));
                foreach ($hashRound ? [Marks::EDITORIAL_OPEN, '#'] : [$kind] as $roundKind) {
                    $this->escapeKindInLeaf($leaf, $roundKind, $escapedHash);
                }
            }
        }
    }

    /**
     * @param string $leaf
     * @param string $roundKind
     * @param array<string, bool> $escapedHash
     */
    private function escapeKindInLeaf(string $leaf, string $roundKind, array &$escapedHash): void
    {
        if (isset($this->kindsDone[$leaf][$roundKind])) {
            return;
        }
        $this->kindsDone[$leaf][$roundKind] = true;
        $edges = isset(Tables::BARE_DELIMITERS[$roundKind]) ? self::textEdges($this->nodeRead, $this->tree, $leaf) : [];
        foreach ($this->leafTexts()[$leaf] ?? [] as $text) {
            $other = $this->nodeRead->string(self::nodeAt($this->tree, $text), 'value');
            if (is_string($other)) {
                foreach (self::kindOffsets($roundKind, $other, $edges[$text] ?? null) as $at) {
                    $this->addEscape($text, $at);
                    if ($other[$at] === Atom::TAG) {
                        $escapedHash[$leaf] = true;
                    }
                }
            }
        }
    }

    /**
     * C2-W-125 case six: only an ask for the first closer mark of text behind its node stays in a kind round.
     *
     * @param array<string, array<int, true>> $asked
     *
     * @return array<string, array<int, true>>
     */
    private function lengtheningAsks(array $asked): array
    {
        $behind = [];
        foreach ($asked as $path => $offsets) {
            if (!isset($offsets[0])) {
                continue;
            }
            $cut = strrpos($path, '/children/');
            if ($cut === false) {
                continue;
            }
            $index = (int)substr($path, $cut + 10);
            if ($index === 0) {
                continue;
            }
            $prior = self::nodeAt($this->tree, substr($path, 0, $cut) . '/children/' . ($index - 1));
            $text = self::nodeAt($this->tree, $path);
            $closer = $prior === null ? '' : $this->closer($prior);
            $value = $this->nodeRead->value($text);
            if (
                $closer !== '' && $this->nodeRead->is($text, NodeType::Text)
                && str_starts_with($value, $closer)
            ) {
                $behind[$path][0] = true;
            }
        }

        return $behind;
    }

    /**
     * The asks of `$firsts` at a brace that starts a braced opener.
     *
     * @param array<string, array<int, true>> $firsts
     *
     * @return array<string, array<int, true>>
     */
    private function bracedFirsts(array $firsts): array
    {
        $braced = [];
        foreach ($firsts as $path => $offsets) {
            $value = $this->nodeRead->string(self::nodeAt($this->tree, $path), 'value');
            foreach ($offsets as $offset => $_) {
                if (is_string($value) && strlen((string)self::kindAt($value, $offset)) === 2 && $value[$offset] === Marks::LBRACE) {
                    $braced[$path][$offset] = true;
                }
            }
        }

        return $braced;
    }
}
