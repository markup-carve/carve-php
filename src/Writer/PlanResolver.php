<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * The punctuation resolvers of the JavaScript writer plan, in source order.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 * @phpstan-type CommentDepth array{brackets: int, textBrackets: int, textBraces: int, bracesByMark: array<int, int>}
 *
 * @internal
 */
final class PlanResolver
{
    use PlanResolverLines;
    use PlanResolverAtoms;

    /**
     * @var int
     */
    private const NO_REFERENCE = 0;

    /**
     * @var int
     */
    private const REFERENCE = 1;

    /**
     * @var int
     */
    private const UNREAD = 2;

    /**
     * @var int
     */
    private const LONGEST_BLOCK = 256;

    /**
     * @var string
     */
    private const MARKS = Marks::MARKS;

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const HOSTS = [
        NodeType::Span, NodeType::Link, NodeType::Image, NodeType::Autolink, NodeType::Code, NodeType::LiteralInline,
        NodeType::Math, NodeType::FootnoteRef, NodeType::InlineFootnote, NodeType::Symbol, NodeType::InlineExtension,
        NodeType::Emphasis, NodeType::Strong, NodeType::Delete, NodeType::Insert, NodeType::Highlight,
        NodeType::Superscript, NodeType::Subscript, NodeType::CriticComment,
    ];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const NO_HOSTS = [
        NodeType::Mention, NodeType::Tag, NodeType::Xref, NodeType::Comment, NodeType::RawInline,
        NodeType::SmartPunctuation, NodeType::SoftBreak, NodeType::HardBreak,
    ];

    /**
     * @var array<int, int>
     */
    private array $escaped = [];

    private ?PlanSigil $sigils = null;

    private ?PlanAngle $angles = null;

    private ?PlanSmart $smart = null;

    private function __construct(private readonly PlanLeaf $leaf)
    {
    }

    private static function ascii(int $code): string
    {
        return $code >= 0 && $code < 128 ? chr($code) : '';
    }

    private function code(int $at): int
    {
        return $this->leaf->codes[$at] ?? -1;
    }

    private static function space(int $code): bool
    {
        return $code === 32 || $code === 9 || $code === 10 || $code === -1;
    }

    private function literal(int $at): bool
    {
        return ($this->escaped[$at] ?? 0) !== 0 || ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::ESCAPE;
    }

    private function undecidedIf(bool $condition, string $why): void
    {
        if ($condition) {
            $this->leaf->undecide($why);
        }
    }

