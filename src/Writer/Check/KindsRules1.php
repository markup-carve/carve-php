<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Generated\WriterTables;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Kinds
 * @phpstan-import-type BraceContext from \MarkupCarve\Carve\Writer\Check\Kinds
 * @internal
 */
trait KindsRules1
{
    /**
     * A long group can build a large kind index in one round and not ask for it again. Release it before the next
     * write; a later kind check rebuilds the same index from the unchanged group.
     */
    public static function releaseLargeGroup(WriterState $w): void
    {
        if ($w->kindBlockCache === null) {
            return;
        }
        $bytes = 0;
        foreach ($w->lines as $line) {
            $bytes += strlen($line) + 1;
            if ($bytes > 65536) {
                $w->kindBlockCache = null;

                return;
            }
        }
    }

    /**
     * C2-W-088: the text nodes of each block of `group`, in order, with the block that holds them, by node id.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\KindBlock>
     */
    private static function kindBlocks(WriterState $w, array $group): array
    {
        $owners = [];
        $slots = new KindSlots();
        // Markup leaves hold no node, so one object serves every leaf of the same shape.
        $markups = [];
        $pending = array_map(static fn (Node $node): array => [$node, false], $group);
        while (($item = array_pop($pending)) !== null) {
            [$node, $bareBreaks] = $item;
            $caption = $slots->caption($node);
            if ($caption !== null) {
                $pending[] = [$caption, $bareBreaks];
            }
            foreach ($slots->inlineLists($node) as $nodes) {
                $block = new KindBlock();
                self::flatten($nodes, $block->leaves, $bareBreaks, $markups);
                foreach ($block->leaves as $index => $leaf) {
                    if ($leaf->text !== null) {
                        $owners[spl_object_id($leaf->text)] = $block;
                        $block->places[spl_object_id($leaf->text)] = $index;
                    }
                }
            }
            if (Compare::isInlineParent($node)) {
                continue;
            }
            // C2-W-080: below a hard-break opener and in a line block a hard break is the bare line ending.
            $bare = $bareBreaks || $node->kind === NodeType::LineBlock
                || ($node->kind === NodeType::Div && $w->spell->usesHardBreakOpener($w, $node));
            foreach ($node->children() as $child) {
                $pending[] = [$child, $bare];
            }
        }

        return $owners;
    }

