<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Kinds
 * @phpstan-import-type BraceContext from \MarkupCarve\Carve\Writer\Check\Kinds
 * @internal
 */
trait KindsRules2
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_LITERAL_INLINE_MATH = [NodeType::Code, NodeType::LiteralInline, NodeType::Math];

    /**
     * Where each text leaf of a group stands in its written source, as a byte offset, with the escapes it was written with.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     *
     * @return Starts
     */
    public function locateTexts(array $group, string $source): array
    {
        $starts = [];
        $inert = self::inertRanges($this->c->w->parsed?->children() ?? []);
        $pending = array_map(static fn (Node $node): array => [$node, false], array_reverse($group));
        $cursor = 0;
        while (($entry = array_pop($pending)) !== null) {
            [$node, $inCell] = $entry;
            if ($node->kind !== NodeType::Text) {
                $children = $node->writtenInlines();
                for ($at = count($children) - 1; $at >= 0; $at--) {
                    $pending[] = [$children[$at], $inCell || $node->kind === NodeType::TableCell];
                }

                continue;
            }
            $value = $node->value ?? '';
            $escapes = $this->c->w->spell->escapeOffsets($this->c->w, $node, $inCell ? Spell::IN_CELL : 0);
            $written = '';
            $from = 0;
            $last = -1;
            foreach ($escapes as $at) {
                if ($at <= $last || $at >= strlen($value)) {
                    break;
                }
                $written .= substr($value, $from, $at - $from) . '\\';
                $from = $last = $at;
            }
            $written .= substr($value, $from);
            $start = self::nextTextPlace($source, $written, $cursor, $inert);
            $length = strlen($written);
            if ($start < 0) {
                $start = self::nextTextPlace($source, $value, $cursor, $inert);
                $length = strlen($value);
            }
            if ($start < 0) {
                continue;
            }
            $starts[spl_object_id($node)] = [$start, $escapes];
            $cursor = $start + $length;
        }

        return $starts;
    }

    /**
     * Text in a code, literal, or math span cannot be the source of a text leaf.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<array{int, int}>
     */
    private static function inertRanges(array $nodes): array
    {
        $ranges = [];
        $pending = $nodes;
        while (($node = array_pop($pending)) !== null) {
            if (
                in_array($node->kind, self::KINDS_CODE_LITERAL_INLINE_MATH, true)
                && $node->start !== null
            ) {
                $ranges[] = [$node->start, $node->end ?? $node->start];
            } else {
                array_push($pending, ...$node->children());
            }
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $ranges;
    }

    /**
     * @param string $source
     * @param string $value
     * @param int $cursor
     * @param list<array{int, int}> $inert
     */
    private static function nextTextPlace(string $source, string $value, int $cursor, array $inert): int
    {
        if ($value === '') {
            return $cursor;
        }
        $first = strpos($source, $value, $cursor);
        for ($start = $first; $start !== false; $start = strpos($source, $value, $start + 1)) {
            if (!self::inRange($inert, $start)) {
                return $start;
            }
        }

        // Every place is in a span the parse formed, which can be one it read out of this text itself.
        return $first === false ? -1 : $first;
    }

    /**
     * Whether `byte` falls in the last range that starts at or before it, of the sorted `ranges`.
     *
     * @param list<array{int, int}> $ranges
     * @param int $byte
     */
    private static function inRange(array $ranges, int $byte): bool
    {
        $low = 0;
        $high = count($ranges);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($ranges[$middle][0] <= $byte) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low !== 0 && $byte < $ranges[$low - 1][1];
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param array<int, true> $comments
     *
     * @return list<array{int, int}>
     */
    private static function parsedTextRanges(array $nodes, array &$comments): array
    {
        $ranges = [];
        $pending = $nodes;
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text && $node->start !== null) {
                $ranges[] = [$node->start, $node->end ?? $node->start];
            }
            $comment = $node->kind === NodeType::CriticComment
                || ($node->kind === NodeType::Comment && $node->field('form') === Position::COMMENT_FORM);
            if ($comment && $node->start !== null) {
                $comments[$node->start] = true;
            }
            array_push($pending, ...$node->children());
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $ranges;
    }

    /**
     * A brace still held by parsed text is a case repair, not a reported construct.
     *
     * @phpstan-param BraceContext|null $context
     *
     * @param int $at
     * @param array|null $context
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     */
    private static function reportedBrace(?array $context, Node $text, int $at): bool
    {
        $byte = (($text->value ?? '')[$at] ?? '') === Marks::LBRACE ? self::braceByte($context, $text, $at) : null;
        if ($byte === null || $context === null) {
            return true;
        }

        return !self::inRange($context['ranges'], $byte);
    }

    /**
     * The byte offset in the parsed source of the text brace at `at`, where the round located its text.
     *
     * @phpstan-param BraceContext|null $context
     *
     * @param int $at
     * @param array|null $context
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     */
    private static function braceByte(?array $context, Node $text, int $at): ?int
    {
        $located = $context['starts'][spl_object_id($text)] ?? null;
        if ($located === null) {
            return null;
        }
        [$start, $escapes] = $located;
        $before = 0;
        while (isset($escapes[$before]) && $escapes[$before] < $at) {
            $before++;
        }

        return $start + $at + $before;
    }

    /**
     * C2-W-088: a braced comment that the parse holds reports its opener with the mark behind the brace, `{%` or `{#`.
     *
     * @phpstan-param BraceContext|null $context
     *
     * @param int $at
     * @param array|null $context
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     */
    private static function commentKind(?array $context, Node $text, int $at): ?string
    {
        $value = $text->value ?? '';
        $mark = $value[$at + 1] ?? '';
        if (($value[$at] ?? '') !== Marks::LBRACE || $mark === '' || !str_contains(Marks::COMMENTS, $mark)) {
            return null;
        }
        $byte = self::braceByte($context, $text, $at);

        return $byte !== null && isset($context['comments'][$byte]) ? Marks::LBRACE . $mark : null;
    }

    /**
     * C2-W-125, case five: a `[` that is escaped in the content of a bracketed node leaves the `]` that closes it in
     * the text bare, which would end that node early; that `]` takes its backslash in the same round.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function escapePartnerClosers(array $group): void
    {
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            if (!isset(Compare::BRACKETED[$node->type])) {
                array_push($pending, ...$node->children());

                continue;
            }
            $open = [];
            $inner = [];
            foreach (Compare::contentClosers($node->children(), static fn (): bool => true, $inner, $open) as [$text, $at, $partner]) {
                if ($partner !== null && $this->c->compare()->isEscaped($partner[0], $partner[1])) {
                    $this->c->compare()->escapeAt($text, $at);
                }
            }
            // The bracketed nodes inside the content are read in turn, as carve-js pushes them onto `pending`.
            array_push($pending, ...($inner ?? []));
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\KindLeaf $leaf
     * @param int $at
     */
    private static function isLineOpener(KindLeaf $leaf, int $at): bool
    {
        if (!$leaf->lineStart) {
            return false;
        }
        $value = $leaf->text->value ?? '';
        $first = $value[0] ?? '';
        if ($first === '' || !str_contains(Position::ORDERED_PREFIX . self::LINE_FIRST, $first)) {
            return false;
        }
        $block = new KindBlock();
        $block->leaves = [$leaf];

        return in_array($at, self::kindOffsets('L' . self::lineShape($value), $block, 0), true);
    }

    /**
     * The kinds of the escapes `escapes` in `block`; without the parse a line-start escape may be of either kind.
     *
     * @param \MarkupCarve\Carve\Writer\Check\KindBlock $block
     * @param array<int, list<int>> $escapes
     *
     * @return array<string, true>
     */
    private static function planKinds(KindBlock $block, array $escapes): array
    {
        $keys = [];
        foreach ($block->leaves as $index => $leaf) {
            if ($leaf->text === null) {
                continue;
            }
            foreach ($escapes[spl_object_id($leaf->text)] ?? [] as $at) {
                $line = self::isLineOpener($leaf, $at);
                $inline = self::kindKey($block, $index, $at, false);
                if (!$line || $inline !== Marks::LBRACE) {
                    $keys[$inline] = true;
                }
                if ($line) {
                    $keys[self::kindKey($block, $index, $at, true)] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\KindBlock $block
     * @param string $key
     * @param array<int, list<int>> $placed
     */
    private static function bareOpener(KindBlock $block, string $key, array $placed): bool
    {
        foreach ($block->leaves as $index => $leaf) {
            if ($leaf->text === null) {
                continue;
            }
            $there = array_flip($placed[spl_object_id($leaf->text)] ?? []);
            foreach (self::kindOffsets($key, $block, $index) as $offset) {
                if (!isset($there[$offset])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the escapes `escapes` of a plan leave an opener of one of their kinds outside `placed` (C2-W-010).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, list<int>> $escapes
     * @param array<int, list<int>> $placed
     */
    public static function leavesKindBare(WriterState $w, array $group, array $escapes, array $placed): bool
    {
        $blocks = [];
        foreach (self::kindBlocks($w, $group) as $block) {
            $blocks[spl_object_id($block)] = $block;
        }
        foreach ($blocks as $block) {
            foreach (array_keys(self::planKinds($block, $escapes)) as $key) {
                if (self::bareOpener($block, (string)$key, $placed)) {
                    return true;
                }
            }
        }

        return false;
    }
}