    /**
     * @param int $at
     */
    private function hyphen(int $at): void
    {
        if (($this->escaped[$at] ?? 0) !== 0 && $this->startsName($this->atomStart($at - 1))) {
            $this->undecidedIf($this->code($at + 1) === Atom::HYPHEN_CODE, 'hyphen run');

            return;
        }
        if ($this->code($at - 1) === Atom::HYPHEN_CODE) {
            $this->undecidedIf(($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT, 'hyphen neighbor');

            return;
        }
        $end = $at;
        while ($this->code($end) === Atom::HYPHEN_CODE) {
            if (($this->leaf->kinds[$end] ?? null) !== PlanLeaf::TEXT || $this->literal($end)) {
                $this->leaf->undecide('hyphen run');

                return;
            }
            $end++;
        }
        $before = $this->code($at - 1);
        $after = $this->code($end);
        $closer = $after === Marks::RBRACE_CODE && $this->firstOpen(45) < $at;
        if ($before === Atom::PLUS_CODE) {
            $this->plusHyphen($at, $end, $closer);

            return;
        }
        if (
            $end - $at >= Atom::DASH_MIN && ($before === Marks::LBRACE_CODE || $before === Atom::ARROW_LEFT_CODE
            || $closer || $after === Atom::ARROW_RIGHT_CODE)
        ) {
            $this->leaf->undecide('hyphen neighbor');

            return;
        }
        for ($unit = $at + 1; $unit < $end; $unit += 2) {
            $this->escaped[$unit] = 1;
        }
    }

    /**
     * @param int $at
     * @param int $end
     * @param bool $closer
     */
    private function plusHyphen(int $at, int $end, bool $closer): void
    {
        if (!$closer && $this->plusMinus($at, $end)) {
            $this->escaped[$at - 1] = 1;
        } else {
            $this->leaf->undecide('hyphen neighbor');
        }
    }

    private function firstOpen(int $value): int
    {
        if ($this->leaf->opens === null) {
            $this->leaf->opens = array_fill(0, 128, count($this->leaf->codes));
            for ($at = count($this->leaf->codes) - 2; $at >= 0; $at--) {
                $mark = $this->leaf->codes[$at] === Marks::LBRACE_CODE ? $this->leaf->codes[$at + 1] : 128;
                if ($mark < 128) {
                    $this->leaf->opens[$mark] = $at;
                }
            }
        }

        return $this->leaf->opens[$value] ?? count($this->leaf->codes);
    }

    private function plusMinus(int $at, int $end): bool
    {
        if (
            $end - $at !== 1 || ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT
            || $this->code($end) === Atom::PLUS_CODE
        ) {
            return false;
        }
        $outer = $this->code($at - 2);

        return $outer < 0 || (($this->leaf->kinds[$at - 2] ?? null) === PlanLeaf::TEXT
            && $outer !== Atom::PLUS_CODE && $outer !== Atom::HYPHEN_CODE && $outer !== Marks::LBRACE_CODE);
    }

    /**
     * @param int $at
     */
    private function quote(int $at): void
    {
        if (!$this->literal($at)) {
            $this->escaped[$at] = 1;
        }
    }

    private function dots(int $at): void
    {
        $this->undecidedIf($this->code($at + 1) === Atom::DOT_CODE && $this->code($at + 2) === Atom::DOT_CODE, 'dot run');
    }

    private function behindBracedComment(int $at): bool
    {
        return ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::ATOM
            && $this->leaf->commentIs($at - 1, PlanLeaf::BRACED_COMMENT);
    }

    private function codePointBefore(int $at): int
    {
        $low = $this->code($at);
        if ($low < 0xD800 || $low >= 0xE000) {
            return $low;
        }
        $high = $this->code($at - 1);
        if ($low < 0xDC00 || $high < 0xD800 || $high >= 0xDC00) {
            return -2;
        }

        return ($high - 0xD800) * 0x400 + $low - 0xDC00 + 0x10000;
    }

    /**
     * @param int $at
     */
    private function sigil(int $at): void
    {
        $before = $this->codePointBefore($at - 1);
        if ($before === -2 || $this->behindBracedComment($at)) {
            $this->leaf->undecide('sigil');

            return;
        }
        if ($before >= 0 && Chars::isWord($before)) {
            return;
        }
        $name = ($this->sigils ??= new PlanSigil($this->leaf))->sigilName($at);
        if ($name === PlanSigil::UNKNOWN) {
            $this->leaf->undecide('sigil');
        } elseif ($name === PlanSigil::NAME) {
            $this->escaped[$at] = 1;
        }
    }

    /**
     * @param int $at
     */
    private function colon(int $at): void
    {
        $before = $this->codePointBefore($at - 1);
        if ($before === -2 || $this->behindBracedComment($at)) {
            $this->leaf->undecide('symbol');

            return;
        }
        if ($before >= 0 && Chars::isWord($before)) {
            return;
        }
        $name = ($this->sigils ??= new PlanSigil($this->leaf))->colonName($at);
        if ($name === PlanSigil::UNKNOWN) {
            $this->leaf->undecide('symbol');
        } elseif ($name === PlanSigil::NAME) {
            $this->escaped[$at] = 1;
        }
    }

    private function nextIs(int $at, string $chars): bool
    {
        $next = $this->code($at + 1);

        return $next >= 0 && $next < 128 && str_contains($chars, self::ascii($next));
    }

    /**
     * @param int $at
     */
    private function openedBefore(int $at): int
    {
        if (isset($this->leaf->extensions[$at])) {
            return self::UNREAD;
        }
        if (($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT) {
            return -1;
        }
        if ($this->code($at - 1) === Atom::IMAGE_CODE) {
            return self::UNREAD;
        }

        return (new PlanBrackets($this->leaf, $this->escaped))->isFootnoteCaret($at - 1) ? self::NO_REFERENCE : -1;
    }

    /**
     * @param int $at
     */
    private function footnoteReading(int $at): int
    {
        if ($this->leaf->lastBracket <= $at + 2) {
            return self::NO_REFERENCE;
        }
        $opened = $this->openedBefore($at);

        return $opened >= 0 ? $opened : $this->readFootnoteLabel($at);
    }

    private function readFootnoteLabel(int $at): int
    {
        $blank = true;
        for ($unit = $at + 2, $length = count($this->leaf->codes); $unit < $length; $unit++) {
            $value = $this->leaf->codes[$unit];
            if ($this->leaf->commentIs($unit, PlanLeaf::LINE_COMMENT)) {
                return self::NO_REFERENCE;
            }
            if (!in_array($this->leaf->kinds[$unit], [PlanLeaf::TEXT, PlanLeaf::ESCAPE], true) || $value === 37) {
                return self::UNREAD;
            }
            if ($value === Atom::CLOSE_CODE && ($this->leaf->kinds[$unit - 1] ?? null) !== PlanLeaf::ESCAPE) {
                return $blank ? self::NO_REFERENCE : self::REFERENCE;
            }
            if ($value !== 32 && $value !== 9 && $value !== 10) {
                $blank = false;
            }
        }

        return self::NO_REFERENCE;
    }

    /**
     * @param int $at
     */
    private function footnotePlanned(int $at): bool
    {
        if (
            ($this->leaf->kinds[$at] ?? null) !== PlanLeaf::TEXT
            || ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::ESCAPE
        ) {
            return false;
        }

        return ($this->escaped[$at] ?? 0) !== 0 || $this->footnoteReading($at) === self::NO_REFERENCE;
    }

    /**
     * @param int $at
     */
    private function bracket(int $at): void
    {
        if ($this->literal($at) || !$this->nextIs($at, '^') || $this->leaf->inNote($at)) {
            return;
        }
        $reading = ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT
            ? $this->footnoteReading($at) : self::UNREAD;
        if ($reading === self::UNREAD) {
            $this->leaf->undecide('footnote bracket');
        } elseif ($reading === self::REFERENCE) {
            $this->escaped[$at] = 1;
        }
    }

    private function isHost(int $at): bool
    {
        return in_array($this->leaf->ownerType($at - 1), self::HOSTS, true);
    }

    private function behindHost(int $at): bool
    {
        $kind = $this->leaf->kinds[$at - 1] ?? null;
        if ($kind === PlanLeaf::CLOSE) {
            return true;
        }

        return $kind === PlanLeaf::ATOM
            && !in_array($this->leaf->ownerType($at - 1), self::NO_HOSTS, true);
    }

    private function behindCode(int $at): bool
    {
        return ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::ATOM
            && $this->leaf->ownerIs($at - 1, NodeType::Code);
    }

    private function closesOnLine(int $at): bool
    {
        if ($at < $this->leaf->braceFailEnd) {
            return false;
        }
        $end = $at + 1;
        $length = count($this->leaf->codes);
        while ($end < $length && $this->leaf->codes[$end] !== 10 && $this->leaf->codes[$end] !== Marks::RBRACE_CODE) {
            $end++;
        }
        if (($this->leaf->codes[$end] ?? null) === Marks::RBRACE_CODE) {
            return true;
        }
        $this->leaf->braceFailEnd = $end;

        return false;
    }

    /**
     * @param int $at
     */
    private function hostBlock(int $at): int
    {
        if ($this->nextIs($at, '=')) {
            return PlanLines::UNDECIDED;
        }
        $end = $at;
        $codes = $this->leaf->codes;
        $length = count($codes);
        while (
            $end < $length && $end - $at < self::LONGEST_BLOCK && $codes[$end] !== 10
            && $this->leaf->kinds[$end] === PlanLeaf::TEXT && ($this->escaped[$end] ?? 0) === 0
        ) {
            $end++;
        }
        if ($end - $at >= self::LONGEST_BLOCK) {
            return PlanLines::UNDECIDED;
        }
        $text = $this->writtenText($at, $end);
        if (AttributeParser::read($text, 0, strlen($text), new Attrs()) >= 0) {
            return $this->isHost($at) ? 1 : PlanLines::UNDECIDED;
        }

        return $end === count($this->leaf->codes) || $codes[$end] === 10 ? 0 : PlanLines::UNDECIDED;
    }

    /**
     * @param int $at
     */
    private function brace(int $at): void
    {
        if ($this->literal($at)) {
            return;
        }
        if ($this->opensSnippetUse($at)) {
            $this->escaped[$at] = 1;

            return;
        }
        $marks = $this->behindCode($at) ? Position::AFTER_CODE : Position::NON_KEY_MARKS;
        if (
            $this->behindHost($at) && !$this->nextIs($at, $marks)
            && $this->closesOnLine($at)
        ) {
            $reading = $this->hostBlock($at);
            if ($reading === PlanLines::UNDECIDED) {
                $this->leaf->undecide('attribute block');

                return;
            }
            if ($reading === 1) {
                $this->escaped[$at] = 1;

                return;
            }
        }
        $next = $this->code($at + 1);
        $this->undecidedIf(($next === 37 || $next === 35)
            && $this->lastClose($next) >= $at + ($next === 35 ? 4 : 3), 'brace');
        $opens = ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::ATOM
            && $this->nextIs($at, self::MARKS);
        $this->undecidedIf($opens && $this->lastClose($next) > $at, 'brace');
    }

    /**
     * @param int $at
     */
    private function opensSnippetUse(int $at): bool
    {
        if ($this->code($at + 1) !== Marks::LBRACE_CODE) {
            return false;
        }
        $end = $at + 2;
        $length = count($this->leaf->codes);
        while ($end < $length && self::isUseUnit($this->leaf->codes[$end])) {
            $end++;
        }
        if ($this->code($end) !== Marks::RBRACE_CODE || $this->code($end + 1) !== Marks::RBRACE_CODE) {
            return false;
        }
        for ($unit = $at; $unit <= $end + 1; $unit++) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT || ($this->escaped[$unit] ?? 0) === 1) {
                return false;
            }
        }
        $text = $this->leaf->text($at, $end + 2);

        return Syntax::useEnd($text, 0, strlen($text)) === strlen($text);
    }

