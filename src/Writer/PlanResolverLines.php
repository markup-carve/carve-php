<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * A cohesive part of the writer plan resolver.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 * @phpstan-import-type CommentDepth from \MarkupCarve\Carve\Writer\PlanResolver
 *
 * @internal
 */
trait PlanResolverLines
{
    /**
     * @param int $at
     */
    private function resolve(int $at): void
    {
        $code = $this->code($at);
        if (
            in_array($code, [
                Atom::LITERAL_CODE, Atom::DOUBLE_QUOTE_CODE, Atom::TAG_CODE, Atom::MATH_CODE,
                37, Atom::SINGLE_QUOTE_CODE, Atom::MENTION_CODE,
            ], true)
        ) {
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
            case Atom::LITERAL_CODE:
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
            case Atom::DOUBLE_QUOTE_CODE:
            case Atom::SINGLE_QUOTE_CODE:
                $this->quote($at);

                break;
            case Atom::TAG_CODE:
            case Atom::MENTION_CODE:
                if (!$this->literal($at)) {
                    $this->sigil($at);
                }

                break;
            case Atom::MATH_CODE:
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
            case Atom::PLUS_CODE:
                $this->signRun($at, '-', '');

                break;
            case Atom::HYPHEN_CODE:
                $this->hyphen($at);

                break;
            case Atom::DOT_CODE:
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
            case Atom::COLON_CODE:
                if (!$this->literal($at)) {
                    $this->colon($at);
                }

                break;
            case Atom::ANGLE_CODE:
                $this->angle($at);

                break;
            case Atom::EQUALS_CODE:
                $this->signRun($at, '=>', '!<>');

                break;
            case Atom::ARROW_RIGHT_CODE:
                $this->signRun($at, '=', '-=<');

                break;
            case Atom::OPEN_CODE:
                $this->bracket($at);

                break;
            case Atom::ESCAPE_CODE:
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
            case Atom::TICK_CODE:
                $this->backtick($at);

                break;
            case Marks::LBRACE_CODE:
                $this->brace($at);

                break;
            case Marks::RBRACE_CODE:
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
            if ($codes[$end - 1] !== Atom::TICK_CODE) {
                if ($this->startsCommentLine($end - 1)) {
                    $later = [];
                }
                $end--;

                continue;
            }
            $start = $end - 1;
            while ($start > 0 && $codes[$start - 1] === Atom::TICK_CODE) {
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

        return $this->leaf->openDepth === 0 && $before !== Atom::LITERAL_CODE && $before !== Atom::MATH_CODE;
    }

    private function runLength(int $at, int $value): int
    {
        $end = $at;
        while ($this->code($end) === $value) {
            $end++;
        }

        return $end - $at;
    }

    private static function orderedPrefixUnit(int $value): bool
    {
        return PlanCharacterClasses::contains($value, Position::ORDERED_PREFIX);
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
        if (self::orderedPrefixUnit($first)) {
            return $this->orderedMarker($at);
        }
        if ($first === Shape::DOT_CODE) {
            return self::space($this->code($at + 1));
        }
        if (!self::lineTrigger($first)) {
            return false;
        }

        return $this->lineOpener($at, $first);
    }

    private static function lineTrigger(int $value): bool
    {
        return str_contains(Shape::PROBE . Marks::RBRACE, self::ascii($value));
    }

    private function orderedMarker(int $at): bool
    {
        $end = $at;
        while ($end - $at <= Shape::MARKER_MAX && self::orderedPrefixUnit($this->code($end))) {
            $end++;
        }
        $after = $this->code($end);

        return isset(Shape::ORDERED_CODES[$after]) && self::space($this->code($end + 1));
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

        if (isset(Shape::HEADING_CODES[$first])) {
            return self::space($this->code($at + $this->runLength($at, $first)));
        }

        if (isset(Position::SHORT_FENCES[$first])) {
            return $next === $first;
        }

        return match ($first) {
            Shape::QUOTE_CODE, Shape::CAPTION_CODE => self::space($next),
            Shape::STAR_CODE => self::space($next) || $next === Shape::STAR_CODE || $next === Atom::OPEN_CODE,
            Shape::COLON_CODE => self::space($next) || $next === Shape::COLON_CODE,
            Marks::LBRACE_CODE => !$this->nextIs($at, Position::NON_KEY_MARKS) && $this->lineEndsWith($at, Marks::RBRACE_CODE),
            Atom::OPEN_CODE => $this->definitionShape($at),
            default => true,
        };
    }

    private function definitionShape(int $at): bool
    {
        for ($unit = $at, $length = count($this->leaf->codes); $unit < $length && $this->leaf->codes[$unit] !== 10; $unit++) {
            if ($this->leaf->codes[$unit] === Atom::CLOSE_CODE && $this->code($unit + 1) === Shape::DEFINITION_END_CODE) {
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
        if ($first === Shape::PERCENT_CODE && $this->runLength($at, $first) >= Shape::COMMENT_MIN) {
            return true;
        }
        if ($first !== Shape::COLON_CODE) {
            return false;
        }
        $end = $this->runLength($at, Shape::COLON_CODE) + $at;
        $rest = $end;
        while (in_array($this->code($rest), [32, 9], true)) {
            $rest++;
        }

        return $end - $at >= Shape::DIV_MIN && in_array($this->code($rest), [-1, 10], true);
    }

    private function caretLine(): bool
    {
        if (
            $this->code(0) !== Shape::CAPTION_CODE || ($this->leaf->kinds[0] ?? null) !== PlanLeaf::TEXT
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
}
