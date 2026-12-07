<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\Blocks;

/**
 * @internal
 */
trait CompareRules6
{
    /**
     * Adjacent plain text nodes as the parse gives them, one node.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private static function mergeTexts(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $last = $out === [] ? null : $out[count($out) - 1];
            $before = $last === null ? null : self::plainTextValue($last);
            $value = self::plainTextValue($item);
            if ($before !== null && $value !== null) {
                $out[count($out) - 1] = ['type' => NodeType::Text, 'value' => $before . $value];
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * The value of a text node with no field beside it, or null.
     *
     * @param array<string, mixed> $item
     */
    private static function plainTextValue(array $item): ?string
    {
        $value = $item['value'] ?? null;

        return ($item['type'] ?? null) === NodeType::Text && is_string($value)
            && array_diff(array_keys($item), ['type', 'value', 'pos']) === []
            ? $value : null;
    }

    /**
     * The parse holds no text for the task box and the blanks behind it, which start the texts of `$es`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function stepOverBox(array $es, Cursor $at): void
    {
        $left = self::BOX_LENGTH;
        while (($node = $es[$at->i] ?? null)?->kind === NodeType::Text) {
            $value = $node->value ?? '';
            $length = strlen($value);
            $end = min($left, $length);
            $left -= $end;
            while ($left === 0 && $end < $length && self::isBlank($value[$end])) {
                $end++;
            }
            if ($end < $length) {
                $at->vi = $end;

                return;
            }
            $at->i++;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private static function compareWritten(Check $c, array $es, array $as, Node $owner): void
    {
        $at = new Cursor();
        if ($c->boxed !== null && ($es[0] ?? null) === $c->boxed) {
            self::stepOverBox($es, $at);
        }
        $esCount = count($es);
        while ($at->i < $esCount) {
            self::setAnchor($es, $as, $at);
            $e = $es[$at->i];
            $more = $e->kind === NodeType::Text
                ? self::matchText($c, $e, $es, $as, $at, $owner)
                : self::matchNode($c, $e, $es, $as, $at, $owner);
            if (
                !$more && !self::resync($c, $es, $as, $at) && !self::stepOverLostText($c, $es, $as, $at)
                && !self::resyncNextConstructLine($c, $es, $as, $at)
            ) {
                if ($c->stopNode === null) {
                    $c->stopNode = $e;
                    $next = $as[$at->j] ?? $as[count($as) - 1] ?? null;
                    $c->stopByte = $next === null ? 0 : ($next->start ?? 0);
                }

                return;
            }
        }
        if ($at->j >= count($as)) {
            return;
        }
        // C2-W-005, C2-W-069: the content read on past its end, as its closer paired later, so the node takes the
        // braced form in every round, the kind rounds included (carve#6482).
        if (self::isPaired($owner) && self::hasOtherForm($c, $owner)) {
            self::changeForm($c, $owner);
        } elseif (!self::escapeUnclosedBrackets($c, $owner)) {
            $c->losses[] = [$owner, null];
        }
    }

    /**
     * A C2-W-125 bracket repair: its backslash gives no kind (C2-W-088), as that of a closer.
     */
    public static function escapeBracket(Check $c, Node $text, int $at): bool
    {
        if (!self::escapeAt($c, $text, $at)) {
            return false;
        }
        Check::add($c->closers, $c->last());

        return true;
    }

    /**
     * C2-W-125, case five: a bare `[` of the content of a bracketed node that no bare `]` of that content closes pairs
     * with the closer of the node, so the node reads on past its end. Each such `[` takes the backslash.
     */
    public static function escapeUnclosedBrackets(Check $c, Node $owner): bool
    {
        if (!isset(self::BRACKETED[$owner->type])) {
            return false;
        }
        $open = [];
        $inner = null;
        $bare = static fn (Node $node, int $offset): bool => !self::isEscaped($c, $node, $offset);
        self::contentClosers($owner->children(), $bare, $inner, $open);
        $asked = false;
        foreach ($open as [$text, $at]) {
            $asked = self::escapeBracket($c, $text, $at) || $asked;
        }
        // What the node took from behind its end is read again once it closes in place.
        if ($asked) {
            $c->cut = true;
        }

        return $asked;
    }

