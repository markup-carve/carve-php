<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\Chars;

/**
 * Delimiter pairing of one planned leaf.
 *
 * @phpstan-type Token \MarkupCarve\Carve\Writer\PlanToken
 *
 * @internal
 */
final class PlanPairs
{
    /**
     * @var string
     */
    public const MARKS = '*+,-/=^_~';

    /**
     * @var int
     */
    public const DELIMITER = 0;

    /**
     * @var int
     */
    public const BRACED_OPEN = 1;

    /**
     * @var int
     */
    public const BRACED_CLOSE = 2;

    /**
     * @var int
     */
    public const ENTER = 3;

    /**
     * @var int
     */
    private const LEAVE = 4;

    /**
     * @var int
     */
    public const CAN_OPEN = 1;

    /**
     * @var int
     */
    public const CAN_CLOSE = 2;

    /**
     * @var int
     */
    public const BETWEEN_WORDS = 4;

    /**
     * @var int
     */
    public const BARE_CLASS = 9;

    /**
     * @var int
     */
    public const BARRIER = 11;

    /**
     * @var int
     */
    public const DEAD = 12;

    /**
     * @var int
     */
    public const DEPTH_CAP = 200;

    /**
     * @var string
     */
    private const MIXED = "\0mixed";

    /**
     * @var string
     */
    private const JOINING = '\\!^$`{';

    /**
     * @var int
     */
    private const TEXT_PAIR_ROUNDS = 4;

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const DELIMITED = [
        NodeType::Emphasis, NodeType::Strong, NodeType::Underline, NodeType::Strike, NodeType::Highlight,
        NodeType::Superscript, NodeType::Subscript, NodeType::Insert, NodeType::Delete,
    ];

    /**
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<int, int> $escaped
     */
    public function __construct(private readonly PlanLeaf $leaf, private array $escaped)
    {
    }

    /**
     * @return array<int, int>
     */
    public function escaped(): array
    {
        return $this->escaped;
    }

    private function code(int $at): int
    {
        return $this->leaf->codes[$at] ?? -1;
    }

    private static function markIndex(int $code): int
    {
        if ($code < 0 || $code >= 128) {
            return -1;
        }
        $index = strpos(self::MARKS, chr($code));

        return $index === false ? -1 : $index;
    }

    private function ownerOf(int $start, int $end): ?string
    {
        $kind = $this->leaf->kinds[$start];
        $owner = $kind === PlanLeaf::OPEN || $kind === PlanLeaf::CLOSE ? $this->leaf->owners[$start] : null;
        for ($at = $start + 1; $at < $end; $at++) {
            $other = in_array($this->leaf->kinds[$at], [PlanLeaf::OPEN, PlanLeaf::CLOSE], true) ? $this->leaf->owners[$at] : null;
            if ($other !== $owner || ($owner !== null && $this->leaf->kinds[$at] !== $kind)) {
                return self::MIXED;
            }
        }

        return $owner;
    }

