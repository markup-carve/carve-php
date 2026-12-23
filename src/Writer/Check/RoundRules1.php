<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\RoundTrace;

/**
 * @phpstan-import-type Saved from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Texts from \MarkupCarve\Carve\Writer\Check\Round
 * @internal
 */
trait RoundRules1
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param string|null $source
     * @param array<int, list<int>> $before
     */
    public function trace(WriterState $w, Node $document, ?string $source, array $before): void
    {
        $hook = RoundTrace::$hook;
        if ($hook === null || $source === null) {
            return;
        }
        $placed = [];
        foreach ($w->escapes as $id => $offsets) {
            $node = $w->escaped[$id] ?? null;
            if ($node === null) {
                continue;
            }
            foreach ($offsets as $at) {
                if (!in_array($at, $before[$id] ?? [], true)) {
                    $placed[$node->path][$at] = true;
                }
            }
        }
        $hook(
            $document->toArray(),
            md5($source),
            self::traceEscapes($this->c->constructs),
            self::traceEscapes($this->c->trials),
            $placed,
        );
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return array<string, array<int, true>>
     */
    private static function traceEscapes(array $escapes): array
    {
        $mapped = [];
        foreach ($escapes as $escape) {
            $mapped[$escape->node->path][$escape->at] = true;
        }

        return $mapped;
    }

    /**
     * The escape of a round that asks for nothing but the escape of one construct's opener (write-chain.ts).
     */
    public function openerOnly(): ?Escape
    {
        if (
            count($this->c->escapes) !== 1 || count($this->c->forms) + count($this->c->retracted) + count($this->c->trials) > 0
            || $this->c->losses !== [] || $this->c->misaligned || count($this->c->constructs) !== 1
        ) {
            return null;
        }
        $escape = $this->c->escapes[0];

        return Check::has($this->c->constructs, $escape) ? $escape : null;
    }

    public function asksNothing(): bool
    {
        return $this->c->constructs === [] && $this->c->escapes === [] && $this->c->forms === [] && $this->c->retracted === []
            && $this->c->losses === [] && !$this->c->misaligned;
    }

    /**
     * Whether the parse holds a construct the tree does not hold. In a group with a caret pair, case eight can keep a
     * text `^[` bare, so there only a construct on another text `[` counts.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function reportsConstruct(array $group): bool
    {
        if ($this->c->constructs === []) {
            return false;
        }
        $caretPair = false;
        foreach ($group as $node) {
            $caretPair = $caretPair || Compare::holdsCaretPair($this->c->w, $node);
        }
        if (!$caretPair) {
            return true;
        }
        foreach ($this->c->constructs as $escape) {
            $value = $escape->node->value ?? '';
            if (($value[$escape->at] ?? '') === Atom::OPEN && ($escape->at === 0 || $value[$escape->at - 1] !== Atom::CARET)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the comparison asks for an escape, form or loss in a link or one of its descendants.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function linkRepairRequested(array $group): bool
    {
        $asked = [];
        foreach ($this->c->escapes as $escape) {
            $asked[spl_object_id($escape->node)] = true;
        }
        foreach ($this->c->losses as [$node]) {
            $asked[spl_object_id($node)] = true;
        }
        foreach ($this->c->forms as $node) {
            $asked[spl_object_id($node)] = true;
        }
        if ($asked === []) {
            return false;
        }
        $pending = array_map(static fn (Node $node): array => [$node, false], $group);
        while (($item = array_pop($pending)) !== null) {
            [$node, $inside] = $item;
            $inside = $inside || $node->kind === NodeType::Link;
            if ($inside && isset($asked[spl_object_id($node)])) {
                return true;
            }
            foreach ($node->children() as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return false;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Attempt> $attempts
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Attempt>
     */
    public static function copyAttempts(array $attempts): array
    {
        $copy = [];
        foreach ($attempts as $id => $attempt) {
            $copy[$id] = new Attempt($attempt->step, $attempt->escapes, $attempt->node);
        }

        return $copy;
    }

    /**
     * A reported construct's opener can settle the tree before repairs beside its marks are needed.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function dropEscapesAfterConstruct(WriterState $w, array $group, bool $first): void
    {
        $check = $this->c;
        if ($check->constructs === [] || count($check->escapes) <= count($check->constructs) || $check->forms !== []) {
            return;
        }
        foreach ($check->constructs as $escape) {
            $pair = substr($escape->node->value ?? '', $escape->at, 2);
            if ($pair !== '{-' && $pair !== '{+') {
                return;
            }
        }
        $kept = array_values(array_filter($check->escapes, static fn (Escape $escape): bool => Check::has($check->constructs, $escape)));
        if ($kept === []) {
            return;
        }
        $saved = $w->roundState()->save();
        $candidates = $w->escapes;
        foreach ($kept as $escape) {
            self::insert($candidates, $escape);
        }
        $parsed = $w->groupTree($group, $first, $candidates)->children();
        $equal = $w->roundState()->groupEqual($group, $parsed);
        $w->roundState()->restore($saved);
        if ($equal) {
            $check->escapes = $kept;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function dropIdleTrial(WriterState $w, array $group, bool $first): bool
    {
        $trial = count($this->c->trials) === 1 ? $this->c->trials[0] : null;
        if ($trial === null || $w->roundState()->isAsked($group, $first, $trial->node, $trial->at)) {
            return false;
        }
        foreach ($this->c->escapes as $place => $escape) {
            if ($escape->node === $trial->node && $escape->at === $trial->at) {
                array_splice($this->c->escapes, $place, 1);

                break;
            }
        }
        unset($this->c->marks[spl_object_id($trial->node)][$trial->at]);

        return true;
    }

    /**
     * C2-W-088, C2-W-125: the escape of a closer that ended a node early, or that the content took from the text behind
     * it, or that lengthens a node, waits for the parse after the escape of the reported construct.
     */
    public function deferRepairs(): void
    {
        $check = $this->c;
        if ($check->constructs === []) {
            return;
        }
        $kept = [];
        foreach ($check->escapes as $escape) {
            $deferred = !Check::has($check->constructs, $escape) && (Check::has($check->closers, $escape)
                || Check::has($check->behind, $escape)
                || (Check::has($check->lengthening, $escape) && !Check::has($check->pairedLengthening, $escape)));
            if ($deferred) {
                unset($check->marks[spl_object_id($escape->node)][$escape->at]);

                continue;
            }
            $kept[] = $escape;
        }
        $check->escapes = $kept;
        $check->earlyClosers = array_values(array_filter(
            $check->earlyClosers,
            static fn (array $closer): bool => in_array($closer[1], $check->escapes, true),
        ));
    }

    /**
     * C2-W-125, C2-W-088: a content-start trial among several is tested on its own in the group, like a lone one.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function dropIdleLeads(WriterState $w, array $group, bool $first): bool
    {
        $check = $this->c;
        $count = count($check->trials);
        if ($count < 2 || $count > 4 || $check->leadTrials === []) {
            return false;
        }
        $dropped = false;
        foreach ($check->trials as $trial) {
            if (!Check::has($check->leadTrials, $trial) || $w->roundState()->isAsked($group, $first, $trial->node, $trial->at)) {
                continue;
            }
            $place = array_search($trial, $check->escapes, true);
            if ($place !== false) {
                array_splice($check->escapes, $place, 1);
            }
            unset($check->marks[spl_object_id($trial->node)][$trial->at]);
            $dropped = true;
        }
        if ($dropped) {
            $check->trials = array_values(array_filter(
                $check->trials,
                static fn (Escape $trial): bool => in_array($trial, $check->escapes, true),
            ));
        }

        return $dropped;
    }

    /**
     * C2-W-125: a trial that changes nothing beside the other escapes of the round is taken out, where the parse reads
     * no node the tree lacks (carve#6687).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function dropIdleTrials(WriterState $w, array $group, bool $first): bool
    {
        $check = $this->c;
        $count = count($check->trials);
        if ($count < 2 || $count > self::MAX_RETESTED_TRIALS || !self::readsNoOtherNode($check->w->parsed, $group)) {
            return false;
        }
        $saved = $w->roundState()->save();
        $base = [];
        foreach ($w->escapes as $id => $offsets) {
            $base[$id] = array_values(array_filter($offsets, static function (int $at) use ($check, $id): bool {
                foreach ($check->retracted as $escape) {
                    if (spl_object_id($escape->node) === $id && $escape->at === $at) {
                        return false;
                    }
                }

                return true;
            }));
        }
        $withEscapes = static function (array $escapes) use ($base): array {
            $all = $base;
            foreach ($escapes as $escape) {
                self::insert($all, $escape);
            }

            return $all;
        };
        $dropped = false;
        $all = $w->groupTree($group, $first, $withEscapes($check->escapes));
        // The later trial goes first, so the earlier one, which the rounds of C2-W-088 reach first, is kept.
        foreach (array_reverse($check->trials) as $trial) {
            $others = array_values(array_filter($check->escapes, static fn (Escape $escape): bool => $escape !== $trial));
            $without = $w->groupTree($group, $first, $withEscapes($others));
            if (!Compare::treesEqual($all, $without)) {
                continue;
            }
            $all = $without;
            $check->escapes = $others;
            unset($check->marks[spl_object_id($trial->node)][$trial->at]);
            $check->trials = array_values(array_filter($check->trials, static fn (Escape $other): bool => $other !== $trial));
            $dropped = true;
        }
        $w->roundState()->restore($saved);

        return $dropped;
    }

    /**
     * Whether each leaf block of `parsed` holds, beside text and breaks, only inline nodes that equal nodes of the same
     * leaf of the tree, in their order.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function readsNoOtherNode(?Node $parsed, array $group): bool
    {
        if ($parsed === null) {
            return false;
        }
        $read = self::leafBlocks($parsed->children());
        $tree = self::leafBlocks($group);
        if (count($read) !== count($tree)) {
            return false;
        }
        foreach ($read as $index => $leaf) {
            $held = $tree[$index]->children();
            $heldCount = count($held);
            $at = 0;
            foreach ($leaf->children() as $node) {
                if ($node->kind === NodeType::Text || $node->isBreak()) {
                    continue;
                }
                while ($at < $heldCount && !Compare::treesEqual($held[$at], $node)) {
                    $at++;
                }
                if ($at++ === $heldCount) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function leafBlocks(array $nodes): array
    {
        $leaves = [];
        $pending = array_reverse($nodes);
        while (($node = array_pop($pending)) !== null) {
            if (Compare::isInlineParent($node)) {
                $leaves[] = $node;
            } else {
                array_push($pending, ...array_reverse($node->children()));
            }
        }

        return $leaves;
    }

    /**
     * C2-W-125, case eight: the trials of a round that escaped an early note closer read the note it undoes.
     */
    public function dropEarlyTrials(): void
    {
        if (!$this->c->earlyCloser) {
            return;
        }
        foreach ($this->c->trials as $trial) {
            $place = array_search($trial, $this->c->escapes, true);
            if ($place !== false) {
                array_splice($this->c->escapes, $place, 1);
            }
            unset($this->c->marks[spl_object_id($trial->node)][$trial->at]);
        }
        $this->c->trials = [];
    }

    /**
     * C2-W-075: a reference whose recorded text did not read back is written from the tree, and so is each reference of
     * the group recorded with the same text.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function extendForms(WriterState $w, array $group): void
    {
        $texts = [];
        foreach ($this->c->forms as $node) {
            $raw = $w->recordedRaw($node);
            if ($raw !== null) {
                $texts[$raw] = true;
            }
        }
        if ($texts === []) {
            return;
        }
        $asked = [];
        foreach ($this->c->forms as $node) {
            $asked[spl_object_id($node)] = true;
        }
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            $raw = isset($asked[spl_object_id($node)]) || ($w->forms[spl_object_id($node)] ?? 0) > 0 ? null : $w->recordedRaw($node);
            if ($raw !== null && isset($texts[$raw])) {
                $this->c->forms[] = $node;
                $asked[spl_object_id($node)] = true;
            }
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }
    }
}