    private static function isUseUnit(int $value): bool
    {
        return PlanCharacterClasses::contains($value, Position::SNIPPET_UNITS);
    }

    private function lastClose(int $value): int
    {
        if ($this->leaf->closes === null) {
            $this->leaf->closes = array_fill(0, 128, -1);
            for ($at = count($this->leaf->codes) - 1; $at > 0; $at--) {
                $mark = $this->leaf->codes[$at] === Marks::RBRACE_CODE ? $this->leaf->codes[$at - 1] : 128;
                if ($mark < 128 && $this->leaf->closes[$mark] < 0) {
                    $this->leaf->closes[$mark] = $at;
                }
            }
        }

        return $value < 128 ? ($this->leaf->closes[$value] ?? -1) : -1;
    }

    /**
     * @param int $at
     */
    private function closingBrace(int $at): void
    {
        if ($this->literal($at) || ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ATOM) {
            return;
        }
        $before = $this->code($at - 1);
        $marked = $before >= 0 && $before < 128 && str_contains(self::MARKS, self::ascii($before));
        $this->undecidedIf($marked && $this->firstOpen($before) < $at - 1, 'brace');
    }

    /**
     * @param int $at
     * @param string $chars
     */
    private function runBefore(int $at, string $chars): bool
    {
        $before = $this->code($at - 1);

        return $before >= 0 && $before < 128 && ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT
            && !$this->literal($at - 1) && str_contains($chars, self::ascii($before));
    }

