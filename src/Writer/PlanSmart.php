<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\QuoteRule;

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
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     */
    private static function smartGlyph(NodeRead $read, ?Node $node): string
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
     * What a quote sees of the node at `$at` behind it (`QuoteNeighbor::first()`), null where that is left to the repair.
     */
    private function nextNode(int $at): ?int
    {
        $kind = $this->leaf->kinds[$at];
        if ($kind !== PlanLeaf::ATOM) {
            return match ($kind) {
                PlanLeaf::CLOSE => -1,
                PlanLeaf::ESCAPE => $this->code($at + 1),
                default => QuoteRule::NODE,
            };
        }

        return match ($this->leaf->ownerType($at)) {
            NodeType::Comment => null,
            NodeType::SmartPunctuation => $this->leaf->codes[$at],
            NodeType::SoftBreak, NodeType::HardBreak, NodeType::NonBreakingSpace => 0x20,
            default => QuoteRule::NODE,
        };
    }

    /**
     * C2-I-104, C2-I-105: the kind a straight quote reads back as. A node behind it is no word character, so it makes no
     * apostrophe; a digit written by a node is left to the repair.
     */
    private function quoteKind(string $source, int $end, int $previous, int $next): ?string
    {
        $at = $end;
        $count = count($this->leaf->codes);
        while ($at < $count && $this->bracedComment($at)) {
            $at++;
        }
        if ($at >= $count || $this->leaf->kinds[$at] === PlanLeaf::TEXT) {
            return self::textQuoteKind($source, $previous, $next);
        }
        if ($source === Tables::SMART_SOURCES['left_single_quote'] && $next >= 48 && $next <= 57) {
            return null;
        }
        $neighbor = $this->nextNode($at);

        return $neighbor === null && QuoteRule::readsNext($previous)
            ? null : self::textQuoteKind($source, $previous, $neighbor ?? -1);
    }

    /**
     * C2-I-104, C2-I-105: the parser's quote test (`Finisher::quote()`).
     */
    public static function textQuoteKind(string $source, int $previous, int $next): string
    {
        if ($source === Tables::SMART_SOURCES['left_double_quote']) {
            return QuoteRule::opens($previous, $next) ? 'left_double_quote' : 'right_double_quote';
        }

        if (($next >= 48 && $next <= 57) || (Chars::isWord($previous) && Chars::isWord($next))) {
            return 'apostrophe';
        }

        return QuoteRule::opens($previous, $next) ? 'left_single_quote' : 'right_single_quote';
    }

    /**
     * @param int $at
     * @param int $end
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function readsBack(int $at, int $end, Node $node): bool
    {
        $read = $this->leaf->read;
        if (!$node instanceof SmartPunctuation) {
            return false;
        }
        $previous = $this->previousOf($at - 1);
        $next = $this->nextOf($end);
        if ($previous === null || $next === null) {
            return false;
        }
        $source = $read->source($node) ?? '';
        if (isset(Atom::QUOTE_MARKS[$source])) {
            return $this->quoteKind($source, $end, $previous, $next) === $read->smartKind($node);
        }

        return !isset(Atom::RUN_CODES[$previous]) && !isset(Atom::RUN_CODES[$next]);
    }

    /**
     * @param int $at
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    public function checkSmart(int $at, Node $node): void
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
        return ($this->leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && $this->code($at) === Atom::HYPHEN_CODE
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
        $em = strlen(Tables::SMART_SOURCES[self::EM_DASH]);
        $en = strlen(Tables::SMART_SOURCES[self::EN_DASH]);
        while ($rest % $em !== 0 && $rest % $en !== 0) {
            $kinds[] = self::EM_DASH;
            $rest -= $em;
        }
        $kind = $rest % $em === 0 ? self::EM_DASH : self::EN_DASH;
        for ($count = intdiv($rest, $kind === self::EM_DASH ? $em : $en); $count > 0; $count--) {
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
        if ($previous === null || $next === null || isset(Atom::RUN_CODES[$previous]) || isset(Atom::RUN_CODES[$next])) {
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
