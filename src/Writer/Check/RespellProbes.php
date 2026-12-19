<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * A cohesive part of the respell check.
 *
 * @internal
 */
trait RespellProbes
{
    /**
     * The writer of a probe of the inlines `expected`: its own attempts, losses and escapes. Only the escapes of the
     * probed text nodes are read, so only those are copied.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     */
    private function probeWriter(array $expected): WriterState
    {
        $w = clone $this->c->w;
        $w->escapes = [];
        $w->escaped = [];
        foreach ($expected as $node) {
            foreach ($node->kind === NodeType::Text ? [$node] : Compare::textsBelow($node) as $text) {
                $own = $this->c->w->escapes[spl_object_id($text)] ?? null;
                if ($own !== null) {
                    $w->escapes[spl_object_id($text)] = $own;
                    $w->escaped[spl_object_id($text)] = $text;
                }
            }
            if ($w->linkFallback && $node->kind !== NodeType::Text) {
                self::pairLinkLone($w, $node);
            }
        }
        $w->attempts = [];

        return $w;
    }

    /**
     * C2-A-175: link text in ruby pair text keeps no escape of the writer in a probe, but carve-js places the lone link
     * brackets again on each write of the link while the link fallback is on.
     */
    private static function pairLinkLone(WriterState $w, Node $node): void
    {
        $below = [];
        foreach (Compare::textsBelow($node) as $text) {
            $below[spl_object_id($text)] = true;
        }
        foreach (Compare::textsBelow($node, true) as $text) {
            $id = spl_object_id($text);
            $lone = $w->linkLone[$id] ?? [];
            if (isset($below[$id]) || $lone === []) {
                continue;
            }
            $merged = array_values(array_unique([...$w->escapes[$id] ?? [], ...$lone]));
            sort($merged);
            $w->escapes[$id] = $merged;
            $w->escaped[$id] = $text;
        }
    }

    /**
     * C2-W-088 on the inlines `expected` of `e` written and parsed on their own. Null where the inlines do not read as
     * one paragraph, which tells nothing; otherwise whether an escape was asked for. A probe is made once for each
     * state it reads (`probeKey`) and replayed after.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param string $site
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function probeEscapes(Node $e, array $expected, int $flags, string $site, Closure $takes): ?bool
    {
        $c = $this->c;
        $key = $this->probeKey($e, $expected, $flags, $site);
        $known = $c->w->shared->probes[$key] ?? null;
        if ($known !== null) {
            foreach ($known['taken'] as [$node, $at]) {
                $this->c->compare()->escapeAt($node, $at);
            }
            foreach ($known['leads'] as [$node, $at]) {
                $this->markLead($node, $at);
            }

            return $known['found'];
        }
        $before = count($c->escapes);
        $found = $this->runProbe($e, $expected, $flags, $takes);
        $taken = array_slice($c->escapes, $before);
        // A probe cut short by the limit is not kept: its group is refused (C2-W-133).
        if (!$c->w->exhausted()) {
            $c->w->shared->probes[$key] = [
                'found' => $found,
                'taken' => array_map(static fn (Escape $escape): array => [$escape->node, $escape->at], $taken),
                'leads' => array_values(array_map(
                    static fn (Escape $escape): array => [$escape->node, $escape->at],
                    array_filter($taken, static fn (Escape $escape): bool => Check::has($c->leadTrials, $escape)),
                )),
            ];
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function runProbe(Node $e, array $expected, int $flags, Closure $takes): ?bool
    {
        $w = $this->probeWriter($expected);
        try {
            return $this->probeRounds($w, $e, $expected, $flags, $takes);
        } finally {
            // carve-js spreads the writer into the probe, so the forms a probe write decides are the writer's own.
            $this->c->w->forms = $w->forms;
            $this->c->w->glued = $w->glued;
            $this->c->w->bracedAnyway = $w->bracedAnyway;
            $this->c->w->linkPlaced = $w->linkPlaced;
            $this->c->w->lossLog = $w->lossLog;
            $this->c->w->refusals = $w->refusals;
            $this->c->w->starts = $w->starts;
            $this->c->w->raws = $w->raws;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function probeRounds(WriterState $w, Node $e, array $expected, int $flags, Closure $takes): ?bool
    {
        $found = false;
        $chains = [];
        for ($round = 0; $round < self::MAX_PROBE_ROUNDS; $round++) {
            // C2-W-133: past the repair limit the group is refused after this round, so nothing more is probed.
            if ($this->c->w->exhausted()) {
                return $found;
            }
            $pure = false;
            $taken = $this->probeRound($w, $e, $expected, $flags, $takes, $pure);
            // A first parse that is no paragraph, or that differs where no escape helps, tells nothing.
            if ($taken === null) {
                return $round === 0 ? null : $found;
            }
            if ($taken === []) {
                return $found;
            }
            $found = true;
            self::addProbeEscapes($w, $taken);
            [$chains, $skipped] = $this->advanceProbeChain(
                $w,
                $e,
                $expected,
                $flags,
                $takes,
                $pure === true ? $taken[0] : null,
                $chains,
                self::MAX_PROBE_ROUNDS - $round - 1,
            );
            $round += $skipped;
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $taken
     */
    private static function addProbeEscapes(WriterState $w, array $taken): void
    {
        $added = [];
        foreach ($taken as $escape) {
            $id = spl_object_id($escape->node);
            $added[$id] ??= $w->escapes[$id] ?? [];
            $added[$id][] = $escape->at;
            $w->escaped[$id] = $escape->node;
        }
        foreach ($added as $id => $offsets) {
            sort($offsets);
            $w->escapes[$id] = $offsets;
        }
    }

