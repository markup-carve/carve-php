<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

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
    private const MARKS = ['emphasis' => '/', 'strong' => '*'];

    /**
     * Whether `node` is braced for its content or its place, given the emphasis and strong nodes that hold it.
     */
    public static function bracedAnyway(Node $node, bool $inEmphasis, bool $inStrong): bool
    {
        $mark = self::MARKS[$node->type] ?? null;
        if ($mark === null) {
            return false;
        }
        $inside = $mark === '/' ? $inEmphasis : $inStrong;
        $parent = $mark === '/' ? ($inStrong ? '*' : null) : ($inEmphasis ? '/' : null);

        return $inside || self::holdsKind($node, $node->kind) || self::edgeComment($node) || self::edgeSpace($node)
            || self::needsProtection($node, $mark, $parent);
    }

    /**
     * C2-W-069 (carve#6579 Stage B): the content holds a mark that can pair with the bare opener or closer. A sole text
     * without the mark cannot.
     */
    private static function needsProtection(Node $node, string $mark, ?string $parent): bool
    {
        $children = $node->children();
        $only = count($children) === 1 ? $children[0] : null;
        if ($only?->kind === NodeType::Text && !str_contains($only->value ?? '', $mark)) {
            return false;
        }

        return self::pairingMark($node, $mark) || self::nestedPairingMark($node, $mark) || self::wordJoinedMark($node, $mark)
            || self::nestedEdgeMark($node, $mark) || ($parent !== null && self::parentMarkAtEdge($node, $parent))
            || self::edgeMark($node, $mark);
    }

    /**
     * A mark in a text of a nested span can pair with the bare closer of `node`.
     */
    private static function nestedPairingMark(Node $node, string $mark): bool
    {
        $pending = array_filter($node->children(), static fn (Node $child): bool => $child->kind !== NodeType::Text);
        while (($child = array_pop($pending)) !== null) {
            if ($child->kind === NodeType::Text && self::pairingText($child->value ?? '', $mark)) {
                return true;
            }
            array_push($pending, ...$child->children());
        }

        return false;
    }

    /**
     * A mark of a nested text pairs at either end of the text, or where it closes before a space.
     */
    private static function pairingText(string $value, string $mark): bool
    {
        $last = strlen($value) - 1;
        for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
            if ($at === 0 || $at === $last) {
                return true;
            }
            if (!self::isBoundarySpace(self::before($value, $at)) && self::isBoundarySpace(self::after($value, $at + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mark of the pair around `node` at both edges of its content must stay inside the braced form.
     */
    private static function parentMarkAtEdge(Node $node, string $parent): bool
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
    private static function nestedEdgeMark(Node $node, string $mark): bool
    {
        foreach ($node->children() as $child) {
            if ($child->kind === NodeType::Text) {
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
    private static function wordJoinedMark(Node $node, string $mark): bool
    {
        foreach ($node->children() as $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $value = $child->value ?? '';
            $last = strlen($value) - 1;
            for ($at = strpos($value, $mark, 1); $at !== false && $at < $last; $at = strpos($value, $mark, $at + 1)) {
                if (self::isWordCharacter(self::before($value, $at)) && self::isWordCharacter(self::after($value, $at + 1))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a node of type `type` stands anywhere below `node` (C2-W-070).
     */
    private static function holdsKind(Node $node, ?NodeType $type): bool
    {
        foreach ($node->children() as $child) {
            if ($child->kind === $type || self::holdsKind($child, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-023, C2-I-024: a line comment that starts the content of a span or ends before its closer does so only in the
     * braced form, whose opener is a content start and whose closer ends the comment.
     */
    private static function edgeComment(Node $node): bool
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
    private static function edgeSpace(Node $node): bool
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
    private static function edgeMark(Node $node, string $mark): bool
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
        return $end >= 0 && $value[$end] === $mark && ($end > 0 ? ($value[$end - 1] ?? '') : '') !== '{';
    }

    /**
     * C2-W-069: a text of the content holds the node's own mark where it would pair. Marks at the edges of a text are
     * left to the rounds, which see their neighbors.
     */
    private static function pairingMark(Node $node, string $mark): bool
    {
        $children = $node->children();
        foreach ($children as $index => $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $value = $child->value ?? '';
            $next = $children[$index + 1] ?? null;
            // A mark split from the smart punctuation behind it can pair in the bare form.
            if ($next?->kind === NodeType::SmartPunctuation && str_ends_with($value, $mark)) {
                return true;
            }
            if (self::openingTextMark($value, $mark) || self::splitCloseMark($value, $mark, $children[$index + 1] ?? null)) {
                return true;
            }
            for ($at = strpos($value, $mark . '}', 1); $at !== false; $at = strpos($value, $mark . '}', $at + 1)) {
                $previous = $value[$at - 1];
                // C2-I-049, C2-I-055: a run is text, and behind a `{` the mark is a braced opener.
                if ($previous !== $mark && $previous !== '{' && !self::isBoundarySpace(self::before($value, $at))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function openingTextMark(string $value, string $mark): bool
    {
        $length = strlen($value);
        for ($at = strpos($value, $mark, 1); $at !== false && $at + 1 < $length; $at = strpos($value, $mark, $at + 1)) {
            $previous = self::before($value, $at);
            $following = self::after($value, $at + 1);
            if (
                $previous !== $mark && $previous !== '{' && !self::isWordCharacter($previous)
                && !self::isBoundarySpace($following) && $following !== $mark
            ) {
                return true;
            }
        }

        return false;
    }

    private static function splitCloseMark(string $value, string $mark, ?Node $next): bool
    {
        $length = strlen($value);
        if ($next?->kind !== NodeType::Text || !str_starts_with($next->value ?? '', '}') || $length <= 1 || $value[$length - 1] !== $mark) {
            return false;
        }
        $previous = $value[$length - 2];

        return $previous !== $mark && $previous !== '{' && !self::isBoundarySpace(self::before($value, $length - 1));
    }

    /**
     * The character of `value` that ends before byte `at`, or '' at the start.
     */
    private static function before(string $value, int $at): string
    {
        return preg_match('/(.)$/su', substr($value, 0, $at), $match) === 1 ? $match[1] : '';
    }

    /**
     * The character of `value` that starts at byte `at`, or '' at the end.
     */
    private static function after(string $value, int $at): string
    {
        return preg_match('/^(.)/su', substr($value, $at), $match) === 1 ? $match[1] : '';
    }

    private static function isBoundarySpace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\u{A0}";
    }

    private static function isWordCharacter(string $char): bool
    {
        return $char !== '' && preg_match('/^[\p{L}\p{N}]$/u', $char) === 1;
    }
}
