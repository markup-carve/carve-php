<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\Blocks;

/**
 * @phpstan-import-type OpenerStarts from \MarkupCarve\Carve\Writer\Check\Compare
 *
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
     * C2-W-016, C2-W-117: a first line of one CR reads as a blank line above the paragraph, so the paragraph starts at
     * the next line. Only the value of that CR is lost.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private function stepOverBlankLines(array $es, array $as, Cursor $at, Node $owner): void
    {
        if (
            $owner->kind !== NodeType::Paragraph || $owner->field('attrs') !== null || $owner->field('lang') !== null
            || str_starts_with($as[0]->value ?? '', "\r")
        ) {
            return;
        }
        for ($left = (new BlankCrLines())->count($es); $left > 0; $left--) {
            $this->c->losses[] = [$es[$at->i], 'value'];
            $at->i += 2;
            $at->skippedBreaks++;
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private function compareWritten(array $es, array $as, Node $owner): void
    {
        $at = new Cursor();
        if ($this->c->boxed !== null && ($es[0] ?? null) === $this->c->boxed) {
            self::stepOverBox($es, $at);
        }
        $this->stepOverBlankLines($es, $as, $at, $owner);
        $esCount = count($es);
        while ($at->i < $esCount) {
            self::setAnchor($es, $as, $at);
            $e = $es[$at->i];
            $more = $e->kind === NodeType::Text
                ? $this->matchText($e, $es, $as, $at, $owner)
                : $this->matchNode($e, $es, $as, $at, $owner);
            if (!$more && !$this->resumeBehind($es, $as, $at)) {
                if ($this->c->stopNode === null) {
                    $this->c->stopNode = $e;
                    $next = $as[$at->j] ?? $as[count($as) - 1] ?? null;
                    $this->c->stopByte = $next === null ? 0 : ($next->start ?? 0);
                }

                return;
            }
        }
        if ($at->j >= count($as)) {
            return;
        }
        // C2-W-005, C2-W-069: the content read on past its end, as its closer paired later, so the node takes the
        // braced form in every round, the kind rounds included (carve#6482).
        if (self::isPaired($owner) && $this->hasOtherForm($owner)) {
            $this->changeForm($owner);
        } elseif (!$this->escapeUnclosedBrackets($owner)) {
            $this->c->losses[] = [$owner, null];
        }
    }

    /**
     * A C2-W-125 bracket repair: its backslash gives no kind (C2-W-088), as that of a closer.
     */
    public function escapeBracket(Node $text, int $at): bool
    {
        if (!$this->escapeAt($text, $at)) {
            return false;
        }
        Check::add($this->c->closers, $this->c->last());

        return true;
    }

    /**
     * C2-W-125, case five: a bare `[` of the content of a bracketed node that no bare `]` of that content closes pairs
     * with the closer of the node, so the node reads on past its end. Each such `[` takes the backslash.
     */
    public function escapeUnclosedBrackets(Node $owner): bool
    {
        $c = $this->c;
        if (!isset(self::BRACKETED[$owner->type])) {
            return false;
        }
        $open = [];
        $inner = null;
        $bare = static fn (Node $node, int $offset): bool => !$c->compare()->isEscaped($node, $offset);
        self::contentClosers($owner->children(), $bare, $inner, $open);
        $asked = false;
        foreach ($open as [$text, $at]) {
            $asked = $this->escapeBracket($text, $at) || $asked;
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
    private function compareRaw(Node $e, Node $a): void
    {
        $probe = new Check($this->c->w);
        $probe->flags = $this->c->flags;
        $probe->compare()->compareFields($e, $a);
        if ($e->hasChildren()) {
            $probe->compare()->compareInlines($e->children(), $a->children(), $e);
        }
        // A difference behind another change of this round may come from that change, so the next round decides.
        if ($probe->changes() + count($probe->losses) > 0 && $this->c->changes() === 0) {
            $this->changeForm($e);
        } elseif ($probe->changes() + count($probe->losses) > 0) {
            $this->c->misaligned = true;
        }
    }

    private function compareFields(Node $e, Node $a): void
    {
        $field = $this->differingField($e, $a);
        if ($field === null) {
            return;
        }
        $this->c->losses[] = [$e, $field];
        // C2-A-098: the kind of a sign gives its glyph and its source.
        foreach ($field === 'kind' && $e->kind === NodeType::SmartPunctuation ? ['source', 'glyph'] : [] as $other) {
            if ($e->field($other) !== $a->field($other)) {
                $this->c->losses[] = [$e, $other];
            }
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

    public function contentFlags(Node $e): int
    {
        return ($this->c->flags & ~Spell::AT_PAIRED_END) | self::contentFlag($e->type);
    }

    private function compareInline(Node $e, Node $a): void
    {
        if ($e->field('key') !== null && $this->hasOtherForm($e)) {
            $this->compareRaw($e, $a);

            return;
        }
        $this->compareFields($e, $a);
        if (!$e->hasChildren()) {
            return;
        }
        $outer = $this->c->flags;
        $this->c->flags = $this->contentFlags($e);
        $this->compareInlines($e->children(), $a->children(), $e);
        $this->c->flags = $outer;
    }

    /**
     * The block `e` read back as the block `a` of another type.
     */
    private function blockMismatch(Node $e, Node $a): void
    {
        $this->c->misaligned = true;
        // C2-W-088: a line of the leaf block above opened `a`, and `escapeOpeners` finds that line.
        if ($e->kind === NodeType::Paragraph && $e->children() !== [] && $this->c->startsAbove($a, $e)) {
            $this->c->displaced[] = $e;

            return;
        }
        // C2-W-092: the first line of a paragraph read as a block opener.
        if ($e->kind === NodeType::Paragraph && $e->children() !== []) {
            $this->escapeLineStart($e->children(), 0, $e);
        } else {
            $this->c->losses[] = [$e, null];
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $title
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     */
    private function compareTitle(array $title, array $parsed, Node $e): void
    {
        $outer = $this->c->inTitle;
        $this->c->inTitle = isset(self::QUOTED_TITLES[$e->type]);
        $this->compareInlines($title, $parsed, $e);
        $this->c->inTitle = $outer;
    }

    /**
     * The bytes `$nodes` take in the written source.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function spelling(array $nodes): string
    {
        $spelled = $this->c->w->spell->inlines($this->c->w, $nodes, $this->c->flags);

        return $this->c->inTitle ? Blocks::titleQuotes($spelled) : $spelled;
    }

    /**
     * The block `e` has no block in the parse: the block above it took its lines.
     */
    private function missingBlock(Node $e): void
    {
        // C2-W-016: a paragraph whose line holds only a CR, and spaces, is a blank line once the line ending takes the CR.
        $first = $e->kind === NodeType::Paragraph ? ($e->children()[0] ?? null) : null;
        if ($first?->kind === NodeType::Text && self::endsLineWithCr($first->value ?? '', 0)) {
            $this->c->losses[] = [$first, 'value'];

            return;
        }
        // C2-W-092: a paragraph that reads as a line of the block above. C2-W-059: a comment stands behind a blank line.
        if ($e->kind === NodeType::Paragraph && $e->children() !== []) {
            $this->escapeLineStart($e->children(), 0, $e);
        } elseif ($this->hasOtherForm($e)) {
            $this->changeForm($e);
        } else {
            $this->c->losses[] = [$e, null];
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
                foreach ($row->compared() as $cell) {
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
    private function compareRegrouped(Node $e, Node $a): bool
    {
        if (self::sameGroups($e, $a)) {
            return false;
        }
        $before = $this->c->changes();
        $losses = count($this->c->losses);
        $misaligned = $this->c->misaligned;
        $parsed = self::tableRows($a);
        foreach (array_slice(self::tableRows($e), 0, count($parsed)) as $at => $row) {
            $this->compareBlock($row, $parsed[$at]);
        }
        if ($this->c->changes() > $before) {
            return true;
        }
        array_splice($this->c->losses, $losses);
        $this->c->misaligned = $misaligned;

        return false;
    }

    private function compareChildren(Node $e, Node $a, bool $absorbed): void
    {
        // C2-N-081: the children of an include are a result of its expansion, which the source does not hold.
        if ($e->kind === NodeType::IncludeNode) {
            return;
        }
        if ($e->kind === NodeType::Table && $this->compareRegrouped($e, $a)) {
            return;
        }
        $outer = $this->c->atContentColumn;
        $this->c->atContentColumn = match ($e->kind) {
            NodeType::ListItem, NodeType::Footnote, NodeType::DefinitionDescription => true,
            NodeType::BlockQuote, NodeType::Div => false,
            default => $outer,
        };
        $this->compareBlocks($e->compared(), $a->children(), $e, $absorbed);
        $this->c->atContentColumn = $outer;
    }

    private function compareSlots(Node $e, Node $a): void
    {
        $title = $e->slot('title');
        $parsedTitle = $a->slot('title');
        if ($title !== null) {
            $this->compareTitle($title, $parsedTitle ?? [], $e);
        } elseif ($parsedTitle !== null) {
            $this->c->losses[] = [$e, 'title'];
        }
        $caption = ($e->slot('caption') ?? [])[0] ?? null;
        $parsedCaption = ($a->slot('caption') ?? [])[0] ?? null;
        if ($caption !== null && $parsedCaption !== null) {
            $this->compareBlock($caption, $parsedCaption);
        } elseif ($caption !== null || $parsedCaption !== null) {
            $this->c->losses[] = [$caption ?? $e, $caption === null ? 'caption' : null];
        }
    }

    /**
     * C2-B-046: the parse read a task box at the start of the item `$e`, which has none. The opening bracket of its text
     * takes the backslash and gives the kind `[` (C2-W-088), and the comparison of that text starts behind the box.
     * Returns false where there is no such box.
     */
    private function escapeTaskBox(Node $e, Node $a): bool
    {
        if ($e->kind !== NodeType::ListItem || $e->field('task') !== null || $a->field('task') === null) {
            return false;
        }
        $lead = (($e->children()[0] ?? null)?->children() ?? [])[0] ?? null;
        if ($lead?->kind !== NodeType::Text || !str_starts_with($lead->value ?? '', Atom::OPEN) || !$this->escapeAt($lead, 0)) {
            return false;
        }
        // C2-W-088 Stage B: the box opener is a reported construct, so every `[` of its leaf block takes the bulk escape.
        if ($this->c->stageB) {
            Check::add($this->c->constructs, $this->c->last());
        }
        $this->c->boxed = $lead;
        $this->c->misaligned = true;

        return true;
    }

    /**
     * C2-X-082: the caption of a claimed fence is compared as that of a code block. Returns false where the fences differ.
     */
    private function compareClaimedFence(Node $e, Node $a): bool
    {
        $sources = new BlockSources($this->c->w, $this->c->hardDiv);
        $caption = $e->kind === NodeType::BlockExtension ? $sources->caption($e) : null;
        if ($caption === null || !$sources->sameBlock($e, $a)) {
            return false;
        }
        $parsed = ($a->slot('caption') ?? [])[0] ?? null;
        if ($parsed === null) {
            $this->c->losses[] = [$caption, null];
        } else {
            $this->compareBlock($caption, $parsed);
        }

        return true;
    }

    /**
     * Compares one block with its parse. Returns false where the blocks behind it cannot be compared.
     */
    public function compareBlock(Node $e, Node $a, bool $absorbed = false): bool
    {
        $sources = new BlockSources($this->c->w, $this->c->hardDiv);
        if ($this->c->w->isLost($e) || $this->compareClaimedFence($e, $a) || $sources->readBack($e, $a)) {
            return true;
        }
        if ($e->type !== $a->type) {
            // A line-block line can be read as a comment fence instead of as text.
            if ($e->kind === NodeType::Line && $a->kind === NodeType::Comment) {
                $this->escapeLineStart($e->children(), 0, $e);
            } else {
                $this->blockMismatch($e, $a);
            }

            return false;
        }
        $marks = $this->c->spanMarks;
        $flags = $this->c->flags;
        if ($e->kind === NodeType::Table) {
            $this->c->spanMarks = self::hasSpanMarks($e) || self::hasSpanMarks($a);
        }
        if ($e->kind === NodeType::TableCell) {
            $this->c->flags |= Spell::IN_CELL;
        }
        $consumed = $this->reportConsumedAttributeLine($e, $a);
        if (!$this->escapeTaskBox($e, $a)) {
            $this->compareFields($e, $a);
        }
        // A content that ended early in another block keeps nothing of this one from being compared.
        $this->c->cut = false;
        if (self::isInlineParent($e)) {
            $outerStop = $this->c->stopNode;
            $this->c->stopNode = null;
            $this->compareInlines($consumed === 0 ? $e->children() : array_slice($e->children(), $consumed), $a->children(), $e);
            if (($this->c->stageB && isset(self::LEAF_BLOCKS[$e->type])) || ($this->c->stopNode !== null && $this->c->w->kindRounds)) {
                $this->c->unheld()->report($e, $a);
            }
            $this->c->stopNode = $outerStop ?? $this->c->stopNode;
        } else {
            $hard = $this->c->hardDiv;
            $this->c->hardDiv = $hard || $sources->isHardDiv($a);
            $this->compareChildren($e, $a, $absorbed);
            $this->c->hardDiv = $hard;
        }
        $this->compareSlots($e, $a);
        $this->c->spanMarks = $marks;
        $this->c->flags = $flags;

        return true;
    }

    /**
     * Records the start of `block`, in a container that starts on the line `container` (carve-js `Starts`: paragraphs
     * by place, other blocks by column, and the line of the container of each paragraph).
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $block
     * @param int $offset
     * @param int $container
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     */
    private static function readStart(Node $block, int $offset, int $container, array &$starts): void
    {
        if ($block->line === null || $block->column === null) {
            return;
        }
        $line = $block->line - $offset;
        // The marked writer and nested opener scans use byte offsets.
        $column = $block->start !== null && isset($starts['lineOffsets'][$line])
            ? $block->start - $starts['lineOffsets'][$line]
            : $block->column - 1;
        if ($block->kind === NodeType::Paragraph) {
            $starts['containers'][$line] = [$container, $column];
            $starts['paragraphs'][$line * WriterState::PLACE_COLUMNS + $column] = true;
            [$below, $start] = $block->contentBelow() ?? [0, 0];
            if ($below > 0 && isset($starts['lineOffsets'][$line + $below])) {
                $column = $start - $starts['lineOffsets'][$line + $below];
                $starts['paragraphs'][($line + $below) * WriterState::PLACE_COLUMNS + $column] = true;
            }

            return;
        }
        if ($block->kind === NodeType::Line) {
            $starts['lineBlockLines'][$line] = true;

            return;
        }
        $starts['columns'][$line][$column] = true;
        if ($block->kind === NodeType::Div) {
            $starts['firstDiv'] = min($starts['firstDiv'], $line);
        }
    }

    /**
     * The starts of the blocks below the parse `node`.
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param int $offset
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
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
        if ($value[0] === Shape::PIPE && strpos($value, Shape::PIPE, 1) === false) {
            return false;
        }

        return !str_contains(Position::ORDERED_PREFIX, $value[0]) || count(self::openerOffsets($value)) > 1;
    }

    /**
     * C2-W-090, C2-W-099: the character that takes the backslash of a block that starts at `at`.
     */
    private static function nestedOpener(string $value, int $at): int
    {
        if ($at >= strlen($value)) {
            return $at;
        }
        if (substr($value, $at, 2) === Tables::SMART_SOURCES['en_dash']) {
            return $at + Position::HYPHEN_OFFSET;
        }

        return $at + strspn($value, Position::ORDERED_PREFIX, $at);
    }

    /**
     * Whether the escapes of this round already touch `node`.
     */
    public function isPending(?Node $node): bool
    {
        return $node?->kind === NodeType::Text && isset($this->c->marks[spl_object_id($node)]);
    }
}