    /**
     * `kindBlocks` of a group, kept while the rounds of the same writer repair the same blocks.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\KindBlock>
     */
    private function groupKindBlocks(array $group): array
    {
        $known = $this->c->w->kindBlockCache;
        if ($known !== null && count($known[0]) === count($group)) {
            $same = true;
            foreach ($known[0] as $at => $node) {
                $same = $same && $node === $group[$at];
            }
            if ($same) {
                return $known[1];
            }
        }
        $owners = self::kindBlocks($this->c->w, $group);
        $this->c->w->kindBlockCache = [$group, $owners];

        return $owners;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param list<\MarkupCarve\Carve\Writer\Check\KindLeaf> $out
     * @param bool $bareBreaks
     * @param array<string, \MarkupCarve\Carve\Writer\Check\KindLeaf> $markups
     */
    private static function flatten(array $nodes, array &$out, bool $bareBreaks, array &$markups): void
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                $before = $out[count($out) - 1] ?? null;
                $out[] = self::leaf($node, $before === null || ($before->text === null && $before->kind === 'break'));
            } elseif ($node->isBreak()) {
                // C2-I-047: the backslash of a written hard break is no whitespace, so a delimiter before it can open.
                $out[] = self::markup($markups, 'break', false, null, $node->kind === NodeType::HardBreak && !$bareBreaks);
            } elseif ($node->kind === NodeType::NonBreakingSpace) {
                $out[] = $markups['space'] ??= new KindLeaf(null, false, 'space', false, null, false, true);
            } else {
                // The source of a smart dash is hyphens that the written text joins (C2-W-099).
                $dash = $node->kind === NodeType::SmartPunctuation && preg_match('/^-+$/', $node->string('source') ?? '') === 1;
                $out[] = self::markup($markups, 'markup', $dash, null, false);
                foreach ($node->writtenLists() as $at => $list) {
                    if ($at > 0) {
                        $out[] = self::markup($markups, 'markup', false, null, false);
                    }
                    self::flatten($list, $out, $bareBreaks, $markups);
                }
                // The closer of a paired node starts with its mark in either form.
                $mark = isset(Compare::BRACKETED[$node->type]) ? null : (Compare::CLOSING_MARKS[$node->type] ?? null);
                $out[] = self::markup($markups, 'markup', $dash, $mark, false, self::nameEnd($node));
            }
        }
    }

    /**
     * @return \MarkupCarve\Carve\Writer\Check\KindLeaf
     */
    private static function leaf(Node $text, bool $lineStart): KindLeaf
    {
        return new KindLeaf($text, $lineStart, '', false, null, false);
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Writer\Check\KindLeaf> $markups
     * @param string $kind
     * @param bool $dash
     * @param string|null $mark
     * @param bool $backslash
     * @param int $last
     *
     * @return \MarkupCarve\Carve\Writer\Check\KindLeaf
     */
    private static function markup(
        array &$markups,
        string $kind,
        bool $dash,
        ?string $mark,
        bool $backslash,
        int $last = 0x21,
    ): KindLeaf {
        $key = $kind . (int)$dash . (int)$backslash . ($mark ?? '') . "\0" . $last;

        return $markups[$key] ??= new KindLeaf(null, false, $kind, $dash, $mark, $backslash, false, $last);
    }

    /**
     * C2-I-047: the last character that a node written as a bare name shows toward the text behind it, `!` for any other.
     */
    private static function nameEnd(Node $node): int
    {
        $name = match ($node->kind) {
            NodeType::Mention => $node->string('target'),
            NodeType::Tag => $node->string('name'),
            NodeType::Abbreviation => $node->string('key'),
            default => null,
        };
        $hosts = $node->field('attrs') ?? $node->field('lang') ?? $node->field('dir');

        return $name === null || $name === '' || $hosts !== null ? 0x21 : Chars::before($name, strlen($name));
    }

    /**
     * The kind of the opener escaped at `at`, as a key: `L` and the shape for a line start, else the escaped character,
     * with the mark of a braced opener and `-` twice for the second hyphen of a run (C2-W-090, C2-W-099).
     */
    private static function kindKey(KindBlock $block, int $index, int $at, bool $line): string
    {
        $value = self::textOf($block, $index);
        if ($line) {
            return 'L' . self::lineShape($value);
        }
        $ch = $value[$at] ?? '';
        if ($ch === Marks::LBRACE && $at + 1 < strlen($value) && isset(WriterTables::BRACED_NODES[$value[$at + 1]])) {
            return Marks::LBRACE . $value[$at + 1];
        }
        // C2-W-088: a brace that ends its text reads as a braced opener with the mark of the markup behind it.
        if ($ch === Marks::LBRACE) {
            return $at + 1 < strlen($value) ? Marks::LBRACE : Marks::LBRACE . (self::markBehind($block, $index) ?? '');
        }
        if (
            $ch === Atom::HYPHEN && (self::hyphenRun($block, $index, $at)[0] > 0
                || ($at === 0 && self::isDash($block->leaves[$index - 1] ?? null))
            || self::besideDash($block, $index, $at))
        ) {
            return Tables::SMART_SOURCES['en_dash'];
        }

        return $ch;
    }

    /**
     * A lone hyphen of a text whose run goes on into a written dash beside it (C2-I-111).
     */
    private static function besideDash(KindBlock $block, int $index, int $at): bool
    {
        $value = self::textOf($block, $index);
        if (($at > 0 && $value[$at - 1] === Atom::HYPHEN) || ($value[$at + 1] ?? '') === Atom::HYPHEN) {
            return false;
        }

        return ($at === 0 && self::isDash($block->leaves[$index - 1] ?? null))
            || ($at === strlen($value) - 1 && self::isDash($block->leaves[$index + 1] ?? null));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\KindLeaf|null $leaf
     */
    private static function isDash(?KindLeaf $leaf): bool
    {
        return $leaf !== null && $leaf->text === null && $leaf->dash;
    }

    /**
     * The mark of the paired markup directly behind the text leaf `index`, or null.
     */
    private static function markBehind(KindBlock $block, int $index): ?string
    {
        $next = $block->leaves[$index + 1] ?? null;

        return $next !== null && $next->text === null ? $next->mark : null;
    }

    private static function textOf(KindBlock $block, int $index): string
    {
        return $block->leaves[$index]->text->value ?? '';
    }

    /**
     * The text leaf before or after `index` with nothing between them, or -1.
     */
    private static function adjacentText(KindBlock $block, int $index, int $step): int
    {
        $leaf = $block->leaves[$index + $step] ?? null;

        return $leaf !== null && $leaf->text !== null ? $index + $step : -1;
    }

    /**
     * The place of the hyphen at `at` in its run and the length of the run, over adjacent text nodes (C2-W-099).
     *
     * @return array{int, int}
     */
    private static function hyphenRun(KindBlock $block, int $index, int $at): array
    {
        $value = self::textOf($block, $index);
        [$start, $end] = $block->hyphenRun($index, $value, $at);
        $before = $start === 0 ? self::runOver($block, $index, -1) : 0;
        $after = $end === strlen($value) ? self::runOver($block, $index, 1) : 0;

        return [$before + $at - $start, $before + $end - $start + $after];
    }

    /**
     * The hyphens that the adjacent text nodes in direction `step` add to a run that reaches the edge of `index`.
     */
    private static function runOver(KindBlock $block, int $index, int $step): int
    {
        $total = 0;
        for ($leaf = self::adjacentText($block, $index, $step); $leaf >= 0; $leaf = self::adjacentText($block, $leaf, $step)) {
            $text = self::textOf($block, $leaf);
            $run = 0;
            $textLength = strlen($text);
            while ($run < $textLength && $text[$step < 0 ? $textLength - 1 - $run : $run] === Atom::HYPHEN) {
                $run++;
            }
            $total += $run;
            if ($run < strlen($text)) {
                break;
            }
        }

        return $total;
    }

    /**
     * The shape of a line opener: its first character, or `0` and the delimiter for an ordered marker.
     */
    private static function lineShape(string $value): string
    {
        $end = strspn($value, Position::ORDERED_PREFIX);
        if ($end > 0) {
            return '0' . ($value[$end] ?? '');
        }

        return $value[0] ?? '';
    }

    /**
     * The offset that makes the line opener of kind `key` text, where `leaf` starts a line of that shape.
     *
     * @param \MarkupCarve\Carve\Writer\Check\KindLeaf $leaf
     * @param string $key
     *
     * @return list<int>
     */
    private static function lineOffsets(string $key, KindLeaf $leaf): array
    {
        $value = $leaf->text->value ?? '';
        if (!$leaf->lineStart || $value === '' || 'L' . self::lineShape($value) !== $key) {
            return [];
        }
        if (str_starts_with($key, 'L0')) {
            return [strspn($value, Position::ORDERED_PREFIX)];
        }

        return [str_starts_with($value, Tables::SMART_SOURCES['en_dash']) ? Position::HYPHEN_OFFSET : 0];
    }

    /**
     * C2-W-099: the second hyphen of each run, or the hyphen beside a written dash. C2-W-088: a single hyphen is no
     * potential opener of this kind.
     *
     * @return list<int>
     */
    private static function hyphenOffsets(KindBlock $block, int $index): array
    {
        $value = self::textOf($block, $index);
        $offsets = [];
        for ($at = strpos($value, Atom::HYPHEN); $at !== false; $at = strpos($value, Atom::HYPHEN, $at + 1)) {
            if (self::hyphenRun($block, $index, $at)[0] === Position::HYPHEN_OFFSET || self::besideDash($block, $index, $at)) {
                $offsets[] = $at;
            }
        }

        return $offsets;
    }

    /**
     * The first character of each run of the kind, and of `/` and `*` each one that can open.
     *
     * @return list<int>
     */
    private static function charOffsets(string $key, KindBlock $block, int $index, string $value): array
    {
        $offsets = [];
        $ch = $key[0] ?? '';
        if ($ch === '') {
            return [];
        }
        $delimiter = isset(Tables::BARE_DELIMITERS[$ch]);
        for ($at = strpos($value, $ch); $at !== false; $at = strpos($value, $ch, $at + 1)) {
            if (strlen($key) === 2 && ($at + 1 < strlen($value) ? $value[$at + 1] : self::markBehind($block, $index)) !== $key[1]) {
                continue;
            }
            $opens = $delimiter
                ? self::canOpen($block, $index, $at)
                : (strlen($key) > 1 && $ch === Marks::LBRACE ? true : ($at === 0 || $value[$at - 1] !== $ch));
            if ($opens) {
                $offsets[] = $at;
            }
        }

        return $offsets;
    }

    /**
     * The offsets of the openers of kind `key` in the text of the leaf `index` of `block`.
     *
     * @return list<int>
     */
    private static function kindOffsets(string $key, KindBlock $block, int $index): array
    {
        $leaf = $block->leaves[$index];
        if (str_starts_with($key, 'L')) {
            return self::lineOffsets($key, $leaf);
        }
        if ($key === Tables::SMART_SOURCES['en_dash']) {
            return self::hyphenOffsets($block, $index);
        }

        return self::charOffsets($key, $block, $index, $leaf->text->value ?? '');
    }

    /**
     * C2-I-047, C2-I-049: a delimiter whose neighbors let it open, by the characters written around it.
     */
    private static function canOpen(KindBlock $block, int $index, int $at): bool
    {
        $value = self::textOf($block, $index);
        $ch = ord($value[$at]);
        $before = $at > 0 ? Chars::before($value, $at) : self::edge($block, $index, -1);
        $after = $at + 1 < strlen($value) ? Chars::at($value, $at + 1) : self::edge($block, $index, 1);
        if ($before === $ch || $after === $ch) {
            return false;
        }

        return Marks::canOpen($before, $after);
    }

    /**
     * The character next to a leaf, where a text leaf or a name before it stands there; -1 at a line edge, `!` beside
     * other markup.
     */
    private static function edge(KindBlock $block, int $index, int $step): int
    {
        $next = $block->leaves[$index + $step] ?? null;
        if ($next !== null && $next->text === null && $next->backslash && $step > 0) {
            return Atom::ESCAPE_CODE;
        }
        // C2-I-011: a written no-break space is whitespace for the delimiter before it.
        if ($next !== null && $next->space && $step > 0) {
            return 0x20;
        }
        if ($next === null || $next->text === null) {
            return $next !== null && $next->kind === 'markup' ? ($step < 0 ? $next->last : 0x21) : -1;
        }
        $value = $next->text->value ?? '';
        if ($value === '') {
            return 0x21;
        }

        return $step < 0 ? Chars::before($value, strlen($value)) : Chars::at($value, 0);
    }

    /**
     * Adds to the escapes of `check` every opener of each kind they report in their block. A C2-W-125 trial, an escape
     * among `noKind` or `lengthening` and a block opener inside a line give no kind.
     *
     * @phpstan-param Starts|null $starts
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $noKind
     * @param array|null $starts
     */
    public function escapeKinds(array $group, array $noKind = [], ?array $starts = null): void
    {
        $this->addKinds($this->reportedKinds($group, $noKind, $starts));
    }

    /**
     * `escapeKinds` with the escapes `noKind` giving no kind unless `all`, and whether they change the kinds the round
     * adds: where they do not, the two forms of the pass are the same.
     *
     * @phpstan-param Starts|null $starts
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $noKind
     * @param bool $all
     * @param array|null $starts
     */
    public function escapeKindsBeside(array $group, array $noKind, bool $all, ?array $starts = null): bool
    {
        $kept = $this->reportedKinds($group, $noKind, $starts);
        $any = false;
        foreach ($this->c->escapes as $escape) {
            $any = $any || Check::has($noKind, $escape);
        }
        $every = $any ? $this->reportedKinds($group, [], $starts) : $kept;
        $this->addKinds($all ? $every : $kept);
        if (count($every) !== count($kept)) {
            return true;
        }
        foreach ($every as $at => [$block, $key]) {
            if ($kept[$at][0] !== $block || $kept[$at][1] !== $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * The kinds the escapes of `check` report, each once per block, in the order of the first escape that reports it.
     *
     * @phpstan-param Starts|null $starts
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $noKind
     * @param array|null $starts
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\KindBlock, string}>
     */
    private function reportedKinds(array $group, array $noKind, ?array $starts): array
    {
        $trials = [];
        foreach ($this->c->trials as $trial) {
            $trials[spl_object_id($trial)] = true;
        }
        $candidates = [];
        $anyBrace = false;
        foreach ($this->c->escapes as $escape) {
            if (
                isset($this->c->ownEscapes[spl_object_id($escape->node)][$escape->at]) || isset($trials[spl_object_id($escape)])
                || Check::has($noKind, $escape) || Check::has($this->c->lengthening, $escape)
            ) {
                continue;
            }
            $candidates[] = $escape;
            $anyBrace = $anyBrace || (($escape->node->value ?? '')[$escape->at] ?? '') === Marks::LBRACE;
        }
        $braces = $anyBrace ? $this->braceContext($group, $starts) : null;
        $reported = array_values(array_filter(
            $candidates,
            static fn (Escape $escape): bool => self::reportedBrace($braces, $escape->node, $escape->at),
        ));
        $kinds = [];
        if ($reported === []) {
            return $kinds;
        }
        $owners = $this->groupKindBlocks($group);
        $done = [];
        foreach ($reported as $escape) {
            $block = $owners[spl_object_id($escape->node)] ?? null;
            if ($block === null) {
                continue;
            }
            $key = $this->reportedKey($block, $escape->node, $escape->at, $braces);
            $id = spl_object_id($block);
            if (isset($done[$id][$key])) {
                continue;
            }
            $done[$id][$key] = true;
            $kinds[] = [$block, $key];
        }

        return $kinds;
    }

    /**
     * @param list<array{\MarkupCarve\Carve\Writer\Check\KindBlock, string}> $kinds
     */
    private function addKinds(array $kinds): void
    {
        foreach ($kinds as [$block, $key]) {
            if (str_starts_with($key, Marks::LBRACE)) {
                $this->c->w->shared->reportedBraceKinds[$key] = true;
            }
            foreach ($block->leaves as $index => $leaf) {
                if ($leaf->text === null) {
                    continue;
                }
                foreach (self::kindOffsets($key, $block, $index) as $offset) {
                    $this->c->compare()->escapeAt($leaf->text, $offset);
                }
            }
        }
    }

    /**
     * @phpstan-param BraceContext|null $braces
     *
     * @param \MarkupCarve\Carve\Writer\Check\KindBlock $block
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param int $at
     * @param array|null $braces
     */
    private function reportedKey(KindBlock $block, Node $node, int $at, ?array $braces): string
    {
        $index = $block->places[spl_object_id($node)] ?? -1;
        $inline = self::commentKind($braces, $node, $at) ?? self::kindKey($block, $index, $at, false);
        $line = isset($this->c->lineEscapes[spl_object_id($node)][$at])
            || ($at === 0 && ($block->leaves[$index]->lineStart ?? false) && $inline === Marks::LBRACE);

        return $line ? self::kindKey($block, $index, $at, true) : $inline;
    }

    /**
     * Locate each written text leaf and each parsed text range once for the round.
     *
     * @phpstan-param Starts|null $located
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array|null $located
     *
     * @return BraceContext|null
     */
    private function braceContext(array $group, ?array $located): ?array
    {
        $source = $this->c->source;
        $parsed = $this->c->w->parsed;
        if ($source === null || $parsed === null) {
            return null;
        }
        $comments = [];
        $starts = $located ?? $this->locateTexts($group, $source);

        return ['ranges' => self::parsedTextRanges($parsed->children(), $comments), 'starts' => $starts, 'comments' => $comments];
    }
}