    private function bracedComment(int $at): bool
    {
        return ($this->leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && $this->leaf->commentIs($at, PlanLeaf::BRACED_COMMENT);
    }

    private function codeBefore(int $at): int
    {
        $pos = $at - 1;
        while ($pos >= 0 && $this->bracedComment($pos)) {
            $pos--;
        }
        if ($pos < 0) {
            return -1;
        }
        $code = $this->leaf->codes[$pos];
        if ($code >= 0xDC00 && $code < 0xE000 && $pos > 0) {
            $high = $this->leaf->codes[$pos - 1];

            return ($high - 0xD800) * 0x400 + $code - 0xDC00 + 0x10000;
        }

        return $code;
    }

    private function codeAfter(int $at): int
    {
        $pos = $at;
        $count = count($this->leaf->codes);
        while ($pos < $count && $this->bracedComment($pos)) {
            $pos++;
        }
        if ($pos >= $count) {
            return -1;
        }
        $code = $this->leaf->codes[$pos];
        if ($code === 92 && $this->code($pos + 1) === 32 && $this->leaf->kinds[$pos] === PlanLeaf::ATOM) {
            return 0xA0;
        }
        if ($code >= 0xD800 && $code < 0xDC00 && $pos + 1 < $count) {
            $low = $this->leaf->codes[$pos + 1];

            return ($code - 0xD800) * 0x400 + $low - 0xDC00 + 0x10000;
        }

        return $code;
    }

    public function flanking(int $at): int
    {
        $before = $this->codeBefore($at);
        $after = $this->codeAfter($at + 1);
        $wordBefore = Chars::isWord($before);
        $wordAfter = Chars::isWord($after);
        $flags = $wordBefore && $wordAfter ? self::BETWEEN_WORDS : 0;
        if (!$wordBefore && !Chars::isSpace($after)) {
            $flags |= self::CAN_OPEN;
        }
        if (!Chars::isSpace($before) && !$wordAfter) {
            $flags |= self::CAN_CLOSE;
        }

        return $flags;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     * @param int $flags
     * @param int $mark
     * @param int $end
     * @param int $start
     * @param int $kind
     */
    private static function addToken(PlanTokens $tokens, int $kind, int $start, int $end, int $mark, int $flags): void
    {
        $tokens[] = new PlanToken($kind, $start, $end, $mark, $flags);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     * @param int $at
     */
    private function bareMark(PlanTokens $tokens, int $at): int
    {
        $codes = $this->leaf->codes;
        $code = $codes[$at];
        $last = $at;
        $count = count($codes);
        while (
            $last + 1 < $count && $codes[$last + 1] === $code && ($this->escaped[$last + 1] ?? 0) === 0
            && $this->leaf->kinds[$last + 1] !== PlanLeaf::ATOM
        ) {
            $last++;
        }
        $closer = $last + 1 < $count && $codes[$last + 1] === 125 && $this->leaf->kinds[$last + 1] !== PlanLeaf::ATOM;
        $mark = self::markIndex($code);
        if ($last > $at) {
            if ($closer) {
                self::addToken($tokens, self::BRACED_CLOSE, $last, $last + 2, $mark, 0);
            }

            return $closer ? $last + 2 : $last + 1;
        }
        if (Chars::isGlue($this->codeAfter($at + 1))) {
            return $at + 1;
        }
        $flags = $this->flanking($at);
        if ($closer) {
            self::addToken($tokens, self::BRACED_CLOSE, $at, $at + 2, $mark, $flags);
        } elseif ($flags !== 0) {
            self::addToken($tokens, self::DELIMITER, $at, $at + 1, $mark, $flags);
        }

        return $closer ? $at + 2 : $at + 1;
    }

    /**
     * @param int $at
     */
    private function plain(int $at): bool
    {
        return $at < count($this->leaf->codes) && ($this->escaped[$at] ?? 0) === 0
            && $this->leaf->kinds[$at] !== PlanLeaf::ATOM && $this->leaf->kinds[$at] !== PlanLeaf::ESCAPE;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     * @param int $at
     */
    private function bracketToken(PlanTokens $tokens, int $at): bool
    {
        $kind = $this->leaf->kinds[$at];
        $code = $this->leaf->codes[$at];
        if ($kind === PlanLeaf::OPEN && $code === 91) {
            self::addToken($tokens, self::ENTER, $at, $at + 1, -1, 0);

            return true;
        }
        if ($kind === PlanLeaf::CLOSE && $code === 93) {
            self::addToken($tokens, self::LEAVE, $at, $at + 1, -1, 0);

            return true;
        }

        return false;
    }

    private function rawCodePoint(int $at): int
    {
        $code = $this->code($at);
        $low = $this->code($at + 1);

        return $code >= 0xD800 && $code < 0xDC00 && $low >= 0xDC00 && $low < 0xE000
            ? ($code - 0xD800) * 0x400 + $low - 0xDC00 + 0x10000 : $code;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     * @param int $at
     */
    private function scanAt(PlanTokens $tokens, int $at): int
    {
        $codes = $this->leaf->codes;
        $code = $codes[$at];
        if ($this->bracketToken($tokens, $at)) {
            return $at + 1;
        }
        if ($code === 123 && $this->plain($at + 1)) {
            $mark = self::markIndex($codes[$at + 1] ?? 0);
            if ($mark >= 0 && !Chars::isGlue($this->rawCodePoint($at + 2))) {
                self::addToken($tokens, self::BRACED_OPEN, $at, $at + 2, $mark, 0);

                return $at + 2;
            }
        }
        if ($code === 47 || $code === 42) {
            return $this->bareMark($tokens, $at);
        }
        $mark = self::markIndex($code);
        if ($mark >= 0 && $this->plain($at + 1) && ($codes[$at + 1] ?? -1) === 125) {
            self::addToken($tokens, self::BRACED_CLOSE, $at, $at + 2, $mark, 0);

            return $at + 2;
        }

        return $at + 1;
    }

    /**
     * @return \MarkupCarve\Carve\Writer\PlanTokens
     */
    private function scan(): PlanTokens
    {
        $tokens = new PlanTokens();
        for ($at = 0, $count = count($this->leaf->codes); $at < $count;) {
            $kind = $this->leaf->kinds[$at];
            if ($kind === PlanLeaf::ESCAPE) {
                $at += 2;
            } elseif ($kind === PlanLeaf::ATOM || ($this->escaped[$at] ?? 0) !== 0 || ($this->leaf->opaque[$at] ?? false)) {
                $at++;
            } else {
                $at = $this->scanAt($tokens, $at);
            }
        }

        return $tokens;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     *
     * @return array<string, true>|null
     */
    private function formedNodes(PlanTokens $tokens): ?array
    {
        $formed = [];
        foreach ($tokens as $token) {
            if ($token->kind === self::ENTER || $token->kind === self::LEAVE) {
                continue;
            }
            $this->leaf->cursor = $token->start;
            $owner = $this->ownerOf($token->start, $token->end);
            if ($owner === self::MIXED) {
                return null;
            }
            if ($token->pair < 0) {
                continue;
            }
            $pair = $tokens[$token->pair];
            if ($owner === null || $this->ownerOf($pair->start, $pair->end) !== $owner) {
                return null;
            }
            $formed[$owner] = true;
        }

        return $formed;
    }

    private function closerOf(int $at, string $owner): int
    {
        for ($unit = $at + 1, $count = count($this->leaf->codes); $unit < $count; $unit++) {
            if ($this->leaf->kinds[$unit] === PlanLeaf::CLOSE && $this->leaf->owners[$unit] === $owner) {
                return $unit;
            }
        }

        return -1;
    }

    private function respell(int $at, string $owner): void
    {
        $close = $this->closerOf($at, $owner);
        $type = $this->leaf->ownerType($at);
        if (!in_array($type, [NodeType::Emphasis, NodeType::Strong], true) || $close < 0) {
            $this->leaf->undecide('mark of the tree does not pair');

            return;
        }
        $before = $at > 0 && $this->leaf->kinds[$at - 1] === PlanLeaf::TEXT ? $this->code($at - 1) : -1;
        $intrinsic = ($this->flanking($at) & self::CAN_OPEN) === 0
            || ($this->flanking($close) & self::CAN_CLOSE) === 0;
        if (!$intrinsic || ($before >= 0 && $before < 128 && str_contains(self::JOINING, chr($before)))) {
            $this->leaf->undecide('mark of the tree does not pair');

            return;
        }
        $this->leaf->respell[] = $owner;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     *
     * @return array<int, int>|null
     */
    private function textPairOpeners(PlanTokens $tokens): ?array
    {
        $openers = [];
        foreach ($tokens as $token) {
            if (in_array($token->kind, [self::ENTER, self::LEAVE], true) || $token->pair < 0) {
                continue;
            }
            $pair = $tokens[$token->pair];
            if ($pair->start < $token->start) {
                continue;
            }
            $owner = $this->ownerOf($token->start, $token->end);
            if ($owner !== null) {
                if ($owner === self::MIXED || $this->ownerOf($pair->start, $pair->end) !== $owner) {
                    return null;
                }

                continue;
            }
            if ($this->ownerOf($pair->start, $pair->end) !== null) {
                return null;
            }
            $openers[] = $token->start;
        }

        return $openers;
    }

    /**
     * @param int $from
     */
    private function escapedBracketFrom(int $from): bool
    {
        if ($from < 0) {
            return false;
        }
        for ($at = $from, $count = count($this->leaf->codes); $at < $count; $at++) {
            if (($this->escaped[$at] ?? 0) === 1 && $this->leaf->codes[$at] === 91) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PlanTokens $tokens
     * @param \MarkupCarve\Carve\Writer\PlanPairStack $s
     */
    private function beyondCap(PlanTokens $tokens, PlanPairStack $s): bool
    {
        $count = count($this->leaf->codes);
        $inside = array_fill(0, $count, 0);
        $open = 0;
        $brackets = 0;
        for ($at = 0; $at < $count; $at++) {
            if ($this->leaf->kinds[$at] === PlanLeaf::TEXT && $this->leaf->codes[$at] === 91) {
                $open++;
                $brackets = max($brackets, $open);
            } elseif ($this->leaf->kinds[$at] === PlanLeaf::TEXT && $this->leaf->codes[$at] === 93 && $open > 0) {
                $open--;
            }
            if ($open > 0) {
                $inside[$at] = 1;
            }
        }
        $stuck = 0;
        foreach ($tokens as $token) {
            if (
                $inside[$token->start] === 1 && ($token->kind === self::BRACED_OPEN
                || ($token->kind === self::DELIMITER && ($token->flags & self::CAN_OPEN) !== 0))
            ) {
                $stuck++;
            }
        }
        $extra = $brackets + $stuck + $this->imageMarks();

        return $extra > 0 && $s->peak + $extra >= self::DEPTH_CAP;
    }

    private function imageMarks(): int
    {
        $most = 0;
        $count = 0;
        for ($at = 0, $length = count($this->leaf->codes); $at < $length; $at++) {
            $owner = $this->leaf->kinds[$at] === PlanLeaf::ATOM && $this->leaf->ownerIs($at, NodeType::Image)
                ? $this->leaf->owners[$at] : null;
            if ($owner === null || ($at > 0 && $this->leaf->owners[$at - 1] !== $owner)) {
                $count = 0;
            }
            $code = $this->leaf->codes[$at];
            if (
                $owner !== null && (($code >= 33 && $code <= 47) || ($code >= 58 && $code <= 64)
                || ($code >= 91 && $code <= 96) || ($code >= 123 && $code <= 126))
            ) {
                $count++;
                $most = max($most, $count);
            }
        }

        return $most;
    }

    private function settledPairs(): ?PlanPairStack
    {
        $tokens = $this->scan();
        $s = PlanPairStack::pairAll($tokens);
        for ($round = 0;; $round++) {
            $openers = $this->textPairOpeners($s->tokens);
            if ($openers === null) {
                return null;
            }
            if ($openers === []) {
                break;
            }
            if ($round === self::TEXT_PAIR_ROUNDS) {
                return null;
            }
            foreach ($openers as $opener) {
                $this->escaped[$opener] = 1;
            }
            $tokens = $this->scan();
            $s = PlanPairStack::pairAll($tokens);
        }

        return $s;
    }

    public function checkPairs(): void
    {
        $s = $this->settledPairs();
        if ($s === null) {
            $this->leaf->undecide('text pairs');

            return;
        }
        $tokens = $s->tokens;
        if (
            $s->demoted || $this->escapedBracketFrom($s->fullAt)
            || $this->beyondCap($tokens, $s)
        ) {
            $this->leaf->undecide('depth cap');

            return;
        }
        $formed = $this->formedNodes($tokens);
        if ($formed === null) {
            $this->leaf->undecide('text pairs');

            return;
        }
        for ($at = 0, $count = count($this->leaf->codes); $at < $count && $this->leaf->undecided === null; $at++) {
            $this->leaf->cursor = $at;
            $owner = $this->leaf->owners[$at];
            if (
                $this->leaf->kinds[$at] !== PlanLeaf::OPEN || !in_array($this->leaf->ownerType($at), self::DELIMITED, true)
                || isset($formed[$owner])
            ) {
                continue;
            }
            if ($this->leaf->codes[$at] === 123) {
                $this->leaf->undecide('mark of the tree does not pair');

                return;
            }
            $this->respell($at, $owner);
        }
    }
}
