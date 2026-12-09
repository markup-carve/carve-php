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

    public function __construct(private readonly PlanLeaf $leaf)
    {
    }

    private function code(int $at): int
    {
        return $this->leaf->codes[$at] ?? -1;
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

    private function bracedComment(int $at): bool
    {
        return ($this->leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && $this->leaf->commentIs($at, PlanLeaf::BRACED_COMMENT);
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

    private function previousOfNode(int $at): ?int
    {
        $type = $this->leaf->ownerType($at);
        $kind = $this->leaf->kinds[$at];
        if ($kind === PlanLeaf::ATOM && $type === NodeType::SmartPunctuation) {
            return self::lastCodePoint(self::smartGlyph($this->leaf->read, $this->leaf->nodeAt($at)));
        }
        if ($kind === PlanLeaf::OPEN) {
            return -1;
        }
        if ($kind === PlanLeaf::CLOSE) {
            return self::AFTER_NODE;
        }
        if ($kind !== PlanLeaf::ATOM || ($this->leaf->owners[$at] ?? null) === null || $type === NodeType::Comment) {
            return null;
        }
        if ($type === NodeType::NonBreakingSpace) {
            return 0xA0;
        }

        return in_array($type, self::KINDS_SOFT_BREAK_HARD_BREAK, true) ? 10 : self::AFTER_NODE;
    }

    private function previousOf(int $from): ?int
    {
        $at = $from;
        while ($at >= 0 && $this->bracedComment($at)) {
            $at--;
        }
        if ($at < 0) {
            return -1;
        }
        if ($this->leaf->kinds[$at] !== PlanLeaf::TEXT) {
            return $this->previousOfNode($at);
        }
        $code = $this->leaf->codes[$at];
        if (!self::surrogate($code)) {
            return $code;
        }
        $high = $this->code($at - 1);
        if ($code < 0xDC00 || $high < 0xD800 || $high >= 0xDC00 || ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT) {
            return null;
        }

        return ($high - 0xD800) * 0x400 + $code - 0xDC00 + 0x10000;
    }

    private function nextOf(int $from): ?int
    {
        $at = $from;
        $count = count($this->leaf->codes);
        while ($at < $count && $this->bracedComment($at)) {
            $at++;
        }
        if ($at >= $count) {
            return -1;
        }
        $code = $this->leaf->codes[$at];
        if (!self::surrogate($code)) {
            return $code;
        }
        $low = $this->code($at + 1);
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
    private function singleKind(int $end, int $previous, int $next): ?string
    {
        $at = $end;
        $count = count($this->leaf->codes);
        while ($at < $count && $this->bracedComment($at)) {
            $at++;
        }
        $byNode = $at < count($this->leaf->kinds) && $this->leaf->kinds[$at] !== PlanLeaf::TEXT;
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
     * @param int $at
     * @param int $end
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    private function readsBack(int $at, int $end, Node|array $node): bool
    {
        $read = $this->leaf->read;
        if (!$read->is($node, NodeType::SmartPunctuation)) {
            return false;
        }
        $previous = $this->previousOf($at - 1);
        $next = $this->nextOf($end);
        if ($previous === null || $next === null) {
            return false;
        }
        $source = $read->source($node) ?? '';
        if ($source === '"') {
            return (self::quoteOpens($previous) ? 'left_double_quote' : 'right_double_quote') === $read->smartKind($node);
        }
        if ($source === "'") {
            return $this->singleKind($end, $previous, $next) === $read->smartKind($node);
        }

        return !self::runCharacter($previous) && !self::runCharacter($next);
    }

    /**
     * @param int $at
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    public function checkSmart(int $at, Node|array $node): void
    {
        $end = $at;
        $count = count($this->leaf->codes);
        while (
            $end < $count && $this->leaf->kinds[$end] === PlanLeaf::ATOM
            && $this->leaf->owners[$end] === $this->leaf->owners[$at]
        ) {
            $end++;
        }
        if ($this->readsBack($at, $end, $node)) {
            return;
        }
        if ($at > 0 && $this->dashUnit($at) && $this->dashUnit($at - 1)) {
            return;
        }
        if (!$this->dashRunReadsBack($at, $end)) {
            $this->leaf->undecide('smart punctuation');
        }
    }

    private function dashUnit(int $at): bool
    {
        return ($this->leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && $this->code($at) === 45
            && $this->leaf->ownerIs($at, NodeType::SmartPunctuation)
            && in_array($this->leaf->read->smartKind($this->leaf->nodeAt($at)), [self::EN_DASH, self::EM_DASH], true);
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

    private function dashRunReadsBack(int $at, int $end): bool
    {
        if (!$this->dashUnit($at)) {
            return false;
        }
        $stop = $end;
        $count = count($this->leaf->codes);
        while ($stop < $count && $this->dashUnit($stop)) {
            $stop++;
        }
        $previous = $this->previousOf($at - 1);
        $next = $this->nextOf($stop);
        if ($previous === null || $next === null || self::runCharacter($previous) || self::runCharacter($next)) {
            return false;
        }
        $kinds = [];
        for ($unit = $at; $unit < $stop; $unit++) {
            if (
                ($this->leaf->owners[$unit - 1] ?? null) !== $this->leaf->owners[$unit]
                && $this->leaf->ownerIs($unit, NodeType::SmartPunctuation)
            ) {
                $kinds[] = $this->leaf->read->smartKind($this->leaf->nodeAt($unit));
            }
        }
        $expected = self::dashKinds($stop - $at);

        return $kinds === $expected;
    }
}