    /**
     * @param int $at
     */
    private function takenFromEquals(int $at): bool
    {
        return $this->code($at) === Atom::EQUALS_CODE && $this->runBefore($at, '=')
            && ($this->code($at + 1) === Atom::ARROW_RIGHT_CODE || $this->code($at - 2) === Atom::ARROW_LEFT_CODE);
    }

    /**
     * @param int $at
     * @param string $inside
     * @param string $seconds
     */
    private function signRun(int $at, string $seconds, string $inside): void
    {
        if ($this->literal($at) || !$this->nextIs($at, $seconds)) {
            return;
        }
        $why = 'mark ' . self::ascii($this->code($at));
        $taken = $this->runBefore($at, $inside) || $this->takenFromEquals($at);
        if ($taken || ($this->leaf->kinds[$at + 1] ?? null) !== PlanLeaf::TEXT) {
            $this->leaf->undecide($why);

            return;
        }
        if ($this->code($at) !== Atom::EQUALS_CODE) {
            $this->escaped[$at] = 1;

            return;
        }
        if ($this->code($at + 1) === Atom::EQUALS_CODE && $this->code($at + 2) === Atom::ARROW_RIGHT_CODE) {
            if (($this->leaf->kinds[$at + 2] ?? null) === PlanLeaf::TEXT) {
                $this->escaped[$at] = 1;
            } else {
                $this->leaf->undecide($why);
            }
        }
    }

    private function continuesAtom(int $at): bool
    {
        return ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::ATOM
            && ($this->leaf->owners[$at - 1] ?? null) === ($this->leaf->owners[$at] ?? null);
    }

    private function treeBracket(int $at): bool
    {
        $kind = $this->leaf->kinds[$at] ?? null;

        return ($this->leaf->codes[$at] ?? null) === Atom::OPEN_CODE && ($kind === PlanLeaf::OPEN
            || ($kind === PlanLeaf::ATOM && !$this->continuesAtom($at)));
    }

    private function opensLink(int $at): bool
    {
        return $this->treeBracket($at) && $this->leaf->ownerIs($at, NodeType::Link);
    }

    private function opensCode(int $at): bool
    {
        return ($this->leaf->kinds[$at] ?? null) === PlanLeaf::ATOM && !$this->continuesAtom($at)
            && $this->leaf->ownerIs($at, NodeType::Code);
    }