    /**
     * Compares a node that the writer took from the sidecar as it was typed: any difference sends it back to the tree form.
     */
    private static function compareRaw(Check $c, Node $e, Node $a): void
    {
        $probe = new Check($c->w);
        $probe->flags = $c->flags;
        self::compareFields($probe, $e, $a);
        if ($e->hasChildren()) {
            self::compareInlines($probe, $e->children(), $a->children(), $e);
        }
        // A difference behind another change of this round may come from that change, so the next round decides.
        if ($probe->changes() + count($probe->losses) > 0 && $c->changes() === 0) {
            self::changeForm($c, $e);
        } elseif ($probe->changes() + count($probe->losses) > 0) {
            $c->misaligned = true;
        }
    }

    private static function compareFields(Check $c, Node $e, Node $a): void
    {
        $field = self::differingField($c, $e, $a);
        if ($field !== null) {
            $c->losses[] = [$e, $field];
        }
    }

    /**
     * carve-js `contentFlag`: the flags the content of a node of `$type` is written with.
     */
    public static function contentFlag(string $type): int
    {
        return match ($type) {
            'emphasis' => Spell::IN_EMPHASIS | Spell::AT_PAIRED_END,
            'strong' => Spell::IN_STRONG | Spell::AT_PAIRED_END,
            'link' => Spell::IN_BRACKET,
            'inline_footnote' => Spell::IN_NOTE,
            default => 0,
        };
    }

    public static function contentFlags(Check $c, Node $e): int
    {
        return ($c->flags & ~Spell::AT_PAIRED_END) | self::contentFlag($e->type);
    }

    private static function compareInline(Check $c, Node $e, Node $a): void
    {
        if (self::sourceCoreEquivalent($e, $a)) {
            return;
        }
        if ($e->field('key') !== null && self::hasOtherForm($c, $e)) {
            self::compareRaw($c, $e, $a);

            return;
        }
        self::compareFields($c, $e, $a);
        if (!$e->hasChildren()) {
            return;
        }
        $outer = $c->flags;
        $c->flags = self::contentFlags($c, $e);
        self::compareInlines($c, $e->children(), $a->children(), $e);
        $c->flags = $outer;
    }

    /**
     * carve-js `sourceCoreEquivalent` (write-extension-source.ts). Extension source forms are not ported yet, so no
     * node is equivalent through them.
     */
    private static function sourceCoreEquivalent(Node $e, Node $a): bool
    {
        return false;
    }

