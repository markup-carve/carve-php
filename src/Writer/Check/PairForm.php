<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * C2-W-069, C2-W-070: whether an emphasis or strong node is written braced whatever stands around it (carve-js
 * write-inline.ts `bracedPair` with `kindsBelow`, `edgeComment`, `edgeSpace`, `pairingMark` and `edgeMark`). The
 * rounds ask for the braced form of the others where their bare form does not read back (`forms`).
 *
 * @internal
 */
final class PairForm
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK_NON_BREAKING_SPACE = [NodeType::SoftBreak, NodeType::HardBreak, NodeType::NonBreakingSpace];

    /**
     * @var array<string, string>
     */
    private const MARKS = Marks::BARE;

    /**
     * The kinds whose source ends without a closer of its own.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const OPEN_ENDED = [
        NodeType::Mention, NodeType::Tag, NodeType::Abbreviation, NodeType::SmallCaps, NodeType::InlineExtension,
    ];

    /**
     * Whether `node` is braced for its content or its place, given the emphasis and strong nodes that hold it.
     */
    public function bracedAnyway(Node $node, bool $inEmphasis, bool $inStrong): bool
    {
        $mark = self::MARKS[$node->type] ?? null;
        if ($mark === null) {
            return false;
        }
        $inside = $node->kind === NodeType::Emphasis ? $inEmphasis : $inStrong;
        $parent = $node->kind === NodeType::Emphasis
            ? ($inStrong ? self::MARKS[NodeType::Strong->value] : null)
            : ($inEmphasis ? self::MARKS[NodeType::Emphasis->value] : null);

        return $inside || $this->holdsKind($node, $node->kind) || $this->edgeComment($node) || $this->edgeSpace($node)
            || $this->needsProtection($node, $mark, $parent);
    }

    /**
     * C2-W-069 (carve#6579 Stage B): the content holds a mark that can pair with the bare opener or closer. A sole text
     * without the mark cannot.
     */
    private function needsProtection(Node $node, string $mark, ?string $parent): bool
    {
        $children = $node->children();
        $only = count($children) === 1 ? $children[0] : null;
        if ($only?->kind === NodeType::Text && !str_contains($only->value ?? '', $mark)) {
            return false;
        }

        return $this->pairingMark($node, $mark) || $this->nestedPairingMark($node, $mark) || $this->wordJoinedMark($node, $mark)
            || $this->nestedEdgeMark($node, $mark) || ($parent !== null && $this->parentMarkAtEdge($node, $parent))
            || $this->edgeMark($node, $mark);
    }

    /**
     * C2-I-007: the content of a node written in brackets pairs only within them. C2-W-116: a qualified extension can
     * write its fallback.
     */
    private function ownScope(Node $node): bool
    {
        if (!in_array($node->kind, Position::NESTED_BARRIERS_KINDS, true)) {
            return false;
        }
        $extension = $node->kind === NodeType::InlineExtension ? $node->readonly() : null;

        return !$extension instanceof InlineExtension || !str_contains($extension->name, Position::QUALIFIED_NAME_SEPARATOR);
    }

    /**
     * A mark in a text of a nested span can pair with the bare closer of `node`.
     */
    private function nestedPairingMark(Node $node, string $mark): bool
    {
        $pending = array_filter($node->children(), static fn (Node $child): bool => $child->kind !== NodeType::Text);
        while (($child = array_pop($pending)) !== null) {
            if ($this->ownScope($child)) {
                continue;
            }
            if ($child->kind === NodeType::Text && $this->pairingText($child->value ?? '', $mark)) {
                return true;
            }
            array_push($pending, ...$child->children());
        }

        return false;
    }

    /**
     * A mark of a nested text pairs at either end of the text, or where it closes before a space.
     */
    private function pairingText(string $value, string $mark): bool
    {
        $last = strlen($value) - 1;
        for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
            if ($at === 0 || $at === $last) {
                return true;
            }
            if (!$this->isBoundarySpace($this->before($value, $at)) && $this->isBoundarySpace($this->after($value, $at + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mark of the pair around `node` at both edges of its content must stay inside the braced form.
     */
    private function parentMarkAtEdge(Node $node, string $parent): bool
    {
        $children = $node->children();
        $count = count($children);
        if ($count < 2) {
            return false;
        }
        $first = $children[0];
        $last = $children[$count - 1];

        return $first->kind === NodeType::Text && str_starts_with($first->value ?? '', $parent)
            && $last->kind === NodeType::Text && str_ends_with($last->value ?? '', $parent);
    }

    /**
     * A text of a nested span that starts or ends with the mark can expose it beside the bare closer.
     */
    private function nestedEdgeMark(Node $node, string $mark): bool
    {
        foreach ($node->children() as $child) {
            if ($child->kind === NodeType::Text || $this->ownScope($child)) {
                continue;
            }
            foreach ($child->children() as $nested) {
                $value = $nested->value ?? '';
                if ($nested->kind === NodeType::Text && (str_starts_with($value, $mark) || str_ends_with($value, $mark))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A mark between two word characters makes the bare pair read as a word path.
     */
    private function wordJoinedMark(Node $node, string $mark): bool
    {
        foreach ($node->children() as $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $value = $child->value ?? '';
            if ($value === '') {
                continue;
            }
            $last = strlen($value) - 1;
            for ($at = strpos($value, $mark, 1); $at !== false && $at < $last; $at = strpos($value, $mark, $at + 1)) {
                if ($this->isWordCharacter($this->before($value, $at)) && $this->isWordCharacter($this->after($value, $at + 1))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a node of type `type` stands anywhere below `node` (C2-W-070).
     */
    private function holdsKind(Node $node, ?NodeType $type): bool
    {
        foreach ($node->children() as $child) {
            $kinds = $child->suppliedKinds();
            $holds = $kinds === null ? $this->holdsKind($child, $type) : in_array($type?->value, $kinds, true);
            if ($child->kind === $type || $holds) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-023, C2-I-024: a line comment that starts the content of a span or ends before its closer does so only in the
     * braced form, whose opener is a content start and whose closer ends the comment.
     */
    private function edgeComment(Node $node): bool
    {
        $children = $node->children();
        $first = $children[0] ?? null;
        $last = $children[count($children) - 1] ?? null;

        return ($first?->kind === NodeType::Comment && $first->field('form') === 'line')
            || ($last?->kind === NodeType::Comment && $last->field('form') === 'line');
    }

    /**
     * C2-W-069, C2-I-047, C2-I-048, C2-I-050: content that starts with a space, a line break or a joining mark, or ends
     * with a space or a line break, leaves the bare opener or closer unable to pair.
     */
    private function edgeSpace(Node $node): bool
    {
        $children = $node->children();
        $first = $children[0] ?? null;
        $last = $children[count($children) - 1] ?? null;
        if ($first?->kind === NodeType::Text) {
            if (preg_match('/^[ \t\n\x{A0}\p{M}\x{200D}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u', $first->value ?? '') === 1) {
                return true;
            }
        } elseif ($first?->kind === NodeType::SoftBreak || $first?->kind === NodeType::NonBreakingSpace) {
            return true;
        }
        if ($last?->kind === NodeType::Text) {
            $value = $last->value ?? '';

            return $value === '' || preg_match('/[ \t\n\x{A0}]$/u', $value) === 1;
        }

        return in_array($last?->kind, self::KINDS_SOFT_BREAK_HARD_BREAK_NON_BREAKING_SPACE, true);
    }

    /**
     * C2-W-069, C2-I-049: a content text that starts or ends with the node's own mark glues it to the bare opener or
     * closer, and the run of two reads as text.
     */
    private function edgeMark(Node $node, string $mark): bool
    {
        $children = $node->children();
        $first = $children[0] ?? null;
        $last = $children[count($children) - 1] ?? null;
        if ($first?->kind === NodeType::Text && str_starts_with($first->value ?? '', $mark)) {
            return true;
        }
        if ($last?->kind !== NodeType::Text) {
            return false;
        }
        $value = $last->value ?? '';
        $end = strlen($value) - 1;

        // C2-I-055: behind a `{` the mark is a braced opener, one token that makes no run with the closer.
        return $end >= 0 && $value[$end] === $mark && ($end > 0 ? ($value[$end - 1] ?? '') : '') !== Marks::LBRACE;
    }

    /**
     * C2-W-069: a text of the content holds the node's own mark where it would pair. Marks at the edges of a text are
     * left to the rounds, which see their neighbors.
     */
    private function pairingMark(Node $node, string $mark): bool
    {
        $children = $node->children();
        foreach ($children as $index => $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $value = $child->value ?? '';
            if ($value === '') {
                continue;
            }
            $next = $children[$index + 1] ?? null;
            if ($next?->kind === NodeType::SmartPunctuation && $this->loneMarkAtEnd($value, $mark)) {
                return true;
            }
            if ($this->splitOpeningMark($children, $index, $mark) || $this->openingTextMark($value, $mark)) {
                return true;
            }
            if ($this->splitCloseMark($value, $mark, $next)) {
                return true;
            }
            for ($at = strpos($value, $mark . Marks::RBRACE, 1); $at !== false; $at = strpos($value, $mark . Marks::RBRACE, $at + 1)) {
                $previous = $value[$at - 1];
                // C2-I-049, C2-I-055: a run is text, and behind a `{` the mark is a braced opener.
                if ($previous !== $mark && $previous !== Marks::LBRACE && !$this->isBoundarySpace($this->before($value, $at))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the mark that starts the text at `index` can open behind the closer of the atom or span before it.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $index
     * @param string $mark
     */
    private function splitOpeningMark(array $nodes, int $index, string $mark): bool
    {
        $value = $nodes[$index]->value ?? '';
        $before = $nodes[$index - 1] ?? null;
        if ($before === null || !str_starts_with($value, $mark) || in_array($before->kind, self::OPEN_ENDED, true)) {
            return false;
        }
        $behind = $nodes[$index + 1] ?? null;
        $next = $this->after($value . ($behind?->kind === NodeType::Text ? $behind->value ?? '' : ''), 1);
        if ($next === '' || $next === $mark || $this->isBoundarySpace($next) || Chars::isGlue(Chars::at($next, 0))) {
            return false;
        }
        $previous = $before->kind === NodeType::Text ? $this->before($before->value ?? '', strlen($before->value ?? '')) : Marks::RBRACE;

        return $previous !== '' && $previous !== $mark && $previous !== Marks::LBRACE && !$this->isWordCharacter($previous);
    }

    /**
     * A mark split from the smart punctuation behind it can pair in the bare form. C2-I-049, C2-I-055: a run and a
     * braced opener cannot.
     */
    private function loneMarkAtEnd(string $value, string $mark): bool
    {
        $previous = strlen($value) > 1 ? $value[-2] : '';

        return str_ends_with($value, $mark) && $previous !== $mark && $previous !== Marks::LBRACE;
    }

    private function openingTextMark(string $value, string $mark): bool
    {
        $length = strlen($value);
        for ($at = strpos($value, $mark, 1); $at !== false && $at + 1 < $length; $at = strpos($value, $mark, $at + 1)) {
            $previous = $this->before($value, $at);
            $following = $this->after($value, $at + 1);
            if (
                $previous !== $mark && $previous !== Marks::LBRACE && !$this->isWordCharacter($previous)
                && !$this->isBoundarySpace($following) && $following !== $mark
            ) {
                return true;
            }
        }

        return false;
    }

    private function splitCloseMark(string $value, string $mark, ?Node $next): bool
    {
        $length = strlen($value);
        if (
            $next?->kind !== NodeType::Text || !str_starts_with($next->value ?? '', Marks::RBRACE)
            || $length <= 1 || $value[$length - 1] !== $mark
        ) {
            return false;
        }
        $previous = $value[$length - 2];

        return $previous !== $mark && $previous !== Marks::LBRACE && !$this->isBoundarySpace($this->before($value, $length - 1));
    }

    /**
     * The character of `value` that ends before byte `at`, or '' at the start.
     */
    private function before(string $value, int $at): string
    {
        return preg_match('/(.)$/su', substr($value, 0, $at), $match) === 1 ? $match[1] : '';
    }

    /**
     * The character of `value` that starts at byte `at`, or '' at the end.
     */
    private function after(string $value, int $at): string
    {
        return preg_match('/^(.)/su', substr($value, $at), $match) === 1 ? $match[1] : '';
    }

    private function isBoundarySpace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\u{A0}";
    }

    private function isWordCharacter(string $char): bool
    {
        return $char !== '' && preg_match('/^[\p{L}\p{N}]$/u', $char) === 1;
    }
}