    /**
     * @param int $at
     * @param string $rest
     * @param string $opens
     */
    private function gluedSigil(int $at, string $opens, string $rest): void
    {
        if ($this->literal($at)) {
            return;
        }
        $behind = $at + 1;
        $opened = match ($opens) {
            'link' => $this->opensLink($behind),
            'code' => $this->opensCode($behind),
            'link-or-code' => $this->opensLink($behind) || $this->opensCode($behind),
            default => $this->treeBracket($behind),
        };
        if ($opened) {
            if ($this->leaf->textMark) {
                $this->leaf->undecide('sigil order');
            } else {
                $this->escaped[$at] = 1;
            }

            return;
        }
        if ($this->plannedTick($behind)) {
            return;
        }
        $this->undecidedIf($this->nextIs($at, $rest), 'sigil ' . self::ascii($this->code($at)));
    }

    /**
     * @var int
     */
    private const TICK_BARE = 1;

    /**
     * @var int
     */
    private const TICK_ESCAPED = 2;

    /**
     * @var int
     */
    private const TICK_UNDECIDED = 3;

    private function plannedTick(int $at): bool
    {
        if (
            $this->code($at) !== Atom::TICK_CODE || ($this->leaf->kinds[$at] ?? null) !== PlanLeaf::TEXT
            || ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::ESCAPE
        ) {
            return false;
        }
        $this->leaf->ticks ??= $this->tickPlan();

        return in_array($this->leaf->ticks[$at], [self::TICK_BARE, self::TICK_ESCAPED], true);
    }

    /**
     * @param int $at
     */
    private function caret(int $at): void
    {
        $before = $this->code($at - 1);
        $textBefore = ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT;
        if ($before === Marks::LBRACE_CODE && $textBefore && !$this->literal($at - 1)) {
            return;
        }
        if ($this->leaf->inNote($at)) {
            $this->undecidedIf($this->nextIs($at, '[')
                && ($this->leaf->kinds[$at + 1] ?? null) !== PlanLeaf::TEXT, 'note caret pair');

            return;
        }
        if (
            ($before === Marks::LBRACE_CODE && !$textBefore)
            || ($before === Atom::OPEN_CODE && $this->leaf->lastBracket > $at
                && !$this->footnotePlanned($at - 1))
        ) {
            $this->leaf->undecide('footnote bracket');

            return;
        }
        $this->gluedSigil($at, 'bracket', '');
    }

    /**
     * @param int $at
     */
    private function angle(int $at): void
    {
        if ($this->literal($at)) {
            return;
        }
        $next = $this->code($at + 1);
        if ($next === Atom::EQUALS_CODE && ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT) {
            $this->escaped[$at] = 1;

            return;
        }
        if ($next === Atom::EQUALS_CODE) {
            $this->leaf->undecide('angle');

            return;
        }
        if (($this->angles ??= new PlanAngle($this->leaf))->opensAngleAtom($at)) {
            $this->escaped[$at] = 1;
        }
    }

    /**
     * @param int $at
     */
    private function percent(int $at): void
    {
        if ($this->leaf->inTitle || $this->literal($at) || !$this->nextIs($at, '%')) {
            return;
        }
        $before = $this->code($at - 1);
        if ($before === 37 || $before === Marks::LBRACE_CODE) {
            $this->undecidedIf(!$this->percentBehindText($at, $before), 'mark %');

            return;
        }
        if (self::space($before) && !$this->leaf->inLine) {
            $this->escaped[$at] = 1;
        }
    }

    private function bracesBeforeMarks(): void
    {
        foreach ($this->leaf->codes as $at => $code) {
            if ($code !== Marks::LBRACE_CODE) {
                continue;
            }
            $next = $this->leaf->kinds[$at + 1] ?? null;
            if (
                $this->leaf->kinds[$at] !== PlanLeaf::TEXT || $this->literal($at)
                || ($next !== PlanLeaf::OPEN && $next !== PlanLeaf::CLOSE)
            ) {
                continue;
            }
            if ($this->nextIs($at, self::MARKS)) {
                $this->escaped[$at] = 1;
            }
        }
    }

    /**
     * @param int $at
     * @param int $before
     */
    private function percentBehindText(int $at, int $before): bool
    {
        if (($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT) {
            return false;
        }

        return $before === 37 || $this->literal($at - 1) || $this->lastClose(37) < $at + 2;
    }

    /**
     * @var int
     */
    private const MAX_NAME_ENDS = 4;
}
