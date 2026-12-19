<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Generated\WriterTables;

/**
 * A cohesive part of the writer line plan.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 *
 * @internal
 */
trait PlanLinesEscapes
{
    private function definitionShape(int $at): bool
    {
        for ($unit = $at, $length = count($this->leaf->codes); $unit < $length && $this->leaf->codes[$unit] !== 10; $unit++) {
            if ($this->leaf->codes[$unit] === Atom::CLOSE_CODE && $this->code($unit + 1) === Shape::DEFINITION_END_CODE) {
                return true;
            }
        }

        return false;
    }

    private function bracketLine(int $at, bool $first): int
    {
        if (!$first) {
            return self::NO_ESCAPE;
        }
        if ($this->place['item'] !== null && $this->place['before'] === null) {
            return $this->taskBoxLine($at, $this->place['item']);
        }
        if ($this->place['nested'] || !$this->definitionShape($at)) {
            return self::NO_ESCAPE;
        }
        if ($this->leaf->kinds[$at] === PlanLeaf::ATOM) {
            return $this->isDefinitionLine($at) ? self::UNDECIDED : self::NO_ESCAPE;
        }
        [$line, $whole] = $this->textOfLine($at);
        if (!$whole) {
            return self::UNDECIDED;
        }

        return self::isDefinition($line) ? $at : self::NO_ESCAPE;
    }

    private function starLine(int $at): int
    {
        if ($this->code($at + 1) !== Atom::OPEN_CODE || $this->place['nested']) {
            return $this->bullet($at);
        }
        $mark = $this->leaf->kinds[$at] !== PlanLeaf::TEXT;
        $shape = $mark ? Shape::STAR . $this->lineShape($at + 1) : $this->lineShape($at);
        if (LineShapes::abbreviationDef($shape, 0, strlen($shape)) === null) {
            return self::NO_ESCAPE;
        }

        return $mark ? $at + 1 : $at;
    }

    private function taskBoxLine(int $at, string $item): int
    {
        if ($this->code($at + 2) !== Atom::CLOSE_CODE) {
            return self::NO_ESCAPE;
        }
        if ($item === 'task') {
            return self::UNDECIDED;
        }
        $shape = $this->lineShape($at);
        if (
            strlen($shape) < 4 || $shape[0] !== Atom::OPEN || $shape[2] !== Atom::CLOSE
            || !isset(Tables::TASK_MARKS[$shape[1]]) || $shape[3] !== ' '
        ) {
            return self::NO_ESCAPE;
        }

        return strlen(ltrim(substr($shape, 4), " \t")) > 0 ? $at : self::NO_ESCAPE;
    }

    private function isDefinitionLine(int $at): bool
    {
        $end = $at;
        $length = count($this->leaf->codes);
        while ($end < $length && $this->leaf->codes[$end] !== 10) {
            $end++;
        }

        return self::isDefinition($this->leaf->text($at, $end));
    }

    private static function isDefinition(string $line): bool
    {
        $end = strlen($line);

        return LineShapes::footnoteDef($line, 0, $end) !== null
            || LineShapes::linkDef($line, 0, $end) !== null
            || LineShapes::abbreviationDef($line, 0, $end) !== null;
    }

    private function lineShape(int $at): string
    {
        $end = $this->textEnd($at);
        $line = $this->leaf->text($at, $end);
        if ($end === count($this->leaf->codes) || $this->leaf->codes[$end] === 10) {
            return $line;
        }

        return $line . ($this->leaf->codes[$end] === 32 && $this->leaf->kinds[$end] === PlanLeaf::ATOM ? ' x' : 'x');
    }

    private function textEnd(int $at): int
    {
        $end = $at;
        $length = count($this->leaf->codes);
        while (
            $end < $length && $this->leaf->codes[$end] !== 10
            && ($this->leaf->kinds[$end] === PlanLeaf::TEXT || $this->leaf->kinds[$end] === PlanLeaf::ESCAPE)
        ) {
            $end++;
        }

        return $end;
    }

    /**
     * @return array{string, bool}
     */
    private function textOfLine(int $at): array
    {
        $end = $this->textEnd($at);

        return [$this->leaf->text($at, $end), $end === count($this->leaf->codes) || $this->leaf->codes[$end] === 10];
    }

    private static function letter(int $code): bool
    {
        return PlanCharacterClasses::contains($code, Tables::CHARS_LETTER_OR_ROMAN_NUMBER);
    }

    private function letterMarker(int $at): int
    {
        $end = $at;
        while ($end - $at <= Shape::LETTER_MAX && self::letter($this->code($end))) {
            $end++;
        }
        $after = $this->code($end);
        if ($end === $at || $end - $at > Shape::LETTER_MAX || !isset(Shape::ORDERED_CODES[$after])) {
            return self::NO_ESCAPE;
        }
        $glued = $this->code($end + 1) === Marks::LBRACE_CODE;
        if (!$glued && !self::blank($this->code($end + 1)) && !self::lineEnd($this->code($end + 1))) {
            return self::NO_ESCAPE;
        }
        $letters = $this->leaf->text($at, $end);
        $roman = strspn($letters, Shape::ROMAN_LOWER) === strlen($letters)
            || strspn($letters, Shape::ROMAN_UPPER) === strlen($letters);
        if ($end - $at > 1 && !$roman) {
            return self::NO_ESCAPE;
        }

        return $glued ? $this->markerBlock($end + 1) : self::UNDECIDED;
    }

