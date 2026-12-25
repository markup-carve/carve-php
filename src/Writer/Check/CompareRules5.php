<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait CompareRules5
{
    /**
     * @var array<string, array<string, true>> The node types `plainBreaks()` counts and the fields each may carry besides
     *   its type and position.
     */
    private const PLAIN_BREAK_FIELDS = [
        'text' => ['value' => true],
        'smart_punctuation' => ['kind' => true, 'source' => true, 'glyph' => true],
        'soft_break' => [],
        'hard_break' => [],
        'strong' => [],
        'emphasis' => [],
        'link' => ['href' => true, 'tooltip' => true, 'key' => true, 'targetKind' => true, 'refForm' => true],
    ];

    /**
     * Loses the siblings from the cursor on whose spelling starts before `end`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $end
     * @param \MarkupCarve\Carve\Writer\Check\Taken $taken
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function loseBefore(array $es, Cursor $at, Taken $taken, int $end): void
    {
        $esCount = count($es);
        while ($taken->offset < $end && $at->i < $esCount && !$es[$at->i]->isBreak()) {
            $to = self::gluedEnd($es, $at->i);
            $taken->spelled = $this->spelling(array_slice($es, $at->i, $to - $at->i));
            $taken->start = $taken->offset;
            $taken->offset += strlen($taken->spelled);
            for (; $at->i < $to; $at->i++) {
                $this->c->losses[] = [$es[$at->i], $es[$at->i]->kind === NodeType::Text ? 'value' : null];
            }
        }
    }

    /**
     * C2-W-112: the end of the part that starts at `from`, where code spans glued to each other are written as one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $from
     */
    private static function gluedEnd(array $es, int $from): int
    {
        $to = $from + 1;
        while (self::joinsNextCode($es, $to - 1)) {
            $to++;
        }

        return $to;
    }

    /**
     * carve-js `joinsNextCode` (write-inline.ts): a code span without attributes glued to the next code span.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $at
     */
    public static function joinsNextCode(array $nodes, int $at): bool
    {
        $node = $nodes[$at] ?? null;

        return $node?->kind === NodeType::Code && $node->field('attrs') === null && ($nodes[$at + 1] ?? null)?->kind === NodeType::Code;
    }

    /**
     * The parsed text `text` starts with `tail`, the end of a lost node; the comparison goes on behind it.
     */
    private static function stepIntoLeftover(Cursor $at, Node $text, string $tail, int $offset): bool
    {
        if (!str_starts_with($text->value ?? '', $tail)) {
            return false;
        }
        // The next sibling starts where the lost one ends, inside the parsed text.
        $at->anchor = $at->i;
        $at->anchorByte = $offset;
        $at->aj = strlen($tail);
        if ($at->aj === strlen($text->value ?? '')) {
            $at->j++;
            $at->aj = 0;
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $actual
     * @param \MarkupCarve\Carve\Writer\Check\Node $expected
     * @param int $at
     */
    private function repairCommentCloser(array $es, int $at, Node $expected, Node $actual): void
    {
        if ($expected->kind !== NodeType::Comment || $actual->kind !== NodeType::Comment || $expected->field('form') !== 'line') {
            return;
        }
        $want = $expected->value ?? '';
        $have = $actual->value ?? '';
        if (!str_contains($want, Atom::CLOSE) && str_contains($have, Atom::CLOSE)) {
            if (!$this->repairBracketBeforeComment($es, $at)) {
                $this->repairBraceBeforeComment($es, $at);
            }

            return;
        }
        if (!str_contains($want, Atom::CLOSE) || str_contains($have, Atom::CLOSE)) {
            return;
        }
        $before = $es[$at - 1] ?? null;
        if ($before?->kind !== NodeType::Text) {
            return;
        }
        foreach (self::bracketsBeforeComment($before->value ?? '') as $bracket) {
            if ($this->escapeAt($before, $bracket)) {
                return;
            }
        }
    }

    /**
     * The adjacent open braces remain text when the final bracket or caret keeps the comment inside its bracket.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $at
     */
    private function repairBracketBeforeComment(array $es, int $at): bool
    {
        $before = $es[$at - 1] ?? null;
        $value = $before->value ?? '';
        if ($before?->kind !== NodeType::Text || !str_contains($value, '[{*{*')) {
            return false;
        }
        $open = strrpos($value, Atom::OPEN);
        if (str_contains(substr($value, $open === false ? 0 : $open), '{*')) {
            return false;
        }
        $last = strlen($value) - 1;

        return ($value[$last] === Atom::CLOSE || $value[$last] === Atom::CARET) && $this->escapeAt($before, $last);
    }

    /**
     * @return list<int>
     */
    private static function bracketsBeforeComment(string $value): array
    {
        $open = [];
        for ($index = 0, $length = strlen($value); $index < $length; $index++) {
            if ($value[$index] === Atom::OPEN) {
                $open[] = $index;
            } elseif ($value[$index] === Atom::CLOSE && $open !== []) {
                array_pop($open);
            }
        }

        return $open;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $at
     */
    private function repairBraceBeforeComment(array $es, int $at): void
    {
        for ($index = $at - 1; $index >= 0; $index--) {
            $node = $es[$index];
            if ($node->isBreak()) {
                return;
            }
            if ($node->kind !== NodeType::Text) {
                continue;
            }
            $value = $node->value ?? '';
            for ($brace = strlen($value) - 2; $brace >= 0; $brace--) {
                if (
                    $value[$brace] === Marks::LBRACE && str_contains(Position::UNCLOSED_MARKS, $value[$brace + 1])
                    && $this->escapeAt($node, $brace)
                ) {
                    return;
                }
            }
        }
    }

    /**
     * Notes the place of the cursor where both lists start a node there. A line break ends the line the offsets hold on.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function setAnchor(array $es, array $as, Cursor $at): void
    {
        if ($at->vi !== 0 || $at->aj !== 0) {
            return;
        }
        $start = ($as[$at->j] ?? null)?->start;
        if (($es[$at->i] ?? null)?->isBreak() === true) {
            $at->anchor = -1;
        } elseif ($start !== null) {
            $at->anchor = $at->i;
            $at->anchorByte = $start;
        }
    }

    /**
     * The first parsed node from `j` on that starts at `offset` or later.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param int $offset
     * @param int $j
     */
    private static function firstNodeFrom(array $as, int $j, int $offset): int
    {
        $asCount = count($as);
        while ($j < $asCount && ($as[$j]->start ?? -1) < $offset) {
            $j++;
        }

        return $j;
    }

    private static function resumeAt(Cursor $at, int $i, int $j): bool
    {
        $at->i = $i;
        $at->j = $j;
        $at->vi = 0;
        $at->aj = 0;

        return true;
    }

    /**
     * After the two lists could not be compared further: moves the cursor to the next node of the expected list at
     * whose start, on the same line, a node of the parse starts too (C2-W-091). False where there is no such place.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function resync(array $es, array $as, Cursor $at): bool
    {
        $failedEnd = ($as[$at->j] ?? null)?->end;
        if ($at->anchor < 0 || $failedEnd === null || ($as[$at->j]->start === null)) {
            return false;
        }
        $offset = $at->anchorByte;
        $j = $at->j;
        $esCount = count($es);
        for ($k = $at->anchor; $k < $esCount && !$es[$k]->isBreak(); $k++) {
            $j = self::firstNodeFrom($as, $j, $offset);
            if ($k > $at->i && $offset >= $failedEnd && ($as[$j] ?? null)?->start === $offset) {
                return self::resumeAt($at, $k, $j);
            }
            // The node alone, not as a list of one: a list places escapes for its end, which would land in the real writer.
            $node = $es[$k];
            $plainLength = $this->c->w->spell instanceof TreeSpell
                ? $this->c->w->spell->plainTextLength($this->c->w, $node, $this->c->flags) : null;
            if ($plainLength !== null) {
                $offset += $plainLength;

                continue;
            }
            $own = $this->c->w->spell instanceof TreeSpell
                ? $this->c->w->spell->inlineForResync($this->c->w, $node, $this->c->flags)
                : $this->c->w->spell->inline($this->c->w, $node, $this->c->flags);
            // A pair written alone can take braces it did not have between its neighbors.
            if (self::isPaired($node) && str_starts_with($own, Marks::LBRACE) && $this->spelledAt($offset, substr($own, 1, -1))) {
                $own = substr($own, 1, -1);
            }
            // Container prefixes on later lines would stand between the offsets.
            if (str_contains($own, "\n") && !$this->spelledAt($offset, $own)) {
                return false;
            }
            $offset += strlen($own);
        }

        return false;
    }

    private static function hasAuthoredTextFields(Node $node): bool
    {
        foreach (['lang', 'dir', 'metadata', 'attrs', 'data'] as $name) {
            if ($node->field($name) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A leading space or tab of supplied text can be lost at a paragraph start while the rest of the text joins the
     * next node in the read-back parse. Continue at the surviving suffix (C2-W-117).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function stepOverLostText(array $es, array $as, Cursor $at): bool
    {
        $expected = $es[$at->i] ?? null;
        $actual = $as[$at->j] ?? null;
        if ($expected?->kind !== NodeType::Text || $actual?->kind !== NodeType::Text || $at->vi !== 0) {
            return false;
        }
        $kept = ltrim($expected->value ?? '', " \t");
        if (strlen($kept) === strlen($expected->value ?? '') || substr($actual->value ?? '', $at->aj, strlen($kept)) !== $kept) {
            return false;
        }
        if (self::hasAuthoredTextFields($expected)) {
            $last = count($this->c->losses) - 1;
            if ($last >= 0 && $this->c->losses[$last][0] === $expected) {
                $this->c->losses[$last] = [$expected, ''];
            }
        }
        $at->i++;
        $at->aj += strlen($kept);
        if ($at->aj === strlen($actual->value ?? '')) {
            $at->j++;
            $at->aj = 0;
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private static function nextBreak(array $nodes, int $from): int
    {
        $nodesCount = count($nodes);
        for ($at = $from; $at < $nodesCount; $at++) {
            if ($nodes[$at]->isBreak()) {
                return $at;
            }
        }

        return count($nodes);
    }

    /**
     * The line ends in the spelling of `es` before `es[end]`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $end
     */
    private function writtenBreaks(array $es, int $end): int
    {
        $prior = $this->c->breakPrefix;
        // C2-W-010: a repair the comparison asks for changes no spelling before the next write, so the count stands.
        $state = [count($this->c->w->lost), count($this->c->w->escapes), count($this->c->w->forms)];
        $current = $prior !== null && $prior['head'] === ($es[0] ?? null) && $prior['length'] === count($es)
            && $prior['end'] <= $end && $prior['flags'] === $this->c->flags
            && ($prior['state'] === $state || ($prior['plain'] && $this->c->w->lost === [])) ? $prior : null;
        $breaks = $current['breaks'] ?? 0;
        $plain = $current['plain'] ?? true;
        for ($k = $current['end'] ?? 0; $k < $end; $k++) {
            $count = $this->plainBreaks($es[$k]);
            $plain = $plain && $count !== null;
            $breaks += $count ?? substr_count($this->c->w->spell->inline($this->c->w, $es[$k], $this->c->flags), "\n");
        }

        $this->c->breakPrefix = [
            'head' => $es[0] ?? null,
            'length' => count($es),
            'end' => $end,
            'breaks' => $breaks,
            'plain' => $plain,
            'state' => $state,
            'flags' => $this->c->flags,
        ];

        return $breaks;
    }

    /**
     * The line ends of a subtree whose spelling holds one per break and leaves the writer state as it is: text without
     * a line end, breaks, and smart punctuation, strong, emphasis and link nodes without attributes. Null for any other
     * subtree.
     */
    private function plainBreaks(Node $root): ?int
    {
        if (($this->c->flags & Spell::IN_CELL) !== 0 || $this->c->w->lost !== []) {
            return null;
        }
        $breaks = 0;
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            $fields = self::PLAIN_BREAK_FIELDS[$node->type] ?? null;
            if ($fields === null || !$this->plainFields($node, $fields)) {
                return null;
            }
            $breaks += $node->isBreak() ? 1 : 0;
            array_push($pending, ...$node->children());
        }

        return $breaks;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param array<string, true> $allowed
     */
    private function plainFields(Node $node, array $allowed): bool
    {
        foreach ($node->fieldMap() as $name => $value) {
            if ($name === 'type' || $name === 'pos') {
                continue;
            }
            if (!isset($allowed[$name]) || (is_string($value) && strpbrk($value, "\r\n") !== false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Moves the cursor behind a difference to where both lists can be compared again. False where there is no such place.
     * C2-W-125: behind a content that ended early a difference asks for nothing in this list. A round of the kind rescue
     * asks again where the lists align, so that one round repairs every place and the rounds do not grow with the
     * places (C2-W-088, carve#7899).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function resumeBehind(array $es, array $as, Cursor $at): bool
    {
        if (
            !$this->resync($es, $as, $at) && !$this->stepOverLostText($es, $as, $at)
            && !($this->c->rescueRound && $this->resyncRescueLine($es, $as, $at))
            && !$this->resyncNextConstructLine($es, $as, $at)
        ) {
            return false;
        }
        if ($this->c->rescueRound) {
            $this->c->cut = false;
        }

        return true;
    }

    /**
     * Goes on behind the first break of the list at whose written line the parse holds a break of the list too, so that
     * both start the same line again.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function resyncRescueLine(array $es, array $as, Cursor $at): bool
    {
        $first = $as[0]->line ?? null;
        $i = self::nextBreak($es, $at->i);
        $j = self::nextBreak($as, $at->j);
        while ($first !== null && isset($es[$i], $as[$j]) && $as[$j]->line !== null) {
            $ahead = $as[$j]->line - $first - ($this->writtenBreaks($es, $i) - $at->skippedBreaks);
            if ($ahead === 0 && $es[$i]->type === $as[$j]->type) {
                return self::resumeAt($at, $i + 1, $j + 1);
            }
            if ($ahead > 0) {
                $i = self::nextBreak($es, $i + 1);
            } else {
                $j = self::nextBreak($as, $j + 1);
            }
        }

        return false;
    }

    /**
     * A failed construct on one line cannot hide constructs on following lines of the same paragraph.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function resyncNextConstructLine(array $es, array $as, Cursor $at): bool
    {
        $i = self::nextBreak($es, $at->i + 1);
        $j = self::nextBreak($as, $at->j);
        if ($i === count($es) || $j === count($as) || $es[$i]->type !== $as[$j]->type) {
            return false;
        }
        $first = $as[0]->line ?? null;
        $actual = $as[$j]->line;
        // The line is read from the written spelling: the positions of the tree are those of its source.
        if ($first === null || $actual === null || $actual - $first !== $this->writtenBreaks($es, $i) - $at->skippedBreaks) {
            return false;
        }
        if ($this->c->changes() === 0) {
            for ($k = $at->i; $k < $i; $k++) {
                $this->c->losses[] = [$es[$k], null];
            }
        }

        return self::resumeAt($at, $i + 1, $j + 1);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    public function compareInlines(array $es, array $as, Node $owner): void
    {
        $outer = $this->c->owner;
        $this->c->owner = $owner;
        if ($this->c->rescueRound && !$this->c->inTitle && count($es) >= InlineList::LONG) {
            $this->c->longLists[spl_object_id($owner)] ??= new InlineList($owner, $es, $this->c->flags, $as);
        }
        $this->compareList($es, $as, $owner);
        $this->c->owner = $outer;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $written
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private function compareList(array $written, array $as, Node $owner): void
    {
        $c = $this->c;
        $es = $this->withLostContent($written);
        if ($es === $written) {
            $this->compareWritten($es, $as, $owner);

            return;
        }
        $before = count($c->losses);
        $this->compareWritten($es, $as, $owner);
        // C2-A-175: the lost node is reported already; what its content reads as is no loss of its own.
        $kept = array_filter(
            array_slice($c->losses, $before),
            static fn (array $loss): bool => !isset($c->w->shared->lostContent[spl_object_id($loss[0])]),
        );
        array_splice($c->losses, $before, count($c->losses) - $before, $kept);
    }

    /**
     * C2-A-175: `$es` with each lost ruby or small caps replaced by its content in written order, nested ones too, or
     * `$es` itself.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function withLostContent(array $es): array
    {
        $any = false;
        foreach ($es as $node) {
            $any = $any || self::hasNoSpelling($this->c->w, $node);
        }
        if (!$any) {
            return $es;
        }
        $out = [];
        foreach ($es as $node) {
            if (self::hasNoSpelling($this->c->w, $node)) {
                array_push($out, ...$this->withLostContent($this->lostContent($node)));
            } else {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * C2-A-175: a lost ruby or small caps, which the writer writes as its content.
     */
    public static function hasNoSpelling(WriterState $w, Node $node): bool
    {
        return ($node->kind === NodeType::Ruby || $node->kind === NodeType::SmallCaps) && $w->isLost($node);
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function lostContent(Node $node): array
    {
        if ($node->kind !== NodeType::Ruby) {
            return $node->children();
        }
        $nodes = [];
        foreach ($node->slot('pairs') ?? [] as $pair) {
            array_push(
                $nodes,
                ...($pair->slot('base') ?? []),
                ...[$this->pairMark($pair, '(')],
                ...($pair->slot('annotation') ?? []),
                ...[$this->pairMark($pair, ')')],
            );
        }

        return $nodes;
    }

    /**
     * The stand-in for a parenthesis of the ruby fallback, which takes no escape.
     */
    private function pairMark(Node $pair, string $mark): Node
    {
        $node = Respell::standIn($this->c->w, $pair, 'ruby', $mark);
        $this->c->w->shared->lostContent[spl_object_id($node)] = true;

        return $node;
    }

    /**
     * C2-A-175: `$tree` as an array with each lost ruby or small caps replaced by what its spelling reads as, or null
     * where it holds none. Such a node never reads back as itself, so a trial is judged on the tree it can give.
     *
     * @return array<string, mixed>|null
     */
    public static function withLostContentRead(WriterState $w, Node $tree, ?Compare $projection = null): ?array
    {
        $changed = false;
        $read = self::lostContentRead($w, $tree, $changed, $projection);

        return $changed ? $read : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function lostContentRead(WriterState $w, Node $node, bool &$changed, ?Compare $projection): array
    {
        $array = $node->fieldMap();
        foreach ($node->slotLists() as $name => $list) {
            if ($name === 'caption' && count($list) === 1 && $list[0]->path === "{$node->path}/caption") {
                $array[$name] = self::lostContentRead($w, $list[0], $changed, $projection);

                continue;
            }
            // Compare the final parse to the supplied children. Parsing the wrapper alone loses its context.
            if ($projection !== null) {
                $expanded = $projection->withLostContent($list);
                $changed = $changed || $expanded !== $list;
                $list = $expanded;
            }
            $items = [];
            foreach ($list as $child) {
                if (self::hasNoSpelling($w, $child)) {
                    $changed = true;
                    array_push($items, ...self::readAlone($w, $child));
                } else {
                    $items[] = self::lostContentRead($w, $child, $changed, $projection);
                }
            }
            $array[$name] = self::mergeTexts($items);
        }

        return $array;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function readAlone(WriterState $w, Node $node): array
    {
        // A leading word keeps a spelling that starts like a block opener inline; the space keeps it apart from it.
        $read = self::parseChunk($w, self::LEAD . $w->spell->inlines($w, [$node], 0) . "\n")->children()[0] ?? null;
        $inlines = $read?->kind === NodeType::Paragraph ? array_map(static fn (Node $n): array => $n->toArray(), $read->children()) : [];
        $first = $inlines[0] ?? null;
        $value = is_string($first['value'] ?? null) ? $first['value'] : '';
        if (($first['type'] ?? null) !== NodeType::Text || !str_starts_with($value, self::LEAD)) {
            return [$node->toArray()];
        }
        if ($value === self::LEAD) {
            array_shift($inlines);
        } else {
            $inlines[0]['value'] = substr($value, strlen(self::LEAD));
        }

        return $inlines;
    }
}
