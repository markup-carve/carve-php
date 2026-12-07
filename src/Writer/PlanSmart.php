<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Chars;

/**
 * Internal engine type.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class PlanSmart
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @var string
     */
    private const RUN_CHARACTERS = '!+-.<=>()';

    /**
     * C2-I-104: what the reader sees behind a closing mark or an atom (`Finisher::NODE_END`).
     *
     * @var int
     */
    private const AFTER_NODE = 0x110000;

    /**
     * @var string
     */
    private const EN_DASH = 'en_dash';

    /**
     * @var string
     */
    private const EM_DASH = 'em_dash';

    private static function code(PlanLeaf $leaf, int $at): int
    {
        return $leaf->codes[$at] ?? -1;
    }

    private static function quoteOpens(int $previous): bool
    {
        return Chars::isSpace($previous) || $previous === 0x2018 || $previous === 0x201C
            || PlanCharacterClasses::contains($previous, PlanCharacterClasses::QUOTE_OPENS_AFTER);
    }

    private static function surrogate(int $code): bool
    {
        return $code >= 0xD800 && $code < 0xE000;
    }

    private static function lastCodePoint(?string $text): ?int
    {
        return $text === null || $text === '' ? null : Chars::before($text, strlen($text));
    }

    private static function bracedComment(PlanLeaf $leaf, int $at): bool
    {
        return ($leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && $leaf->commentIs($at, PlanLeaf::BRACED_COMMENT);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    private static function smartGlyph(NodeRead $read, Node|array|null $node): string
    {
        $glyph = $read->glyph($node);
        if ($glyph !== null) {
            return $glyph;
        }
        $kind = $read->smartKind($node);
        if (isset(Tables::SMART_GLYPHS[$kind])) {
            return Tables::SMART_GLYPHS[$kind];
        }
        foreach (Tables::SMART_RUNS as [$name, $run]) {
            if ($name === $kind) {
                return $run;
            }
        }

        return $read->source($node) ?? '';
    }

    private static function previousOfNode(PlanLeaf $leaf, int $at): ?int
    {
        $type = $leaf->ownerType($at);
        $kind = $leaf->kinds[$at];
        if ($kind === PlanLeaf::ATOM && $type === NodeType::SmartPunctuation) {
            return self::lastCodePoint(self::smartGlyph($leaf->read, $leaf->nodeAt($at)));
        }
        if ($kind === PlanLeaf::OPEN) {
            return -1;
        }
        if ($kind === PlanLeaf::CLOSE) {
            return self::AFTER_NODE;
        }
        if ($kind !== PlanLeaf::ATOM || ($leaf->owners[$at] ?? null) === null || $type === NodeType::Comment) {
            return null;
        }
        if ($type === NodeType::NonBreakingSpace) {
            return 0xA0;
        }

        return in_array($type, self::KINDS_SOFT_BREAK_HARD_BREAK, true) ? 10 : self::AFTER_NODE;
    }

    private static function previousOf(PlanLeaf $leaf, int $from): ?int
    {
        $at = $from;
        while ($at >= 0 && self::bracedComment($leaf, $at)) {
            $at--;
        }
        if ($at < 0) {
            return -1;
        }
        if ($leaf->kinds[$at] !== PlanLeaf::TEXT) {
            return self::previousOfNode($leaf, $at);
        }
        $code = $leaf->codes[$at];
        if (!self::surrogate($code)) {
            return $code;
        }
        $high = self::code($leaf, $at - 1);
        if ($code < 0xDC00 || $high < 0xD800 || $high >= 0xDC00 || ($leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT) {
            return null;
        }

        return ($high - 0xD800) * 0x400 + $code - 0xDC00 + 0x10000;
    }

    private static function nextOf(PlanLeaf $leaf, int $from): ?int
    {
        $at = $from;
        $count = count($leaf->codes);
        while ($at < $count && self::bracedComment($leaf, $at)) {
            $at++;
        }
        if ($at >= $count) {
            return -1;
        }
        $code = $leaf->codes[$at];
        if (!self::surrogate($code)) {
            return $code;
        }
        $low = self::code($leaf, $at + 1);
        if ($code >= 0xDC00 || $low < 0xDC00 || $low >= 0xE000) {
            return null;
        }

        return ($code - 0xD800) * 0x400 + $low - 0xDC00 + 0x10000;
    }

    /**
     * C2-I-104, C2-I-105: the parser's single quote test (`Finisher::quote()`).
     */
    private static function singleQuoteKind(int $previous, int $next): string
    {
        if (($next >= 48 && $next <= 57) || (Chars::isWord($previous) && Chars::isWord($next))) {
            return 'apostrophe';
        }

        return self::quoteOpens($previous) ? 'left_single_quote' : 'right_single_quote';
    }

    /**
     * C2-I-105: the kind a single quote reads back as. A node behind it is no neighbor, so a word character it writes
     * makes no apostrophe; a digit written by a node is left to the repair.
     */
    private static function singleKind(PlanLeaf $leaf, int $end, int $previous, int $next): ?string
    {
        $at = $end;
        $count = count($leaf->codes);
        while ($at < $count && self::bracedComment($leaf, $at)) {
            $at++;
        }
        $byNode = $at < count($leaf->kinds) && $leaf->kinds[$at] !== PlanLeaf::TEXT;
        if ($byNode && $next >= 48 && $next <= 57) {
            return null;
        }

        return self::singleQuoteKind($previous, $byNode ? -1 : $next);
    }

    public static function textQuoteKind(string $source, int $previous, int $next): string
    {
        if ($source === '"') {
            return self::quoteOpens($previous) ? 'left_double_quote' : 'right_double_quote';
        }

        return self::singleQuoteKind($previous, $next);
    }

    private static function runCharacter(int $code): bool
    {
        return $code >= 0 && $code < 128 && str_contains(self::RUN_CHARACTERS, chr($code));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param int $at
     * @param int $end
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    private static function readsBack(PlanLeaf $leaf, int $at, int $end, Node|array $node): bool
    {
        $read = $leaf->read;
        if (!$read->is($node, NodeType::SmartPunctuation)) {
            return false;
        }
        $previous = self::previousOf($leaf, $at - 1);
        $next = self::nextOf($leaf, $end);
        if ($previous === null || $next === null) {
            return false;
        }
        $source = $read->source($node) ?? '';
        if ($source === '"') {
            return (self::quoteOpens($previous) ? 'left_double_quote' : 'right_double_quote') === $read->smartKind($node);
        }
        if ($source === "'") {
            return self::singleKind($leaf, $end, $previous, $next) === $read->smartKind($node);
        }

        return !self::runCharacter($previous) && !self::runCharacter($next);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param int $at
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    public static function checkSmart(PlanLeaf $leaf, int $at, Node|array $node): void
    {
        $end = $at;
        $count = count($leaf->codes);
        while (
            $end < $count && $leaf->kinds[$end] === PlanLeaf::ATOM
            && $leaf->owners[$end] === $leaf->owners[$at]
        ) {
            $end++;
        }
        if (self::readsBack($leaf, $at, $end, $node)) {
            return;
        }
        if ($at > 0 && self::dashUnit($leaf, $at) && self::dashUnit($leaf, $at - 1)) {
            return;
        }
        if (!self::dashRunReadsBack($leaf, $at, $end)) {
            $leaf->undecide('smart punctuation');
        }
    }

    private static function dashUnit(PlanLeaf $leaf, int $at): bool
    {
        return ($leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && self::code($leaf, $at) === 45
            && $leaf->ownerIs($at, NodeType::SmartPunctuation)
            && in_array($leaf->read->smartKind($leaf->nodeAt($at)), [self::EN_DASH, self::EM_DASH], true);
    }

    /**
     * @return array<int, string>
     */
    private static function dashKinds(int $length): array
    {
        $kinds = [];
        $rest = $length;
        while ($rest % 3 !== 0 && $rest % 2 !== 0) {
            $kinds[] = self::EM_DASH;
            $rest -= 3;
        }
        $kind = $rest % 3 === 0 ? self::EM_DASH : self::EN_DASH;
        for ($count = intdiv($rest, $kind === self::EM_DASH ? 3 : 2); $count > 0; $count--) {
            $kinds[] = $kind;
        }

        return $kinds;
    }

    private static function dashRunReadsBack(PlanLeaf $leaf, int $at, int $end): bool
    {
        if (!self::dashUnit($leaf, $at)) {
            return false;
        }
        $stop = $end;
        $count = count($leaf->codes);
        while ($stop < $count && self::dashUnit($leaf, $stop)) {
            $stop++;
        }
        $previous = self::previousOf($leaf, $at - 1);
        $next = self::nextOf($leaf, $stop);
        if ($previous === null || $next === null || self::runCharacter($previous) || self::runCharacter($next)) {
            return false;
        }
        $kinds = [];
        for ($unit = $at; $unit < $stop; $unit++) {
            if (
                ($leaf->owners[$unit - 1] ?? null) !== $leaf->owners[$unit]
                && $leaf->ownerIs($unit, NodeType::SmartPunctuation)
            ) {
                $kinds[] = $leaf->read->smartKind($leaf->nodeAt($unit));
            }
        }
        $expected = self::dashKinds($stop - $at);

        return $kinds === $expected;
    }
}