    private function insideRawValue(int $at): bool
    {
        $owner = $this->leaf->owners[$at] ?? null;
        if (
            $owner === null || $this->leaf->kinds[$at] !== PlanLeaf::ATOM
            || ($this->leaf->owners[$at - 1] ?? null) !== $owner
        ) {
            return false;
        }
        $type = $this->leaf->ownerType($at);

        return in_array(
            $type,
            [NodeType::Code, NodeType::LiteralInline, NodeType::Math, NodeType::RawInline, NodeType::CriticComment],
            true,
        ) || $this->leaf->commentIs($at, PlanLeaf::BRACED_COMMENT);
    }

    private function lineStartRule(int $at, bool $first): ?int
    {
        $owner = ($this->leaf->kinds[$at] ?? null) === PlanLeaf::ATOM
            && ($this->leaf->owners[$at - 1] ?? null) !== ($this->leaf->owners[$at] ?? null) ? $at : null;
        if ($owner !== null && $this->leaf->ownerIs($owner, NodeType::Comment)) {
            return $first && $this->leaf->commentIs($owner, PlanLeaf::LINE_COMMENT) ? self::UNDECIDED : self::NO_ESCAPE;
        }
        $value = $this->code($at);
        if ($value === Shape::PERCENT_CODE && $this->insideRawValue($at)) {
            return self::NO_ESCAPE;
        }
        if ($value === 0xFEFF && $first) {
            return self::UNDECIDED;
        }

        return $value < 0 || $value >= 128 ? self::NO_ESCAPE : null;
    }

    private function opensContainer(int $at): bool
    {
        $value = $this->code($at);
        if ($value === Shape::STAR_CODE || $value === Shape::COLON_CODE) {
            $minimum = $value === Shape::STAR_CODE ? Shape::BREAK_MIN : Shape::DIV_MIN;

            return $this->runEnd($at, $value) - $at < $minimum;
        }

        return in_array($value, [Shape::QUOTE_CODE, Shape::HYPHEN_CODE, Shape::DOT_CODE], true)
            || PlanCharacterClasses::contains($value, Position::ORDERED_PREFIX);
    }

    private function cappedLineEscape(int $at): ?int
    {
        if (!$this->place['capped']) {
            return null;
        }
        $value = $this->code($at);
        if ($value === Shape::CONTINUE_CODE && $this->restIsBlank($at + 1)) {
            return !$this->place['inQuote'] && $this->leaf->kinds[$at] === PlanLeaf::TEXT ? $at : self::UNDECIDED;
        }
        if (
            ($value === Shape::STAR_CODE && $this->code($at + 1) === Atom::OPEN_CODE)
            || (PlanCharacterClasses::contains($value, Shape::DIGITS) && $this->code($at + 1) === Shape::PAREN_CODE)
        ) {
            return self::UNDECIDED;
        }
        if ($this->opensContainer($at)) {
            return self::NO_ESCAPE;
        }

        return $value === Shape::COLON_CODE ? $this->cappedColonEscape($at) : null;
    }

    private function cappedColonEscape(int $at): int
    {
        $end = $this->runEnd($at, Shape::COLON_CODE);
        if ($end - $at >= Shape::DIV_MIN && !$this->restIsBlank($end)) {
            return self::NO_ESCAPE;
        }

        return $this->leaf->kinds[$at] === PlanLeaf::TEXT ? $at : self::UNDECIDED;
    }

    public function lineEscape(int $at, bool $first): int
    {
        $start = $this->lineStartRule($at, $first);
        if ($start !== null) {
            return $start;
        }
        $capped = $this->cappedLineEscape($at);
        if ($capped !== null) {
            return $capped;
        }
        $escape = $first ? $this->firstLine($at) : $this->laterLine($at);
        if ($escape < 0) {
            return $escape;
        }
        if ($this->leaf->kinds[$escape] !== PlanLeaf::TEXT || ($this->leaf->kinds[$escape - 1] ?? null) === PlanLeaf::ESCAPE) {
            return self::UNDECIDED;
        }

        return $this->mayOpenBehindMarker($escape) ? self::UNDECIDED : $escape;
    }

    private function mayOpenBehindMarker(int $escape): bool
    {
        $mark = $this->code($escape);
        if (
            !PlanCharacterClasses::contains(
                $mark,
                Shape::BULLETS . Shape::CONTINUE . WriterTables::ORDERED_DELIMITERS . Shape::COLON . Shape::QUOTE,
            )
            || !self::blank($this->code($escape + 1))
        ) {
            return false;
        }
        $behind = $escape + 1;
        while (self::blank($this->code($behind))) {
            $behind++;
        }
        if (($this->leaf->kinds[$behind] ?? null) !== PlanLeaf::TEXT) {
            return false;
        }
        $value = $this->code($behind);
        if ($value >= 33 && $value <= 126 && !PlanCharacterClasses::contains($value, Position::ORDERED_PREFIX)) {
            return true;
        }
        $end = $behind;
        while (PlanCharacterClasses::contains($this->code($end), Position::ORDERED_PREFIX)) {
            $end++;
        }

        return $end > $behind && isset(Shape::ORDERED_CODES[$this->code($end)]);
    }
}
