<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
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
    private const MARKS = '*+,-/=^_~';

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
            $this->undecidedIf($this->code($at + 1) === 45, 'hyphen run');

            return;
        }
        if ($this->code($at - 1) === 45) {
            $this->undecidedIf(($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT, 'hyphen neighbor');

            return;
        }
        $end = $at;
        while ($this->code($end) === 45) {
            if (($this->leaf->kinds[$end] ?? null) !== PlanLeaf::TEXT || $this->literal($end)) {
                $this->leaf->undecide('hyphen run');

                return;
            }
            $end++;
        }
        $before = $this->code($at - 1);
        $after = $this->code($end);
        $closer = $after === 125 && $this->firstOpen(45) < $at;
        if ($before === 43) {
            $this->plusHyphen($at, $end, $closer);

            return;
        }
        if ($end - $at > 1 && ($before === 123 || $before === 60 || $closer || $after === 62)) {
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
                $mark = $this->leaf->codes[$at] === 123 ? $this->leaf->codes[$at + 1] : 128;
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
            || $this->code($end) === 43
        ) {
            return false;
        }
        $outer = $this->code($at - 2);

        return $outer < 0 || (($this->leaf->kinds[$at - 2] ?? null) === PlanLeaf::TEXT
            && $outer !== 43 && $outer !== 45 && $outer !== 123);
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
        $this->undecidedIf($this->code($at + 1) === 46 && $this->code($at + 2) === 46, 'dot run');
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
        if ($this->code($at - 1) === 33) {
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
            if ($value === 93 && ($this->leaf->kinds[$unit - 1] ?? null) !== PlanLeaf::ESCAPE) {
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
        while ($end < $length && $this->leaf->codes[$end] !== 10 && $this->leaf->codes[$end] !== 125) {
            $end++;
        }
        if (($this->leaf->codes[$end] ?? null) === 125) {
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
        $marks = $this->behindCode($at) ? '*+,-/^~' : '*+,-/^~=';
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
        if ($this->code($at + 1) !== 123) {
            return false;
        }
        $end = $at + 2;
        $length = count($this->leaf->codes);
        while ($end < $length && self::isUseUnit($this->leaf->codes[$end])) {
            $end++;
        }
        if ($this->code($end) !== 125 || $this->code($end + 1) !== 125) {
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
        return in_array($value, [32, 36, 45, 95], true) || ($value < 128 && Chars::isWord($value));
    }

    private function lastClose(int $value): int
    {
        if ($this->leaf->closes === null) {
            $this->leaf->closes = array_fill(0, 128, -1);
            for ($at = count($this->leaf->codes) - 1; $at > 0; $at--) {
                $mark = $this->leaf->codes[$at] === 125 ? $this->leaf->codes[$at - 1] : 128;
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
        return $this->code($at) === 61 && $this->runBefore($at, '=')
            && ($this->code($at + 1) === 62 || $this->code($at - 2) === 60);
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
        if ($this->code($at) !== 61) {
            $this->escaped[$at] = 1;

            return;
        }
        if ($this->code($at + 1) === 61 && $this->code($at + 2) === 62) {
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

        return ($this->leaf->codes[$at] ?? null) === 91 && ($kind === PlanLeaf::OPEN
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
            $this->code($at) !== 96 || ($this->leaf->kinds[$at] ?? null) !== PlanLeaf::TEXT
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
        if ($before === 123 && $textBefore && !$this->literal($at - 1)) {
            return;
        }
        if ($this->leaf->inNote($at)) {
            $this->undecidedIf($this->nextIs($at, '[')
                && ($this->leaf->kinds[$at + 1] ?? null) !== PlanLeaf::TEXT, 'note caret pair');

            return;
        }
        if (
            ($before === 123 && !$textBefore)
            || ($before === 91 && $this->leaf->lastBracket > $at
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
        if ($next === 61 && ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT) {
            $this->escaped[$at] = 1;

            return;
        }
        if ($next === 61) {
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
        if ($before === 37 || $before === 123) {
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
            if ($code !== 123) {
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
     * @param int $at
     */
    private function resolve(int $at): void
    {
        $code = $this->code($at);
        if (in_array($code, [33, 34, 35, 36, 37, 39, 64], true)) {
            $this->resolveSigils($at, $code);
        } elseif ($code <= 46) {
            $this->resolvePunctuation($at, $code);
        } elseif ($code <= 94) {
            $this->resolveMiddle($at, $code);
        } else {
            $this->resolveHigh($at, $code);
        }
    }

    /**
     * @param int $at
     * @param int $code
     */
    private function resolveSigils(int $at, int $code): void
    {
        switch ($code) {
            case 33:
                if ($this->nextIs($at, '=') && ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::TEXT && $at > 0) {
                    $this->leaf->undecide('sigil !');
                } elseif (
                    $this->nextIs($at, '=') && ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT
                    && !$this->literal($at)
                ) {
                    $this->escaped[$at] = 1;
                } elseif ($this->treeBracket($at + 1) && !$this->opensLink($at + 1)) {
                    $this->leaf->undecide('sigil !');
                } else {
                    $this->gluedSigil($at, 'link-or-code', '`=');
                }

                break;
            case 34:
            case 39:
                $this->quote($at);

                break;
            case 35:
            case 64:
                if (!$this->literal($at)) {
                    $this->sigil($at);
                }

                break;
            case 36:
                $this->gluedSigil($at, 'code', '$');

                break;
            case 37:
                $this->percent($at);

                break;
        }
    }

    /**
     * @param int $at
     * @param int $code
     */
    private function resolvePunctuation(int $at, int $code): void
    {
        switch ($code) {
            case 40:
                $this->undecidedIf(
                    $this->nextIs($at, 't') && $this->code($at + 2) === 109,
                    'trademark',
                );

                break;
            case 43:
                $this->signRun($at, '-', '');

                break;
            case 45:
                $this->hyphen($at);

                break;
            case 46:
                if (!$this->literal($at)) {
                    $this->dots($at);
                }

                break;
        }
    }

    /**
     * @param int $at
     * @param int $code
     */
    private function resolveMiddle(int $at, int $code): void
    {
        switch ($code) {
            case 58:
                if (!$this->literal($at)) {
                    $this->colon($at);
                }

                break;
            case 60:
                $this->angle($at);

                break;
            case 61:
                $this->signRun($at, '=>', '!<>');

                break;
            case 62:
                $this->signRun($at, '=', '-=<');

                break;
            case 91:
                $this->bracket($at);

                break;
            case 92:
                $next = $this->code($at + 1);
                $this->undecidedIf(
                    ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ESCAPE
                    && ($next === 32 || ($next >= 0 && $next < 128 && Text::isPunct(self::ascii($next)))),
                    'backslash',
                );

                break;
            case 94:
                $this->caret($at);

                break;
        }
    }

    /**
     * @param int $at
     * @param int $code
     */
    private function resolveHigh(int $at, int $code): void
    {
        switch ($code) {
            case 96:
                $this->backtick($at);

                break;
            case 123:
                $this->brace($at);

                break;
            case 125:
                $this->closingBrace($at);

                break;
        }
    }

    /**
     * @return array<int, int>
     */
    private function tickPlan(): array
    {
        $codes = $this->leaf->codes;
        $ticks = array_fill(0, count($codes), 0);
        $later = [];
        $end = count($codes);
        while ($end > 0) {
            if ($codes[$end - 1] !== 96) {
                if ($this->startsCommentLine($end - 1)) {
                    $later = [];
                }
                $end--;

                continue;
            }
            $start = $end - 1;
            while ($start > 0 && $codes[$start - 1] === 96) {
                $start--;
            }
            $this->tickRun($ticks, $start, $end, $later);
            $end = $start;
        }

        return $ticks;
    }

    private function startsCommentLine(int $at): bool
    {
        if (
            $this->leaf->kinds[$at] === PlanLeaf::TEXT || !$this->leaf->ownerIs($at, NodeType::Comment)
            || $this->leaf->codes[$at] !== 37 || ($this->leaf->owners[$at - 1] ?? null) === $this->leaf->owners[$at]
        ) {
            return false;
        }
        $before = $at - 1;
        while (in_array($this->code($before), [32, 9], true)) {
            $before--;
        }

        return $before < 0 || $this->leaf->codes[$before] === 10;
    }

    /**
     * @phpstan-param array<int, int> $ticks
     * @phpstan-param array<int, true> $later
     */
    private function tickRun(array &$ticks, int $start, int $end, array &$later): void
    {
        $length = $end - $start;
        $text = 0;
        for ($at = $start; $at < $end; $at++) {
            if ($this->leaf->kinds[$at] === PlanLeaf::TEXT) {
                $text++;
            }
        }
        if ($text === 0 || $text < $length || ($this->leaf->kinds[$start - 1] ?? null) === PlanLeaf::ESCAPE) {
            if ($text > 0) {
                for ($at = $start; $at < $end; $at++) {
                    $ticks[$at] = self::TICK_UNDECIDED;
                }
            }
            $later[$length] = true;

            return;
        }
        $escapes = 0;
        while ($escapes < $length && isset($later[$length - $escapes])) {
            $escapes++;
        }
        for ($at = $start; $at < $start + $escapes; $at++) {
            $ticks[$at] = self::TICK_ESCAPED;
        }
        for ($at = $start + $escapes; $at < $end; $at++) {
            $ticks[$at] = self::TICK_BARE;
        }
        if ($escapes > 1) {
            $later[1] = true;
        }
        $later[$escapes === 0 ? $length : $length - $escapes + 1] = true;
    }

    /**
     * @param int $at
     */
    private function backtick(int $at): void
    {
        if ($this->literal($at)) {
            return;
        }
        if ($this->leaf->inCell) {
            $this->leaf->undecide('backtick in a cell');

            return;
        }
        $this->leaf->ticks ??= $this->tickPlan();
        $decision = $this->leaf->ticks[$at];
        if ($decision === self::TICK_BARE) {
            return;
        }
        if ($decision === self::TICK_UNDECIDED) {
            $this->leaf->undecide('backtick glued');
        } elseif ($this->leaf->lastAtomTick > $at && !$this->opensFirst($at)) {
            $this->leaf->undecide('backtick before a code span');
        } elseif ($this->leaf->textMark) {
            $this->leaf->undecide('backtick in a mark');
        } else {
            $this->escaped[$at] = 1;
        }
    }

    private function opensFirst(int $at): bool
    {
        $before = $this->code($at - 1);

        return $this->leaf->openDepth === 0 && $before !== 33 && $before !== 36;
    }

    private function runLength(int $at, int $value): int
    {
        $end = $at;
        while ($this->code($end) === $value) {
            $end++;
        }

        return $end - $at;
    }

    private static function asciiAlphanumeric(int $value): bool
    {
        return ($value >= 48 && $value <= 57) || ($value >= 65 && $value <= 90)
            || ($value >= 97 && $value <= 122);
    }

    private function opensBlock(int $at): bool
    {
        $first = $this->code($at);
        if ($first === 32 || $first === 9) {
            return true;
        }
        if ($first < 0 || $first >= 128) {
            return false;
        }
        if (self::asciiAlphanumeric($first)) {
            return $this->orderedMarker($at);
        }
        if ($first === 46) {
            return self::space($this->code($at + 1));
        }
        if (!self::lineTrigger($first)) {
            return false;
        }

        return $this->lineOpener($at, $first);
    }

    private static function lineTrigger(int $value): bool
    {
        return str_contains('#%*+-:=>[^`{|}', self::ascii($value));
    }

    private function orderedMarker(int $at): bool
    {
        $end = $at;
        while ($end - $at < 10 && self::asciiAlphanumeric($this->code($end))) {
            $end++;
        }
        $after = $this->code($end);

        return ($after === 46 || $after === 41) && self::space($this->code($end + 1));
    }

    private function lineEndsWith(int $at, int $value): bool
    {
        $end = $at;
        $length = count($this->leaf->codes);
        while ($end < $length && $this->leaf->codes[$end] !== 10) {
            $end++;
        }
        while ($end > $at && in_array($this->code($end - 1), [32, 9], true)) {
            $end--;
        }

        return $this->code($end - 1) === $value;
    }

    private function lineOpener(int $at, int $first): bool
    {
        $next = $this->code($at + 1);

        return match ($first) {
            35, 61 => self::space($this->code($at + $this->runLength($at, $first))),
            62, 94 => self::space($next),
            42 => self::space($next) || $next === 42 || $next === 91,
            58 => self::space($next) || $next === 58,
            96 => $next === 96,
            37 => $next === 37,
            123 => !$this->nextIs($at, '*+,-/^~=') && $this->lineEndsWith($at, 125),
            91 => $this->definitionShape($at),
            default => true,
        };
    }

    private function definitionShape(int $at): bool
    {
        for ($unit = $at, $length = count($this->leaf->codes); $unit < $length && $this->leaf->codes[$unit] !== 10; $unit++) {
            if ($this->leaf->codes[$unit] === 93 && $this->code($unit + 1) === 58) {
                return true;
            }
        }

        return false;
    }

    private function mayCloseLineBlock(): bool
    {
        $at = 0;
        while ($this->code($at) === 32) {
            $at++;
        }
        $first = $this->code($at);
        if ($first < 0 || $first === 10 || $first === 9) {
            return true;
        }
        if ($first === 37 && $this->code($at + 1) === 37 && $this->code($at + 2) === 37) {
            return true;
        }
        if ($first !== 58) {
            return false;
        }
        $end = $this->runLength($at, 58) + $at;
        $rest = $end;
        while (in_array($this->code($rest), [32, 9], true)) {
            $rest++;
        }

        return $end - $at >= 3 && in_array($this->code($rest), [-1, 10], true);
    }

    private function caretLine(): bool
    {
        if (
            $this->code(0) !== 94 || ($this->leaf->kinds[0] ?? null) !== PlanLeaf::TEXT
            || $this->code(1) !== 32
        ) {
            return false;
        }
        $at = 2;
        while (in_array($this->code($at), [32, 9], true)) {
            $at++;
        }

        return $at < count($this->leaf->codes) && $this->code($at) !== 10;
    }

    /**
     * @phpstan-param Place|null $place
     */
    private function checkLines(int $start, ?array $place): void
    {
        $rules = self::lineRules($start, $place);
        $lines = $rules === null ? null : new PlanLines($this->leaf, $rules);
        $line = ($place['line'] ?? false) === true && $start === Plan::LINE_START;
        $above = false;
        for ($at = -1, $length = count($this->leaf->codes); $at < $length && $this->leaf->undecided === null; $at++) {
            $this->leaf->cursor = max($at, 0);
            if (
                $at < 0 ? $start !== Plan::LINE_START
                : $this->leaf->codes[$at] !== 10 || $this->leaf->kinds[$at] === PlanLeaf::TEXT
            ) {
                continue;
            }
            if ($line && $at < 0) {
                $this->undecidedIf($this->mayCloseLineBlock(), 'line start');
                if ($this->caretLine()) {
                    $this->escaped[0] = 1;
                }
            } elseif ($lines === null) {
                $this->undecidedIf($this->opensBlock($at + 1), 'line start');
            } else {
                $above = $this->checkLine($at, $lines, $above);
            }
        }
    }

    /**
     * @phpstan-param Place|null $place
     *
     * @phpstan-return Place|null
     */
    private static function lineRules(int $start, ?array $place): ?array
    {
        if ($place === null) {
            return null;
        }

        return ($place['paragraph'] && $start === Plan::LINE_START) || $place['term']
            ? $place : null;
    }

    private function checkLine(int $at, PlanLines $lines, bool $above): bool
    {
        $escape = $lines->lineEscape($at + 1, $at < 0);
        $asFirst = $above ? $lines->lineEscape($at + 1, true) : $escape;
        if (
            $asFirst !== $escape
            && ($asFirst !== PlanLines::UNDECIDED || ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT)
        ) {
            $this->leaf->undecide('line below an opener');

            return false;
        }
        if ($escape === PlanLines::UNDECIDED) {
            $code = $this->code($at + 1);
            $this->leaf->undecide('line start ' . ($code >= 0 ? $this->leaf->text($at + 1, $at + 2) : ''));
        } elseif ($escape >= 0) {
            $this->escaped[$escape] = 1;
        }

        return $escape >= 0;
    }

    private function checkAtom(int $at): void
    {
        $type = $this->leaf->ownerType($at);
        if (in_array($type, [NodeType::Mention, NodeType::Tag, NodeType::Symbol, NodeType::CaptionNumber], true)) {
            $before = $this->code($at - 1);
            if (($before >= 0 && Chars::isWord($before)) || $this->behindBracedComment($at)) {
                $this->leaf->undecide('sigil boundary');

                return;
            }
        }
        if ($type === NodeType::SmartPunctuation) {
            $node = $this->leaf->nodeAt($at);
            if ($node !== null) {
                ($this->smart ??= new PlanSmart($this->leaf))->checkSmart($at, $node);
            }
        }
        $this->undecidedIf($type === NodeType::Abbreviation, NodeType::Abbreviation->value);
    }

    private function atomEnd(int $at): int
    {
        $end = $at;
        $length = count($this->leaf->codes);
        while (
            $end < $length && $this->leaf->kinds[$end] === PlanLeaf::ATOM
            && $this->leaf->owners[$end] === $this->leaf->owners[$at]
        ) {
            $end++;
        }

        return $end;
    }

    /**
     * @param int $end
     * @param int $at
     */
    private function checkAtomEnd(int $end, int $at): void
    {
        $next = $this->code($end);
        if ($next < 0 || ($this->leaf->kinds[$end] ?? null) !== PlanLeaf::TEXT || ($this->escaped[$end] ?? 0) !== 0) {
            return;
        }
        $type = $this->leaf->ownerType($at);
        if (in_array($type, [NodeType::Mention, NodeType::Tag, NodeType::CaptionNumber], true)) {
            $this->undecidedIf(self::asciiAlphanumeric($next)
                || in_array($next, [95, 45, 46], true), 'sigil end');
        } elseif (in_array($type, [NodeType::Code, NodeType::LiteralInline, NodeType::Math, NodeType::RawInline], true)) {
            $this->undecidedIf($next === 96, 'code end');
        }
    }

    /**
     * @return array<int, int>
     */
    private function dropLineEndCrs(): array
    {
        $doubled = [];
        $ends = [];
        foreach ($this->leaf->codes as $at => $code) {
            if (
                $code === 13 && (($this->leaf->codes[$at + 1] ?? null) === 10
                || ($at + 1 === count($this->leaf->codes) && !$this->leaf->inCell))
            ) {
                $ends[] = $at;
            }
        }
        foreach (array_reverse($ends) as $at) {
            $this->leaf->lostValues[] = $this->leaf->owners[$at];
            $this->leaf->codes->splice($at);
            $this->leaf->kinds->splice($at);
            $this->leaf->owners->splice($at);
            $this->leaf->ownerTypes->splice($at);
            $this->leaf->ownerForms->splice($at);
            $this->leaf->offsets->splice($at);
            foreach ($doubled as &$value) {
                $value--;
            }
            unset($value);
            if ($this->code($at - 1) === 92 && ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT) {
                $doubled[] = $at - 1;
            }
        }
        if ($ends !== []) {
            $this->leaf->lastAtomTick = -1;
            $this->leaf->lastBracket = -1;
            foreach ($this->leaf->codes as $at => $code) {
                if ($code === 96 && $this->leaf->kinds[$at] === PlanLeaf::ATOM) {
                    $this->leaf->lastAtomTick = $at;
                }
                if ($code === 93) {
                    $this->leaf->lastBracket = $at;
                }
            }
        }

        return $doubled;
    }

    private function scanUnits(): void
    {
        $candidateNote = false;
        for ($at = 0, $length = count($this->leaf->codes); $at < $length && $this->leaf->undecided === null; $at++) {
            $this->leaf->cursor = $at;
            $kind = $this->leaf->kinds[$at];
            if ($kind === PlanLeaf::ATOM && !$this->continuesAtom($at)) {
                $this->checkAtom($at);
                $this->checkAtomEnd($this->atomEnd($at), $at);

                continue;
            }
            if ($kind === PlanLeaf::OPEN) {
                $this->openMark($at);
            } elseif ($kind === PlanLeaf::CLOSE) {
                $this->leaf->openDepth--;
            } elseif ($kind === PlanLeaf::TEXT) {
                if ($candidateNote && $this->noteCandidateBracket($at)) {
                    $this->leaf->undecide('note candidate bracket');

                    return;
                }
                $candidateNote = $candidateNote || $this->startsNoteCandidate($at);
                $at = $this->textUnit($at) - 1;
            }
        }
    }

    private function noteCandidateBracket(int $at): bool
    {
        return $this->leaf->codes[$at] === 91 && $this->code($at + 1) === 94
            && ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT;
    }

    /**
     * @param int $at
     */
    private function startsNoteCandidate(int $at): bool
    {
        return $this->leaf->codes[$at] === 91 && $this->code($at - 1) === 94
            && ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT
            && ($this->escaped[$at - 1] ?? 0) === 0 && ($this->leaf->kinds[$at - 2] ?? null) !== PlanLeaf::ESCAPE;
    }

    /**
     * @param int $at
     */
    private function openMark(int $at): void
    {
        $this->leaf->openDepth++;
        if ($this->leaf->codes[$at] !== 123 || $this->code($at + 1) !== 95) {
            return;
        }
        $end = $at;
        $length = count($this->leaf->codes);
        while ($end < $length && $this->leaf->codes[$end] !== 10) {
            $end++;
        }
        if (!$this->readsAsBlock($at, $end)) {
            return;
        }
        $equals = $at + 2;
        while (
            ($this->leaf->kinds[$equals] ?? null) === PlanLeaf::TEXT
            && PlanCharacterClasses::contains($this->code($equals), PlanCharacterClasses::KEY_REST)
        ) {
            $equals++;
        }
        if (
            ($this->leaf->kinds[$equals] ?? null) !== PlanLeaf::TEXT || $this->code($equals) !== 61
            || ($this->escaped[$equals] ?? 0) !== 0
        ) {
            $this->leaf->undecide('attribute block');

            return;
        }
        $this->escaped[$equals] = 1;
        if ($this->readsAsBlock($at, $end)) {
            $this->escaped[$equals] = 0;
            $this->leaf->undecide('attribute block');
        }
    }

    /**
     * @param int $at
     * @param int $end
     */
    private function readsAsBlock(int $at, int $end): bool
    {
        $text = $this->writtenText($at, $end);

        return AttributeParser::read($text, 0, strlen($text), new Attrs()) >= 0;
    }

    /**
     * @param int $at
     * @param int $end
     */
    private function writtenText(int $at, int $end): string
    {
        $text = '';
        $from = $at;
        for ($unit = $at; $unit < $end; $unit++) {
            if (($this->escaped[$unit] ?? 0) === 0) {
                continue;
            }
            $text .= $this->leaf->text($from, $unit) . '\\';
            $from = $unit;
        }

        return $text . $this->leaf->text($from, $end);
    }

    private function atomStart(int $at): int
    {
        if ($at < 0 || ($this->leaf->kinds[$at] ?? null) !== PlanLeaf::ATOM) {
            return -1;
        }
        $start = $at;
        while ($this->continuesAtom($start)) {
            $start--;
        }

        return $start;
    }

    private function startsName(int $at): bool
    {
        if (($this->leaf->kinds[$at] ?? null) !== PlanLeaf::ATOM || $this->continuesAtom($at)) {
            return false;
        }

        return in_array($this->leaf->ownerType($at), [NodeType::Mention, NodeType::Tag], true);
    }

    /**
     * @param int $at
     */
    private function textUnit(int $at): int
    {
        $value = $this->leaf->codes[$at];
        if ($value === 10) {
            $this->leaf->undecide('control');
        }
        if ($value >= 128 || !self::inlineTrigger($value)) {
            return $at + 1;
        }
        $block = $value === 123 ? $this->attributeBlockEnd($at) : -1;
        if ($block >= 0 && $this->behindHost($at)) {
            $this->hostBlockEscape($at, $block);
        } elseif ($block >= 0) {
            return $this->opaqueBlock($at, $block);
        }
        $this->resolve($at);
        if (str_contains('*+,-/=^_~{', self::ascii($value))) {
            $this->leaf->textMark = true;
        }
        if (
            str_contains('*+,-/=^_~{[<!$:@#%&`"\'', self::ascii($value))
            && ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ESCAPE
        ) {
            $this->leaf->textOpener = true;
        }

        return $at + 1;
    }

    private static function inlineTrigger(int $value): bool
    {
        return str_contains('!"#$%\'(*+,-./:<=>@[\\]^_`{|}~', self::ascii($value));
    }

    /**
     * @param int $at
     */
    private function attributeBlockEnd(int $at): int
    {
        if ($this->literal($at)) {
            return -1;
        }
        $end = $at + 1;
        $closes = false;
        for (
            $length = count($this->leaf->codes); $end < $length && $end - $at < self::LONGEST_BLOCK
            && $this->leaf->codes[$end] !== 10; $end++
        ) {
            $closes = $closes || $this->leaf->codes[$end] === 125;
        }
        if (!$closes) {
            return -1;
        }
        $text = $this->writtenText($at, $end);
        $block = AttributeParser::read($text, 0, strlen($text), new Attrs());
        if ($block < 0) {
            return -1;
        }
        $unit = $at;
        for ($offset = 0; $offset < $block; $unit++) {
            $offset += ($this->escaped[$unit] ?? 0) === 0 ? 1 : 2;
        }

        return $unit;
    }

    /**
     * @param int $at
     * @param int $end
     */
    private function hostBlockEscape(int $at, int $end): void
    {
        if (!$this->isHost($at)) {
            $this->leaf->undecide('attribute block');

            return;
        }
        for ($unit = $at; $unit < $end; $unit++) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT || ($this->escaped[$unit] ?? 0) !== 0) {
                $this->leaf->undecide('attribute block');

                return;
            }
        }
        $this->escaped[$at] = 1;
    }

    private function opaqueBlock(int $at, int $end): int
    {
        $this->leaf->opaque ??= array_fill(0, count($this->leaf->codes), false);
        for ($unit = $at; $unit < $end; $unit++) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT) {
                $this->leaf->undecide('attribute block');

                return $end;
            }
            $this->leaf->opaque[$unit] = true;
        }

        return $end;
    }

    /**
     * @var int
     */
    private const MAX_NAME_ENDS = 4;

    /**
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     */
    private function nameEndEscapes(Plan $plan): void
    {
        $placed = 0;
        for ($at = 0, $length = count($this->leaf->codes); $at < $length; $at++) {
            if (!$this->startsName($at)) {
                continue;
            }
            $end = $this->atomEnd($at);
            $next = $this->code($end);
            if (
                ($this->leaf->kinds[$end] ?? null) === PlanLeaf::TEXT && ($this->escaped[$end] ?? 0) === 0
                && in_array($next, [95, 45, 46], true)
            ) {
                $lengthens = $next === 95 ? true : $this->lengthensName($at, $end);
                if ($lengthens === null) {
                    $this->leaf->undecide('sigil end');

                    return;
                }
                if ($lengthens) {
                    $this->escaped[$end] = 1;
                    $placed++;
                }
            }
            $at = $end - 1;
        }
        if ($placed === 0) {
            return;
        }
        $beside = $this->opensBesideNames();
        if ($placed > self::MAX_NAME_ENDS || $beside === 2) {
            $this->leaf->undecide('sigil end');

            return;
        }
        $plan->nameEscapes += $placed;
        if ($beside === 1) {
            $plan->namesBesideMarks = true;
        }
    }

    private function lengthensName(int $at, int $end): ?bool
    {
        $stop = $end;
        $length = count($this->leaf->codes);
        while ($stop < $length && $this->leaf->kinds[$stop] === PlanLeaf::TEXT && $this->leaf->codes[$stop] !== 10) {
            $stop++;
        }
        $codes = $this->leaf->codes->slice($at + 1, $stop - $at - 1);
        $run = $end - $at - 1;
        $codeLength = count($codes);
        while ($run < $codeLength && self::nameUnit($codes[$run])) {
            $run++;
        }
        if ($run === count($codes) && $stop < $length && $this->leaf->codes[$stop] !== 10) {
            return null;
        }

        return self::plainNameEnd($codes) !== $end - $at - 1;
    }

    private static function nameUnit(int $value): bool
    {
        return $value === 46 || PlanCharacterClasses::contains($value, PlanCharacterClasses::MENTION);
    }

    /**
     * @param array<int, int> $codes
     */
    private static function plainNameEnd(array $codes): int
    {
        $p = 0;
        $length = count($codes);
        while ($p < $length && self::nameUnit($codes[$p])) {
            $p++;
        }
        $next = $codes[$p] ?? -1;
        if ($next >= 0xD800 && $next < 0xDC00 && isset($codes[$p + 1])) {
            $low = $codes[$p + 1];
            if ($low >= 0xDC00 && $low < 0xE000) {
                $next = ($next - 0xD800) * 0x400 + $low - 0xDC00 + 0x10000;
            }
        }
        if (Chars::isWord($next) || Chars::inRanges($next, Tables::UNICODE_MARK_RANGES)) {
            return -1;
        }
        $p = 0;
        $letters = false;
        for (; $p < $length; $p++) {
            $code = $codes[$p];
            if (PlanCharacterClasses::contains($code, PlanCharacterClasses::MENTION)) {
                $letters = $letters || ($code >= 65 && $code <= 90) || ($code >= 97 && $code <= 122);
            } elseif (
                $code !== 46 || $p === 0 || $codes[$p - 1] === 46
                || !PlanCharacterClasses::contains($codes[$p + 1] ?? -1, PlanCharacterClasses::MENTION)
            ) {
                break;
            }
        }
        while ($p > 0 && in_array($codes[$p - 1], [45, 46], true)) {
            $p--;
        }

        return $p > 0 && $letters ? $p : -1;
    }

    private function opensBesideNames(): int
    {
        $found = 0;
        foreach ($this->leaf->codes as $at => $code) {
            $kind = $this->leaf->kinds[$at];
            if ($kind === PlanLeaf::OPEN || $kind === PlanLeaf::CLOSE) {
                $found = 1;
            } elseif (
                $kind === PlanLeaf::TEXT && $code === 123
                && ($this->leaf->kinds[$at + 1] ?? null) !== PlanLeaf::ATOM
            ) {
                return 2;
            }
            if ($kind !== PlanLeaf::ATOM || $this->continuesAtom($at)) {
                continue;
            }
            if (!in_array($this->leaf->ownerType($at), [NodeType::Mention, NodeType::Tag, NodeType::SmartPunctuation], true)) {
                return 2;
            }
        }

        return $found;
    }

    /**
     * @phpstan-param Place|null $place
     *
     * @return array<int, int>
     */
    public static function analyze(
        PlanLeaf $leaf,
        Plan $plan,
        int $start,
        int $flags,
        ?array $place,
        bool $hasAbbreviations,
        bool $hasKeys,
    ): array {
        return (new self($leaf))->run($plan, $start, $flags, $place, $hasAbbreviations, $hasKeys);
    }

    /**
     * @phpstan-param Place|null $place
     *
     * @return array<int, int>
     */
    private function run(Plan $plan, int $start, int $flags, ?array $place, bool $hasAbbreviations, bool $hasKeys): array
    {
        $this->leaf->inCell = ($flags & 1) !== 0;
        $doubled = $this->dropLineEndCrs();
        $this->escaped = array_fill(0, count($this->leaf->codes), 0);
        foreach ($doubled as $at) {
            $this->escaped[$at] = 1;
        }
        $this->leaf->inTitle = $start === Plan::IN_TITLE;
        $this->leaf->inLine = ($place['line'] ?? false) === true;
        if ($hasAbbreviations) {
            $this->leaf->undecide('abbreviations');
        }
        if ($this->leaf->undecided === null) {
            $this->checkLines($this->leaf->inCell ? Plan::AFTER_MARK : $start, $place);
        }
        if ($this->leaf->undecided === null) {
            $this->nameEndEscapes($plan);
        }
        if ($this->leaf->undecided === null) {
            $this->scanUnits();
        }
        if ($this->leaf->undecided === null) {
            $brackets = new PlanBrackets($this->leaf, $this->escaped);
            $brackets->checkBrackets($hasKeys);
            $this->escaped = $brackets->escaped();
        }
        if ($this->leaf->undecided === null) {
            $this->bracesBeforeMarks();
        }
        if ($this->leaf->undecided === null) {
            $pairs = new PlanPairs($this->leaf, $this->escaped);
            $pairs->checkPairs();
            $this->escaped = $pairs->escaped();
        }
        if ($this->leaf->undecided === null) {
            $this->percentsWithinTextOpeners();
        }
        if ($this->leaf->undecided === null) {
            $this->commentsBeforeClosers();
        }
        if ($this->leaf->undecided === null) {
            $this->quotesBehindEscapes();
        }

        return $this->escaped;
    }

    private function quotesBehindEscapes(): void
    {
        for ($at = 1, $length = count($this->leaf->codes); $at < $length; $at++) {
            $unit = $this->leaf->codes[$at];
            if (
                $this->leaf->kinds[$at] !== PlanLeaf::ATOM || ($unit !== 34 && $unit !== 39)
                || !$this->leaf->ownerIs($at, NodeType::SmartPunctuation)
            ) {
                continue;
            }
            for (
                $before = $at - 1; $before >= 0 && $this->leaf->kinds[$before] === PlanLeaf::TEXT
                && $this->leaf->codes[$before] < 128 && Text::isPunct(self::ascii($this->leaf->codes[$before])); $before--
            ) {
                if (($this->escaped[$before] ?? 0) !== 0) {
                    $this->leaf->undecide('quote behind an escape');

                    return;
                }
            }
        }
    }

    private function percentsWithinTextOpeners(): void
    {
        if (
            !$this->leaf->codes->contains(37)
            || (!$this->leaf->codes->contains(91) && !$this->leaf->codes->contains(123))
        ) {
            return;
        }
        $depth = ['brackets' => 0, 'textBrackets' => 0, 'textBraces' => 0, 'bracesByMark' => array_fill(0, 128, 0)];
        foreach ($this->leaf->codes as $at => $code) {
            if (
                $this->leaf->kinds[$at] === PlanLeaf::TEXT && $code === 37 && $this->code($at + 1) === 37
                && ($this->escaped[$at] ?? 0) !== 0 && ($depth['textBrackets'] > 0 || $depth['textBraces'] > 0)
            ) {
                $this->leaf->undecide('percent behind text opener');

                return;
            }
            $this->advanceCommentDepth($at, $depth);
        }
    }

    private function commentsBeforeClosers(): void
    {
        if (!$this->leaf->hasLineComment) {
            return;
        }
        $depth = ['brackets' => 0, 'textBrackets' => 0, 'textBraces' => 0, 'bracesByMark' => array_fill(0, 128, 0)];
        foreach ($this->leaf->codes as $at => $code) {
            if ($at === 0) {
                $this->advanceCommentDepth($at, $depth);

                continue;
            }
            if ($this->startsCommentLine($at) && ($depth['textBrackets'] > 0 || $depth['textBraces'] > 0)) {
                $this->leaf->undecide('comment after text opener');

                return;
            }
            $before = $this->leaf->owners[$at - 1];
            if (
                $this->leaf->commentIs($at - 1, PlanLeaf::LINE_COMMENT)
                && $this->leaf->owners[$at] !== $before
                && ($this->leaf->kinds[$at] === PlanLeaf::CLOSE
                    ? !$this->closesAfterComment($at, $depth) : $this->endsAComment($at, $depth))
            ) {
                $this->leaf->undecide('comment before a closer');

                return;
            }
            $this->advanceCommentDepth($at, $depth);
        }
    }

    /**
     * @phpstan-param CommentDepth $depth
     */
    private function advanceCommentDepth(int $at, array &$depth): void
    {
        $kind = $this->leaf->kinds[$at];
        $code = $this->leaf->codes[$at];
        $read = $kind === PlanLeaf::OPEN || $kind === PlanLeaf::CLOSE
            || ($kind === PlanLeaf::TEXT && !$this->literal($at));
        if ($read && $code === 91) {
            $depth['brackets']++;
        } elseif ($read && $code === 93 && $depth['brackets'] > 0) {
            $depth['brackets']--;
        }
        if ($kind !== PlanLeaf::TEXT || !$read) {
            return;
        }
        if ($code === 91) {
            $depth['textBrackets']++;
        } elseif ($code === 93 && $depth['textBrackets'] > 0) {
            $depth['textBrackets']--;
        }
        $this->advanceCommentBraces($at, $depth);
    }

    /**
     * @phpstan-param CommentDepth $depth
     */
    private function advanceCommentBraces(int $at, array &$depth): void
    {
        $code = $this->leaf->codes[$at];
        if (
            $at === 0 || $this->leaf->kinds[$at - 1] !== PlanLeaf::TEXT
            || $code >= 128 || !str_contains(self::MARKS, self::ascii($code))
        ) {
            return;
        }
        if ($this->leaf->codes[$at - 1] === 123 && !$this->literal($at - 1)) {
            $depth['bracesByMark'][$code]++;
            $depth['textBraces']++;
        } elseif ($this->code($at + 1) === 125 && $depth['bracesByMark'][$code] > 0) {
            $depth['bracesByMark'][$code]--;
            $depth['textBraces']--;
        }
    }

    /**
     * @param int $at
     * @param array<string, mixed> $depth
     */
    private function closesAfterComment(int $at, array $depth): bool
    {
        if ($this->leaf->codes[$at] === 93) {
            return $depth['textBraces'] === 0;
        }

        return ($this->leaf->codes[$at] === 125 || $this->code($at + 1) === 125)
            && $depth['textBrackets'] === 0;
    }

    /**
     * @param int $at
     * @param array<string, mixed> $depth
     */
    private function endsAComment(int $at, array $depth): bool
    {
        if ($this->leaf->kinds[$at] !== PlanLeaf::TEXT || $this->leaf->codes[$at] === 10) {
            return false;
        }
        if ($this->leaf->codes[$at] === 93) {
            return $depth['brackets'] === 0;
        }
        $code = $this->leaf->codes[$at];

        return $code < 128 && str_contains(self::MARKS, self::ascii($code)) && $this->code($at + 1) === 125;
    }
}