    private static function sameEscape(?Escape $a, Escape $b): bool
    {
        return $a !== null && $a->node === $b->node && $a->at === $b->at;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param \MarkupCarve\Carve\Writer\Check\Escape|null $only
     * @param \Closure $takes
     * @param int $flags
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Escape>> $chains
     * @param int $remaining
     *
     * @return array{list<list<\MarkupCarve\Carve\Writer\Check\Escape>>, int}
     */
    private function advanceProbeChain(
        WriterState $w,
        Node $e,
        array $expected,
        int $flags,
        Closure $takes,
        ?Escape $only,
        array $chains,
        int $remaining,
    ): array {
        if ($only === null || ($only->node->value ?? '')[$only->at] !== Atom::OPEN) {
            return [[], 0];
        }
        foreach ($chains as $index => $chain) {
            if (!self::sameEscape($chain[0] ?? null, $only)) {
                continue;
            }
            $candidates = $index === 0 ? Chain::openersBefore($w, $expected, $only)
                : self::forwardProbeOpeners($w, $expected, $only);
            $skipped = $this->batchProbeBrackets($w, $e, $expected, $flags, $takes, $candidates, $remaining);
            if ($skipped > 0) {
                return [[], $skipped];
            }

            break;
        }

        return [[Chain::openersBefore($w, $expected, $only), self::forwardProbeOpeners($w, $expected, $only)], 0];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private static function forwardProbeOpeners(WriterState $w, array $expected, Escape $escape): array
    {
        $from = array_search($escape->node, $expected, true);
        if ($from === false || $escape->node->value !== Atom::OPEN) {
            return [];
        }
        $openers = [];
        for ($at = $from + 1, $count = count($expected); $at < $count; $at++) {
            $next = $expected[$at];
            if ($next->kind === NodeType::Code) {
                continue;
            }
            if ($next->kind !== NodeType::Text || $next->value !== Atom::OPEN) {
                break;
            }
            if (!in_array(0, $w->escapesOf($next), true)) {
                $openers[] = new Escape($next, 0);
            }
        }

        return $openers;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param \Closure $takes
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $remaining
     */
    private function batchProbeBrackets(
        WriterState $w,
        Node $e,
        array $expected,
        int $flags,
        Closure $takes,
        array $candidates,
        int $remaining,
    ): int {
        if ($remaining < 3 || $this->c->leadTrials !== [] || self::hasNonAtom($expected)) {
            return 0;
        }
        for ($size = min($remaining - 1, count($candidates) - 1); $size >= 2; $size >>= 1) {
            $attempt = $this->trialProbeBatch($w, $expected, $flags, $candidates, $size);
            if ($attempt === null || $this->c->w->shared->chars + $attempt[2] > $this->c->w->shared->limit) {
                continue;
            }
            [$trial, $probe, $charged] = $attempt;
            $pure = false;
            $next = $trial->respell()->probeRound($probe, $e, $expected, $flags, $takes, $pure);
            if (!$this->batchProbeMatches($trial, $next, $candidates[$size], $pure === true)) {
                continue;
            }
            foreach (array_slice($candidates, 0, $size + 1) as $escape) {
                $this->c->compare()->escapeAt($escape->node, $escape->at);
                self::addProbeEscapes($w, [$escape]);
            }
            $this->c->w->shared->parses += $size + 1;
            $this->c->w->shared->chars += $charged;
            if ($this->c->w->pass !== null) {
                $this->c->w->pass->skipped[0] += $size + 1;
                $this->c->w->pass->skipped[1] += $charged;
            }

            return $size + 1;
        }

        return 0;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     */
    private static function hasNonAtom(array $expected): bool
    {
        foreach ($expected as $node) {
            if ($node->kind !== NodeType::Text && $node->kind !== NodeType::Code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $trial
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape>|null $next
     * @param bool $pure
     * @param \MarkupCarve\Carve\Writer\Check\Escape $target
     */
    private function batchProbeMatches(Check $trial, ?array $next, Escape $target, bool $pure): bool
    {
        return $pure && $next !== null && count($next) === 1 && self::sameEscape($next[0], $target)
            && count($trial->leadTrials) === count($this->c->leadTrials);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\Check, \MarkupCarve\Carve\Writer\Check\WriterState, int}|null
     */
    private function trialProbeBatch(
        WriterState $w,
        array $expected,
        int $flags,
        array $candidates,
        int $size,
    ): ?array {
        $parent = self::isolatedProbeWriter($this->c->w);
        $parentCheck = clone $this->c;
        $parentCheck->w = $parent;
        $probe = $parentCheck->respell()->probeWriter($expected);
        $probe->escapes = $w->escapes;
        $probe->escaped = $w->escaped;
        $trial = clone $parentCheck;
        if (self::singleBracketCandidates($candidates, $size)) {
            $charged = $this->fastProbeCharge($trial, $probe, $expected, $flags, $candidates, $size);
            if ($charged !== false) {
                return $charged === null ? null : [$trial, $probe, $charged];
            }
        }
        $charged = $this->countProbeSources($trial, $probe, $expected, $flags, $candidates, $size);

        return $charged === null ? null : [$trial, $probe, $charged];
    }

    public static function isolatedProbeWriter(WriterState $w): WriterState
    {
        $isolated = clone $w;
        $isolated->shared = new Shared();
        $isolated->shared->probes = $w->shared->probes;
        $isolated->shared->nodeIds = $w->shared->nodeIds;
        $isolated->shared->standIns = $w->shared->standIns;
        $isolated->shared->contentKeys = $w->shared->contentKeys;
        $isolated->pass = null;

        return $isolated;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     */
    private static function singleBracketCandidates(array $candidates, int $size): bool
    {
        foreach (array_slice($candidates, 0, $size) as $escape) {
            if ($escape->node->value !== Atom::OPEN || $escape->at !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $trial
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $probe
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     *
     * @return int|false|null False requests the ordinary count; null rejects the trial.
     */
    private function fastProbeCharge(
        Check $trial,
        WriterState $probe,
        array $expected,
        int $flags,
        array $candidates,
        int $size,
    ): int|false|null {
        $first = $probe->spell->inlines($probe, $expected, $flags) . "\n";
        foreach (array_keys($this->c->w->shared->parseCache->trees) as $source) {
            if (strlen($source) >= strlen($first) && strlen($source) <= strlen($first) + $size) {
                return false;
            }
        }
        foreach (array_slice($candidates, 0, $size) as $escape) {
            if (!$trial->compare()->escapeAt($escape->node, $escape->at)) {
                return null;
            }
            self::addProbeEscapes($probe, [$escape]);
        }
        if (strlen($probe->spell->inlines($probe, $expected, $flags) . "\n") !== strlen($first) + $size) {
            return null;
        }

        return ($size + 1) * strlen($first) + intdiv($size * ($size + 1), 2);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $trial
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $probe
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     */
    private function countProbeSources(
        Check $trial,
        WriterState $probe,
        array $expected,
        int $flags,
        array $candidates,
        int $size,
    ): ?int {
        $charged = 0;
        for ($at = 0; $at <= $size; $at++) {
            $source = $probe->spell->inlines($probe, $expected, $flags) . "\n";
            if (strlen($source) <= 8192 && array_key_exists($source, $this->c->w->shared->parseCache->trees)) {
                return null;
            }
            $charged += strlen($source);
            if ($at === $size) {
                break;
            }
            $escape = $candidates[$at];
            if (!$trial->compare()->escapeAt($escape->node, $escape->at)) {
                return null;
            }
            self::addProbeEscapes($probe, [$escape]);
        }

        return $charged;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $probe
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $taken
     */
    private function pureProbeStep(Check $probe, array $taken): bool
    {
        return count($taken) === 1 && count($probe->escapes) === 1 && $probe->forms === []
            && $probe->retracted === [] && $probe->trials === [] && $probe->losses === []
            && !$probe->misaligned && count($probe->constructs) === 1 && $this->c->leadTrials === [];
    }

    /**
     * One round of a probe: the escapes it takes over into `c`, or null where its parse tells nothing.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     * @param bool|null $pure
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    private function probeRound(
        WriterState $w,
        Node $e,
        array $expected,
        int $flags,
        Closure $takes,
        ?bool &$pure = null,
    ): ?array {
        $source = $w->spell->inlines($w, $expected, $flags) . "\n";
        $parsed = Compare::parseChunk($this->c->w, $source)->children();
        $block = $parsed[0] ?? null;
        if (count($parsed) !== 1 || $block?->kind !== NodeType::Paragraph) {
            return null;
        }
        $probe = new Check($w);
        $formsAround = $this->c->formsAround || !self::unformable($e, $this->c->flags);
        foreach ($this->c->around as [$list, $at, $around]) {
            $formsAround = $formsAround || !self::unformable($list[$at], $around);
        }
        $probe->formsAround = $formsAround;
        $probe->flags = $flags;
        $probe->source = $source;
        if ($e->kind === NodeType::InlineFootnote && !$this->c->compare()->readsBracketConstruct($e)) {
            $probe->note = $e;
        }
        $probe->compare()->compareInlines($expected, $block->children(), $e);
        // C2-W-125, case five: the lone brackets of such a note keep it open in its context.
        if ($probe->note !== null) {
            $before = count($probe->escapes);
            $probe->respell()->escapeUnclosedOpeners($probe->note);
            foreach (array_slice($probe->escapes, $before) as $escape) {
                Check::add($probe->closers, $escape);
            }
        }
        // C2-W-088: a probe round escapes every opener of each kind its parse reports (kind rounds, write-kinds.ts).
        // A closer that ended a node early is no reported construct: its backslash is C2-W-125's and gives no kind.
        if ($w->kindRounds) {
            $leaf = [Node::of(NodeType::Paragraph, $expected)];
            $probe->kinds()->escapeKinds($leaf, $probe->closers + $probe->readOn);
            $probe->kinds()->escapePartnerClosers($leaf);
        }
        $probe->compare()->extendChains();
        $taken = [];
        foreach ($probe->escapes as $escape) {
            if ($takes($escape->node, $escape->at) && $this->c->compare()->escapeAt($escape->node, $escape->at)) {
                $taken[] = $this->c->last();
                if (Check::has($probe->leadTrials, $escape)) {
                    $this->markLead($escape->node, $escape->at);
                }
            }
        }

        if ($pure !== null) {
            $pure = $this->pureProbeStep($probe, $taken);
        }

        return $taken === [] && $probe->losses !== [] ? null : $taken;
    }

    /**
     * Marks the escape `[node, at]` that `c` holds as a content-start trial, which the round tests in its context.
     */
    private function markLead(Node $node, int $at): void
    {
        foreach ($this->c->escapes as $escape) {
            if ($escape->node === $node && $escape->at === $at) {
                Check::add($this->c->leadTrials, $escape);

                return;
            }
        }
    }
}
