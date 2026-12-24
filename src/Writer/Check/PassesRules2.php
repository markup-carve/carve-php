<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * @internal
 */
trait PassesRules2
{
    /**
     * C2-W-003: each prunable backslash of the written group that the group reads back without is taken out of the
     * lines: many per parse where `PruneRounds` settles them, then in order (carve-js `pruneGroupEscapes`).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function pruneGroupEscapes(array $group, bool $first): void
    {
        $source = $this->w->roundState()->source($first);
        $batch = $this->pruneBatch($group, $source);
        if ($batch !== null) {
            $source = $batch->source;
            $this->w->parsed = $batch->parsed ?? $this->w->parsed;
        }
        $source = $this->pruneInOrder($group, $source, $batch->kept ?? []);
        // C2-W-099: a repair for a different construct can leave a hyphen run with more escapes than its canonical
        // every-second-hyphen form. Three hyphens retain the thematic-break-safe spelling. Keep the compact form only
        // when the entire group still reads back unchanged.
        $canonical = preg_replace_callback(
            '/(?<!\\\\)(?:\\\\?-){4,}/',
            static function (array $match): string {
                $length = substr_count($match[0], '-');

                return str_repeat('-\\-', intdiv($length, 2)) . ($length % 2 === 1 ? '-' : '');
            },
            $source,
        );
        if ($canonical !== null && $canonical !== $source && !$this->w->exhausted()) {
            $parsed = Compare::parseChunk($this->w, $canonical);
            if (self::matchesGroup($parsed->children(), $group)) {
                $source = $canonical;
                $this->w->parsed = $parsed;
            }
        }
        $lines = substr($source, $first ? 0 : 1, -1);
        $this->w->lines = explode("\n", $lines);
    }

    /**
     * C2-W-003: the source without each prunable backslash the group reads back without, from left to right. Behind one
     * that goes, the next ones are tried together, twice as many each time; a failed try goes back to a single one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     * @param array<int, true> $kept The offsets of backslashes that are known to stay.
     */
    private function pruneInOrder(array $group, string $source, array $kept): string
    {
        $from = 0;
        $pruned = 0;
        $size = 1;
        while (!$this->w->exhausted()) {
            $drop = $this->prunableFrom($source, $from, $size, $kept, $pruned);
            if ($drop === []) {
                break;
            }
            $candidate = PruneRounds::without($source, $drop);
            $parsed = Compare::parseChunk($this->w, $candidate);
            $count = count($drop);
            if (self::matchesGroup($parsed->children(), $group)) {
                $source = $candidate;
                $this->w->parsed = $parsed;
                $from = $drop[$count - 1] - $count + 1;
                $pruned += $count;
                $size = $count * 2;
            } else {
                $from = $count > 1 ? $drop[0] : $drop[0] + 1;
                $size = 1;
            }
        }

        return $source;
    }

