<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;

/**
 * A cohesive part of the respell check.
 *
 * @internal
 */
trait RespellCrossings
{
    /**
     * The id of `node` for the keys of the probes: one per node object.
     */
    private static function nodeIdOf(WriterState $w, Node $node): int
    {
        $key = spl_object_id($node);
        if (!isset($w->shared->nodeIds[$key])) {
            // The map keys by object id, so the node stays alive while the write runs, as a key of a carve-js Map does.
            $w->shared->held[] = $node;
            $w->shared->nodeIds[$key] = count($w->shared->nodeIds);
        }

        return $w->shared->nodeIds[$key];
    }

    /**
     * The text `value` that stands in a probe for markup beside `anchor`. A probe made again must see the same node.
     */
    public static function standIn(WriterState $w, Node $anchor, string $role, string $value): Node
    {
        $name = "{$role} {$value}";

        $id = spl_object_id($anchor);
        if (!isset($w->shared->standIns[$id])) {
            $w->shared->held[] = $anchor;
        }

        return $w->shared->standIns[$id][$name] ??= Node::text($value);
    }

    /**
     * The state a probe reads, as a key.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param string $site
     * @param int $flags
     */
    private function probeKey(Node $e, array $expected, int $flags, string $site): string
    {
        $w = $this->c->w;
        $parts = [$site, $flags, $w->kindRounds, self::nodeIdOf($w, $e), $this->nodeState($e)];
        foreach ($expected as $node) {
            $parts[] = self::nodeIdOf($w, $node);
        }
        $pending = $expected;
        while (($node = array_pop($pending)) !== null) {
            array_push($pending, ...$node->writtenInlines());
            $state = $this->nodeState($node);
            if ($state !== null) {
                $parts[] = self::nodeIdOf($w, $node);
                $parts[] = $state;
            }
        }

        return (string)json_encode($parts);
    }

    /**
     * What the writer and the comparison `c` hold for `node`, or null where it holds nothing.
     *
     * @return list<mixed>|null
     */
    private function nodeState(Node $node): ?array
    {
        $w = $this->c->w;
        $id = spl_object_id($node);
        $escapes = $node->kind === NodeType::Text ? ($w->escapes[$id] ?? null) : null;
        $marks = $node->kind === NodeType::Text ? ($this->c->marks[$id] ?? null) : null;
        $form = $w->forms[$id] ?? null;
        $keys = $w->lostKeys[$id] ?? null;
        $lost = isset($w->lost[$id]);
        if ($escapes === null && $marks === null && $form === null && $keys === null && !$lost) {
            return null;
        }

        return [$escapes, $marks, $form, $keys, $lost];
    }

    /**
     * C2-W-088: the content of `e`, written and parsed on its own, holds a construct that the tree does not. A content
     * that does not read as one paragraph tells nothing.
     */
    private function escapeContentConstruct(Node $e): bool
    {
        $c = $this->c;
        $children = $e->children();
        if ($children === []) {
            return false;
        }
        $word = self::standIn($c->w, $e, 'word', 'x');
        $flat = array_map(
            static fn (Node $node): Node => $node->kind === NodeType::SoftBreak ? self::standIn($c->w, $node, 'space', ' ') : $node,
            $children,
        );
        // A content that starts with a line break reads as a paragraph only behind the word.
        $variants = $children[0]->isBreak()
            ? [[$word, ...$children], [$word, ...$flat]]
            : [$children, [$word, ...$children], [$word, ...$flat]];
        foreach ($variants as $expected) {
            $found = $this->probeEscapes($e, $expected, $this->c->compare()->contentFlags($e), 'content', static fn (): bool => true);
            if ($found !== null) {
                return $found;
            }
        }

        return false;
    }