    /**
     * The block `e` read back as a block of another type.
     */
    private static function blockMismatch(Check $c, Node $e): void
    {
        $c->misaligned = true;
        // C2-W-092: the first line of a paragraph read as a block opener.
        if ($e->kind === NodeType::Paragraph && $e->children() !== []) {
            self::escapeLineStart($c, $e->children(), 0, $e);
        } else {
            $c->losses[] = [$e, null];
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $title
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     */
    private static function compareTitle(Check $c, array $title, array $parsed, Node $e): void
    {
        $outer = $c->inTitle;
        $c->inTitle = isset(self::QUOTED_TITLES[$e->type]);
        self::compareInlines($c, $title, $parsed, $e);
        $c->inTitle = $outer;
    }

    /**
     * The bytes `$nodes` take in the written source.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private static function spelling(Check $c, array $nodes): string
    {
        $spelled = $c->w->spell->inlines($c->w, $nodes, $c->flags);

        return $c->inTitle ? Blocks::titleQuotes($spelled) : $spelled;
    }

    /**
     * The block `e` has no block in the parse: the block above it took its lines.
     */
    private static function missingBlock(Check $c, Node $e): void
    {
        // C2-W-016: a paragraph whose line holds only a CR, and spaces, is a blank line once the line ending takes the CR.
        $first = $e->kind === NodeType::Paragraph ? ($e->children()[0] ?? null) : null;
        if ($first?->kind === NodeType::Text && self::endsLineWithCr($first->value ?? '', 0)) {
            $c->losses[] = [$first, 'value'];

            return;
        }
        // C2-W-092: a paragraph that reads as a line of the block above. C2-W-059: a comment stands behind a blank line.
        if ($e->kind === NodeType::Paragraph && $e->children() !== []) {
            self::escapeLineStart($c, $e->children(), 0, $e);
        } elseif (self::hasOtherForm($c, $e)) {
            self::changeForm($c, $e);
        } else {
            $c->losses[] = [$e, null];
        }
    }

    private static function hasSpanMarks(Node $table): bool
    {
        foreach ($table->children() as $group) {
            if ($group->kind === NodeType::Comment) {
                continue;
            }
            foreach ($group->children() as $row) {
                if ($row->kind !== NodeType::TableRow) {
                    continue;
                }
                foreach ($row->children() as $cell) {
                    if ($cell->field('span') !== null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $table
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function tableRows(Node $table): array
    {
        $rows = [];
        foreach ($table->children() as $group) {
            if ($group->kind === NodeType::Comment) {
                continue;
            }
            foreach ($group->children() as $row) {
                if ($row->kind === NodeType::TableRow) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    private static function sameGroups(Node $e, Node $a): bool
    {
        $groups = $e->children();
        $parsed = $a->children();
        if (count($groups) !== count($parsed)) {
            return false;
        }
        foreach ($groups as $at => $group) {
            $other = $parsed[$at];
            if ($group->type !== $other->type || count($group->children()) !== count($other->children())) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-B-169, C2-B-178: a text backtick can split a header row at a pipe of a code span, which takes the row out of
     * the head. Its cells then ask for the escape. False, with nothing asked for, where they ask for none.
     */
    private static function compareRegrouped(Check $c, Node $e, Node $a): bool
    {
        if (self::sameGroups($e, $a)) {
            return false;
        }
        $before = $c->changes();
        $losses = count($c->losses);
        $misaligned = $c->misaligned;
        $parsed = self::tableRows($a);
        foreach (array_slice(self::tableRows($e), 0, count($parsed)) as $at => $row) {
            self::compareBlock($c, $row, $parsed[$at]);
        }
        if ($c->changes() > $before) {
            return true;
        }
        array_splice($c->losses, $losses);
        $c->misaligned = $misaligned;

        return false;
    }

    private static function compareChildren(Check $c, Node $e, Node $a, bool $absorbed): void
    {
        // C2-N-081: the children of an include are a result of its expansion, which the source does not hold.
        if ($e->kind === NodeType::IncludeNode) {
            return;
        }
        if ($e->kind === NodeType::Table && self::compareRegrouped($c, $e, $a)) {
            return;
        }
        self::compareBlocks($c, $e->children(), $a->children(), $e, $absorbed);
    }

    private static function compareSlots(Check $c, Node $e, Node $a): void
    {
        $title = $e->slot('title');
        $parsedTitle = $a->slot('title');
        if ($title !== null) {
            self::compareTitle($c, $title, $parsedTitle ?? [], $e);
        } elseif ($parsedTitle !== null) {
            $c->losses[] = [$e, 'title'];
        }
        $caption = ($e->slot('caption') ?? [])[0] ?? null;
        $parsedCaption = ($a->slot('caption') ?? [])[0] ?? null;
        if ($caption !== null && $parsedCaption !== null) {
            self::compareBlock($c, $caption, $parsedCaption);
        } elseif ($caption !== null || $parsedCaption !== null) {
            $c->losses[] = [$caption ?? $e, $caption === null ? 'caption' : null];
        }
    }

    /**
     * C2-B-046: the parse read a task box at the start of the item `$e`, which has none. The opening bracket of its text
     * takes the backslash and gives the kind `[` (C2-W-088), and the comparison of that text starts behind the box.
     * Returns false where there is no such box.
     */
    private static function escapeTaskBox(Check $c, Node $e, Node $a): bool
    {
        if ($e->kind !== NodeType::ListItem || $e->field('task') !== null || $a->field('task') === null) {
            return false;
        }
        $lead = (($e->children()[0] ?? null)?->children() ?? [])[0] ?? null;
        if ($lead?->kind !== NodeType::Text || !str_starts_with($lead->value ?? '', '[') || !self::escapeAt($c, $lead, 0)) {
            return false;
        }
        $c->boxed = $lead;
        $c->misaligned = true;

        return true;
    }

    /**
     * Compares one block with its parse. Returns false where the blocks behind it cannot be compared.
     */
    private static function compareBlock(Check $c, Node $e, Node $a, bool $absorbed = false): bool
    {
        if ($c->w->isLost($e) || self::sourceCoreEquivalent($e, $a)) {
            return true;
        }
        if ($e->type !== $a->type) {
            // A line-block line can be read as a comment fence instead of as text.
            if ($e->kind === NodeType::Line && $a->kind === NodeType::Comment) {
                self::escapeLineStart($c, $e->children(), 0, $e);
            } else {
                self::blockMismatch($c, $e);
            }

            return false;
        }
        $marks = $c->spanMarks;
        $flags = $c->flags;
        if ($e->kind === NodeType::Table) {
            $c->spanMarks = self::hasSpanMarks($e) || self::hasSpanMarks($a);
        }
        if ($e->kind === NodeType::TableCell) {
            $c->flags |= Spell::IN_CELL;
        }
        if ($e->kind === NodeType::Paragraph && $e->field('attrs') === null && $a->field('attrs') !== null) {
            self::escapeLineStart($c, $e->children(), 0, $e);
        }
        if (!self::escapeTaskBox($c, $e, $a)) {
            self::compareFields($c, $e, $a);
        }
        // A content that ended early in another block keeps nothing of this one from being compared.
        $c->cut = false;
        if (self::isInlineParent($e)) {
            $outerStop = $c->stopNode;
            $c->stopNode = null;
            self::compareInlines($c, $e->children(), $a->children(), $e);
            if ($c->stopNode !== null && $c->w->kindRounds && $e->kind === NodeType::Paragraph) {
                Unheld::report($c, $a);
            }
            $c->stopNode = $outerStop ?? $c->stopNode;
        } else {
            self::compareChildren($c, $e, $a, $absorbed);
        }
        self::compareSlots($c, $e, $a);
        $c->spanMarks = $marks;
        $c->flags = $flags;

        return true;
    }

    /**
     * Records the start of `block`, in a container that starts on the line `container` (carve-js `Starts`: paragraphs
     * by place, other blocks by column, and the line of the container of each paragraph).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $block
     * @param int $offset
     * @param int $container
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     */
    private static function readStart(Node $block, int $offset, int $container, array &$starts): void
    {
        if ($block->line === null || $block->column === null) {
            return;
        }
        $line = $block->line - $offset;
        if ($block->kind === NodeType::Paragraph) {
            $starts['containers'][$line] = $container;
            $starts['paragraphs'][$line * WriterState::PLACE_COLUMNS + $block->column - 1] = true;

            return;
        }
        $starts['columns'][$line][$block->column - 1] = true;
    }

    /**
     * The starts of the blocks below the parse `node`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param int $offset
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     */
    private static function readStarts(Node $node, int $offset, array &$starts): void
    {
        $container = $node->line === null ? -1 : $node->line - $offset;
        foreach ($node->children() as $block) {
            // C2-W-088: a row has the line kind `|`; its cells open nothing at the start of a line.
            if ($block->kind === NodeType::TableCell) {
                continue;
            }
            self::readStart($block, $offset, $container, $starts);
            if (!self::isInlineParent($block)) {
                self::readStarts($block, $offset, $starts);
            }
            $caption = ($block->slot('caption') ?? [])[0] ?? null;
            if ($caption !== null) {
                self::readStarts($caption, $offset, $starts);
            }
        }
    }

    /**
     * Whether the text at the start of a line has the shape of a block opener.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private static function hasOpenerShape(array $nodes, int $from): bool
    {
        $node = $nodes[$from] ?? null;
        $value = self::joinedValue(self::leadingTexts($nodes, $from));
        if ($value === '') {
            return $node !== null && $node->kind !== NodeType::Text;
        }
        // A pipe needs another pipe to close a row (C2-B-166); one pipe opens no block.
        if ($value[0] === '|' && strpos($value, '|', 1) === false) {
            return false;
        }

        return !self::isAsciiAlphanumeric($value[0]) || count(self::openerOffsets($value)) > 1;
    }

    /**
     * C2-W-090, C2-W-099: the character that takes the backslash of a block that starts at `at`.
     */
    private static function nestedOpener(string $value, int $at): int
    {
        if (substr($value, $at, 2) === '--') {
            return $at + 1;
        }
        $end = $at;
        $valueLength = strlen($value);
        while ($end < $valueLength && self::isAsciiAlphanumeric($value[$end])) {
            $end++;
        }

        return $end;
    }

    /**
     * Whether the escapes of this round already touch `node`.
     */
    public static function isPending(Check $c, ?Node $node): bool
    {
        return $node?->kind === NodeType::Text && isset($c->marks[spl_object_id($node)]);
    }
}