    /**
     * The first `size` prunable backslashes of the source from `from` on.
     *
     * @param string $source
     * @param int $from
     * @param int $size
     * @param array<int, true> $kept
     * @param int $pruned The backslashes taken out before `from` since `kept` was set.
     *
     * @return list<int>
     */
    private function prunableFrom(string $source, int $from, int $size, array $kept, int $pruned): array
    {
        $found = [];
        for ($at = strpos($source, Atom::ESCAPE, $from); $at !== false; $at = strpos($source, Atom::ESCAPE, $at + 1)) {
            if (!isset($kept[$at + $pruned]) && $this->prunable($source, $at)) {
                $found[] = $at;
                if (count($found) === $size) {
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The group source after the rounds of `PruneRounds`, or null where they do not apply.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     */
    private function pruneBatch(array $group, string $source): ?PrunedSource
    {
        $candidates = $this->prunableFrom($source, 0, PHP_INT_MAX, [], 0);
        if (
            count($candidates) < 2 || $this->w->exhausted()
            || !self::matchesGroup(Compare::parseChunk($this->w, $source)->children(), $group)
        ) {
            return null;
        }

        return (new PruneRounds($this->w, $group, $source))->prune($candidates);
    }

    private function prunable(string $source, int $at): bool
    {
        // C2-W-125, case two: a backslash directly behind a quote mark is the escape of the neighbor that decides its direction.
        $quoted = $at > 0 && isset(Atom::QUOTE_MARKS[$source[$at - 1]]);

        return !$quoted && !$this->reportedBraceEscape($source, $at) && $this->prunableOpener($source, $at);
    }

    /**
     * A backslash placed by a reported brace kind stays even when removing it would still read back.
     */
    private function reportedBraceEscape(string $source, int $at): bool
    {
        if (($source[$at + 1] ?? '') !== Marks::LBRACE) {
            return false;
        }
        $kinds = $this->w->shared->reportedBraceKinds;

        return isset($kinds['{']) || isset($kinds['{' . ($source[$at + 2] ?? '')]);
    }

    /**
     * The backslashes the prune may take out (carve-js `prunableOpener`). Not ported yet, so kept: a `\*` behind a
     * break, a `\^` in link text, a `\[^]` and a `{#` brace beside an escaped hyphen.
     */
    private function prunableOpener(string $source, int $at): bool
    {
        $next = $source[$at + 1] ?? '';
        // C2-W-125, case five: behind a text `^[` whose caret pairs are ordinary brackets, link text can start with a
        // bare caret.
        if ($next === Atom::CARET) {
            return ($at > 0 ? ($source[$at - 1] ?? '') : '') === Atom::OPEN && !self::isNoteBracket($source, $at - 1)
                && $this->behindNoteOpener($source, $at);
        }
        if ($next === Atom::OPEN) {
            return self::prunableBracket($source, $at);
        }
        if ($next !== Marks::LBRACE) {
            return false;
        }
        $mark = $source[$at + 2] ?? '';
        if (isset(Tables::BARE_DELIMITERS[$mark])) {
            return !$this->opensBarePair($at);
        }
        if ($mark !== Marks::EDITORIAL) {
            return false;
        }
        $close = strpos($source, Marks::RBRACE, $at + 3);
        $dash = strpos($source, '\\-', $at + 3);

        return $close !== false && ($dash === false || $dash > $close);
    }

    private static function prunableBracket(string $source, int $at): bool
    {
        if (substr($source, $at + 2, 4) !== '----') {
            return false;
        }
        if (($at > 0 ? ($source[$at - 1] ?? '') : '') !== Atom::CARET) {
            return true;
        }
        $close = strpos($source, Atom::CLOSE, $at + 2);
        $lineEnd = strpos($source, "\n", $at + 2);

        return $close === false || ($lineEnd !== false && $close > $lineEnd);
    }

    /**
     * Whether the bracket at `at` follows a caret, with or without a backslash between them.
     */
    private static function isNoteBracket(string $source, int $at): bool
    {
        $before = substr($source, max(0, $at - 2), min(2, $at));

        return str_ends_with($before, Atom::CARET) || $before === '^\\';
    }

    /**
     * Whether the offset `at` stands inside the brackets of a `^[` on its line, its backslashes read as text. The
     * offsets of the last line asked are kept, as the prune asks for each backslash of it.
     */
    private function behindNoteOpener(string $source, int $at): bool
    {
        $found = $at === 0 ? false : strrpos($source, "\n", $at - strlen($source));
        $lineStart = $found === false ? 0 : $found + 1;
        if ($this->w->noteSpans === null || $this->w->noteSpans[0] !== $source || $this->w->noteSpans[1] !== $lineStart) {
            $this->w->noteSpans = [$source, $lineStart, self::noteSpans($source, $lineStart)];
        }

        return isset($this->w->noteSpans[2][$at]);
    }

    /**
     * @return array<int, true>
     */
    private static function noteSpans(string $source, int $lineStart): array
    {
        $inside = [];
        $open = [];
        $notes = 0;
        for ($at = $lineStart, $n = strlen($source); $at < $n && $source[$at] !== "\n"; $at++) {
            if ($notes > 0) {
                $inside[$at] = true;
            }
            if ($source[$at] === Atom::OPEN) {
                $note = self::isNoteBracket($source, $at);
                $open[] = $note;
                $notes += $note ? 1 : 0;
            } elseif (
                $source[$at] === Atom::CLOSE && ($at > 0 ? ($source[$at - 1] ?? '')
                : '') !== Atom::ESCAPE && array_pop($open) === true
            ) {
                $notes--;
            }
        }

        return $inside;
    }

    /**
     * Whether the parse opens a bare emphasis or strong at the mark behind the `\{` at `at`. Without the backslash `{`
     * and the mark read as one braced opener, so that pair cannot form and the backslash stays (C2-I-057).
     */
    private function opensBarePair(int $at): bool
    {
        $pending = $this->w->parsed?->children() ?? [];
        while (($node = array_pop($pending)) !== null) {
            if (($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) && $node->start === $at + 2) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function matchesGroup(array $parsed, array $group): bool
    {
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $at => $node) {
            if (!Compare::treesEqual($node, $group[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-A-175: a ruby or small caps has no spelling, so its loss alone is no sign of a pass that failed, where the group
     * reads back as its tree with each such node read as its content.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $reported
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed
     * @param \MarkupCarve\Carve\Writer\Check\Compare|null $projection
     */
    private function onlyUnspelledLost(array $group, bool $first, int $reported, ?Node $parsed = null, ?Compare $projection = null): bool
    {
        foreach (array_slice($this->w->lossLog, $reported) as [$node]) {
            if (!Compare::hasNoSpelling($this->w, $node)) {
                return false;
            }
        }
        $parsed ??= Compare::parseChunk($this->w, $this->w->roundState()->source($first && !$this->w->blankFirst));
        $blocks = $parsed->children();
        if (count($blocks) !== count($group)) {
            return false;
        }
        foreach ($blocks as $index => $block) {
            $read = Compare::withLostContentRead($this->w, $group[$index], $projection);
            if (($read === null ? $group[$index]->print() : TreeEquality::fingerprint($read)) !== $block->print()) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-075 (carve#6813): a pass settles the group where it reports no loss.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $reported
     * @param bool $first
     */
    private function passSettled(array $group, bool $first, int $reported): bool
    {
        if ($this->w->exhausted()) {
            return false;
        }
        if (count($this->w->lossLog) === $reported) {
            return true;
        }
        if ($this->onlyUnspelledLost($group, $first, $reported)) {
            return true;
        }
        if ($this->w->verbatimGroupWriter === null || !$this->onlyKeysLost($reported)) {
            return false;
        }
        $trial = clone $this->w;
        $trial->groupWriter = $this->w->verbatimGroupWriter;
        $trial->lines = [];
        $trial->starts = [];
        $trial->writeGroup($group);
        $parsed = Compare::parseChunk($trial, $trial->roundState()->source($first && !$this->w->blankFirst));
        if ($trial->exhausted() || !self::matchesGroup($parsed->children(), $group)) {
            return false;
        }
        $this->w->lines = $trial->lines;
        $this->w->starts = $trial->starts;
        $this->w->groupCandidate = $trial->groupCandidate;
        $this->w->groupFragments = $trial->groupFragments;
        $this->w->groupBare = $trial->groupBare;
        $this->w->rollBackLosses($reported);

        return true;
    }

    private function onlyKeysLost(int $reported): bool
    {
        foreach (array_slice($this->w->lossLog, $reported) as [, $field]) {
            if ($field !== 'key') {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-133: the repair state of the group, including the attempts that can change its next round. A node without
     * escapes, form, attempt or loss adds nothing (carve-js `repairKey`).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes The nodes of the group (carve-js `groupNodes`).
     */
    private function repairKey(array $nodes): string
    {
        $states = '';
        foreach ($nodes as $node) {
            $id = spl_object_id($node);
            $escapes = $node->kind === NodeType::Text ? ($this->w->escapes[$id] ?? null) : null;
            $form = $this->w->forms[$id] ?? null;
            $attempt = $this->w->attempts[$id] ?? null;
            $lost = isset($this->w->lost[$id]);
            if ($escapes === null && $form === null && $attempt === null && !$lost) {
                continue;
            }
            $tried = '';
            foreach ($attempt->escapes ?? [] as $escape) {
                $tried .= spl_object_id($escape->node) . ".{$escape->at},";
            }
            $states .= $id . ':' . ($escapes === null ? '-' : implode(',', $escapes)) . ':' . ($form ?? '-') . ':'
                . ($attempt->step ?? '-') . ":{$tried}:" . ($lost ? 1 : 0) . ';';
        }

        return json_encode([$this->w->lines, $this->w->blankFirst, count($this->w->lossLog)]) . $states;
    }

    /**
     * The nodes of `group`, each once (carve-js `groupNodes`).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function groupNodes(array $group): array
    {
        $nodes = [];
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            $nodes[] = $node;
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }

        return $nodes;
    }

    private function dropLinkFallback(): void
    {
        $w = $this->w;
        foreach ($w->linkPlaced as $id => $placed) {
            if (isset($w->escapes[$id])) {
                $w->escapes[$id] = array_values(array_filter($w->escapes[$id], static fn (int $at): bool => !isset($placed[$at])));
            }
        }
        $this->w->linkPlaced = [];
    }

    private function resetLines(): void
    {
        foreach (array_keys($this->w->glued) as $id) {
            if (($this->w->forms[$id] ?? 0) === 1) {
                unset($this->w->forms[$id]);
            }
        }
        $this->w->glued = [];
        $this->w->lines = [];
        $this->w->starts = [];
    }

    private function save(): GroupSnapshot
    {
        return new GroupSnapshot(
            $this->w->lines,
            $this->w->escapes,
            $this->w->escaped,
            $this->w->forms,
            $this->w->glued,
            $this->w->bracedAnyway,
            self::copyAttempts($this->w->attempts),
            $this->w->blankFirst,
            count($this->w->lossLog),
            $this->w->parsed,
        );
    }

    private function restore(GroupSnapshot $saved): void
    {
        $this->w->lines = $saved->lines;
        $this->w->escapes = $saved->escapes;
        $this->w->escaped = $saved->escaped;
        $this->w->forms = $saved->forms;
        $this->w->glued = $saved->glued;
        $this->w->bracedAnyway = $saved->bracedAnyway;
        $this->w->attempts = self::copyAttempts($saved->attempts);
        $this->w->blankFirst = $saved->blankFirst;
        $this->w->rollBackLosses($saved->losses);
        $this->w->parsed = $saved->parsed;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Attempt> $attempts
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Attempt>
     */
    private static function copyAttempts(array $attempts): array
    {
        $copy = [];
        foreach ($attempts as $id => $attempt) {
            $copy[$id] = new Attempt($attempt->step, $attempt->escapes, $attempt->node);
        }

        return $copy;
    }
}