    /**
     * C2-W-088: a construct that opens in the content of the paired node `es[i]` and runs on over its closing mark
     * into the inlines behind it keeps the node from forming. The content, the closing mark as text and the inlines
     * behind it are probed together.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeAcrossCloser(array $es, int $i): bool
    {
        $e = $es[$i];
        $flags = $this->c->compare()->contentFlags($e);
        $suffix = $this->mayCross($e, $flags) ? self::closerOf($this->c->w, $e, $this->c->flags) : null;
        if ($suffix === null) {
            return false;
        }
        $end = $i + 1;
        // A label or a bracket pair can run on over a line break (C2-I-076).
        $esCount = count($es);
        while ($end < $esCount && $end - $i <= self::MAX_ACROSS) {
            $end++;
        }
        $outer = $end === count($es) ? $this->outerInlines($end - $i) : [];
        $closer = self::standIn($this->c->w, $e, 'closer', $suffix);
        $word = self::standIn($this->c->w, $e, 'word', 'x');
        $inlines = [...$e->children(), $closer, ...array_slice($es, $i + 1, $end - $i - 1), ...$outer];
        // The stand-ins take no escape, and neither does a mark of the node in its content (C2-W-069).
        $mark = Compare::CLOSING_MARKS[$e->type] ?? null;
        $marks = $outer !== [] ? $this->aroundMarks($mark) : '';
        $takes = self::acrossCloserTakes($e, $outer, $closer, $word, $mark, $marks);
        $before = count($this->c->escapes);
        // A note's content is read behind its sigil, which the probe stands in for with a mark that opens nothing.
        $sigil = $e->kind === NodeType::InlineFootnote ? self::standIn($this->c->w, $e, 'sigil', ';') : null;
        $found = $this->probeAcrossCloser($e, $inlines, $flags, $sigil, $word, $takes);
        if ($found && $outer !== []) {
            $this->reportOpeners($before);
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $outer
     * @param string $marks
     * @param string|null $mark
     * @param \MarkupCarve\Carve\Writer\Check\Node $word
     * @param \MarkupCarve\Carve\Writer\Check\Node $closer
     *
     * @return \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool
     */
    private static function acrossCloserTakes(
        Node $e,
        array $outer,
        Node $closer,
        Node $word,
        ?string $mark,
        string $marks,
    ): Closure {
        $behind = [];
        foreach ($outer as $node) {
            foreach ($node->kind === NodeType::Text ? [$node] : Compare::textsBelow($node) as $text) {
                $behind[spl_object_id($text)] = true;
            }
        }
        $own = [];
        foreach (Compare::textsBelow($e, true) as $text) {
            $own[spl_object_id($text)] = true;
        }

        return static function (Node $node, int $at) use ($closer, $word, $behind, $own, $mark, $marks): bool {
            $char = ($node->value ?? '')[$at] ?? '';

            return $node !== $closer && $node !== $word && !isset($behind[spl_object_id($node)])
                && !(isset($own[spl_object_id($node)]) && $char === $mark) && ($char === '' || !str_contains($marks, $char));
        };
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $inlines
     * @param \MarkupCarve\Carve\Writer\Check\Node $word
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $sigil
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function probeAcrossCloser(
        Node $e,
        array $inlines,
        int $flags,
        ?Node $sigil,
        Node $word,
        Closure $takes,
    ): bool {
        if ($sigil !== null) {
            $unlessSigil = static fn (Node $node, int $at): bool => $node !== $sigil && $takes($node, $at);

            return $this->probeEscapes($e, [$sigil, ...$inlines], $flags, 'across', $unlessSigil) === true;
        }

        return $this->probeEscapes($e, $inlines, $flags, 'across', $takes) === true
            || $this->probeEscapes($e, [$word, ...$inlines], $flags, 'across', $takes) === true;
    }

    /**
     * A span whose attribute block holds a line break forms in no spelling (C2-I-040, C2-I-028).
     */
    private static function unformable(Node $node, int $flags): bool
    {
        if ($node->kind !== NodeType::Span || ($flags & Spell::IN_CELL) !== 0) {
            return false;
        }

        return self::holdsBreak($node->field('attrs'));
    }

    /**
     * Whether a key or value of the attributes `attrs` holds a line break, which its brace block then holds.
     */
    private static function holdsBreak(mixed $attrs): bool
    {
        if (is_string($attrs)) {
            return strpbrk($attrs, "\r\n") !== false;
        }
        if (!is_array($attrs)) {
            return false;
        }
        foreach ($attrs as $key => $value) {
            if (self::holdsBreak((string)$key) || self::holdsBreak($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Neither `e` nor a node around it can form, so no escape makes one form.
     */
    private function noneForms(Node $e): bool
    {
        if (!self::unformable($e, $this->c->flags) || $this->c->formsAround) {
            return false;
        }
        foreach ($this->c->around as [$list, $at, $flags]) {
            if (!self::unformable($list[$at], $flags)) {
                return false;
            }
        }

        return true;
    }

    private static function isPairedMark(Node $node): bool
    {
        return isset(self::PAIRED_MARKS[$node->type]) && $node->hasChildren();
    }

    /**
     * Whether a construct can open in the content of `e` and run on over its closer.
     */
    private function mayCross(Node $e, int $flags): bool
    {
        if ((!self::isPairedMark($e) && $e->kind !== NodeType::Span && $e->kind !== NodeType::InlineFootnote) || !$e->hasChildren()) {
            return false;
        }
        $opens = false;
        foreach (Compare::textsBelow($e, true) as $text) {
            $opens = $opens || self::opensAcross($text->value ?? '');
        }
        if (!$opens) {
            return false;
        }

        return $e->kind !== NodeType::Link || self::canCrossLinkCloser($this->c->w, $e->children(), $flags);
    }

    /**
     * The opener of a construct that runs on over the closers around its node is reported; any other is a trial.
     */
    private function reportOpeners(int $from): void
    {
        foreach (array_slice($this->c->escapes, $from) as $escape) {
            $char = ($escape->node->value ?? '')[$escape->at] ?? '';
            if ($char !== '' && str_contains(self::ACROSS_OPENERS, $char)) {
                Check::add($this->c->reported, $escape);
            }
        }
    }

    /**
     * At the end of its list, the construct runs on over the closers of the nodes around it and the inlines behind
     * them, up to `MAX_ACROSS` nodes in all.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function outerInlines(int $taken): array
    {
        $inlines = [];
        for ($k = count($this->c->around) - 1; $k >= 0 && $taken <= self::MAX_ACROSS; $k--) {
            [$list, $at, $flags] = $this->c->around[$k];
            $owner = $list[$at];
            $suffix = self::closerOf($this->c->w, $owner, $flags);
            if ($suffix === null) {
                break;
            }
            $inlines[] = self::standIn($this->c->w, $owner, 'closer', self::closingStandIn($owner, $suffix));
            $end = $at + 1;
            $listCount = count($list);
            while ($end < $listCount && $taken <= self::MAX_ACROSS) {
                $inlines[] = $list[$end++];
                $taken++;
            }
            if ($end < count($list)) {
                break;
            }
        }

        return $inlines;
    }

    /**
     * The mark `mark` and those of the paired nodes around the content under comparison.
     */
    private function aroundMarks(?string $mark): string
    {
        $marks = $mark ?? '';
        foreach ($this->c->around as [$list, $at]) {
            $owner = $list[$at];
            if (self::isPairedMark($owner) && $owner->kind !== NodeType::Link) {
                $marks .= Compare::CLOSING_MARKS[$owner->type] ?? '';
            }
        }

        return $marks;
    }

    /**
     * A closing mark of an outer node pairs with nothing in the probe, so it stands in as characters that open nothing.
     */
    private static function closingStandIn(Node $node, string $suffix): string
    {
        return isset(Compare::BRACKETED[$node->type]) || $node->kind === NodeType::Link ? $suffix : str_repeat(';', strlen($suffix));
    }

    /**
     * The markup that closes a paired or bracketed node, as it is written: its spelling behind its content, or null.
     */
    private static function closerOf(WriterState $w, Node $node, int $flags): ?string
    {
        $type = $node->type;
        if ((!isset(self::PAIRED_MARKS[$type]) && !isset(Compare::BRACKETED[$type])) || !$node->hasChildren()) {
            return null;
        }
        $spelled = $w->spell->inlines($w, [$node], $flags);
        $content = $w->spell->inlines($w, $node->children(), ($flags & ~Spell::AT_PAIRED_END) | Compare::contentFlag($type));
        if ($type === 'link') {
            return substr($spelled, 1 + strlen($content));
        }
        if (isset(self::PAIRED_MARKS[$type])) {
            return substr($spelled, strlen($spelled) - intdiv(strlen($spelled) - strlen($content), 2));
        }
        $start = $type === 'inline_footnote' ? 2 : (strpos($spelled, Atom::OPEN) === false ? 0 : (int)strpos($spelled, Atom::OPEN) + 1);

        return $start > 0 && substr($spelled, $start, strlen($content)) === $content ? substr($spelled, $start + strlen($content)) : null;
    }

    /**
     * The terminal link of a nested chain has no markup that can expose another label opener.
     */
    private static function settledTerminal(Node $link): bool
    {
        $children = $link->children();
        foreach ($children as $child) {
            if ($child->kind === NodeType::Link) {
                return true;
            }
        }

        return count($children) === 1 && $children[0]->kind === NodeType::Text;
    }

    /**
     * Whether bare text contains another construct opener or an unclosed bracket.
     */
    private static function textCanCross(WriterState $w, Node $node, int $flags, int &$brackets): bool
    {
        $escaped = array_flip($w->escapesOf($node));
        $value = $node->value ?? '';
        for ($at = 0, $length = strlen($value); $at < $length; $at++) {
            if (isset($escaped[$at]) || (($flags & Spell::IN_CELL) !== 0 && $value[$at] === Shape::PIPE)) {
                continue;
            }
            $char = $value[$at];
            if (str_contains('`<{$:', $char)) {
                return true;
            }
            if ($char === Atom::OPEN) {
                $brackets++;
            } elseif ($char === Atom::CLOSE && $brackets > 0) {
                $brackets--;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param int $flags
     */
    private static function canCrossLinkCloser(WriterState $w, array $children, int $flags): bool
    {
        $brackets = 0;
        $pending = array_reverse(array_map(static fn (Node $node): array => [$node, $flags], $children));
        while (($item = array_pop($pending)) !== null) {
            [$node, $itemFlags] = $item;
            if ($node->kind === NodeType::Link) {
                if (!self::settledTerminal($node) || self::canCrossLinkCloser($w, $node->children(), $itemFlags | Spell::IN_BRACKET)) {
                    return true;
                }

                continue;
            }
            if ($node->kind === NodeType::Text) {
                if (self::textCanCross($w, $node, $itemFlags, $brackets)) {
                    return true;
                }

                continue;
            }
            if ($node->kind !== NodeType::Strong && $node->kind !== NodeType::Emphasis) {
                return true;
            }
            $inside = $itemFlags | ($node->kind === NodeType::Strong ? Spell::IN_STRONG : Spell::IN_EMPHASIS);
            $kids = $node->children();
            for ($at = count($kids) - 1; $at >= 0; $at--) {
                $pending[] = [$kids[$at], $inside];
            }
        }

        return $brackets !== 0;
    }

    private static function opensAcross(string $value): bool
    {
        foreach (str_split(self::ACROSS_OPENERS) as $opener) {
            if (str_contains($value, $opener)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-047, C2-I-048: whether `value` holds `mark` where its neighbors let it open or close.
     */
    private static function holdsPairingMark(string $value, string $mark): bool
    {
        for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
            if ($at === 0 || $at === strlen($value) - 1) {
                return true;
            }
            $before = Chars::before($value, $at);
            $after = Chars::at($value, $at + 1);
            if (Marks::canOpen($before, $after) || Marks::canClose($before, $after)) {
                return true;
            }
        }

        return false;
    }
}
