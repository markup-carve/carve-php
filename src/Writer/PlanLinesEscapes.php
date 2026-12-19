<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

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
            if ($this->leaf->codes[$unit] === 93 && $this->code($unit + 1) === 58) {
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
        if ($this->code($at + 1) !== 91 || $this->place['nested']) {
            return $this->bullet($at);
        }
        $mark = $this->leaf->kinds[$at] !== PlanLeaf::TEXT;
        $shape = $mark ? '*' . $this->lineShape($at + 1) : $this->lineShape($at);
        if (LineShapes::abbreviationDef($shape, 0, strlen($shape)) === null) {
            return self::NO_ESCAPE;
        }

        return $mark ? $at + 1 : $at;
    }

    private function taskBoxLine(int $at, string $item): int
    {
        if ($this->code($at + 2) !== 93) {
            return self::NO_ESCAPE;
        }
        if ($item === 'task') {
            return self::UNDECIDED;
        }
        $shape = $this->lineShape($at);
        if (
            strlen($shape) < 4 || $shape[0] !== Atom::OPEN || $shape[2] !== Atom::CLOSE
            || !str_contains(' xX_/!->?', $shape[1]) || $shape[3] !== ' '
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
        return ($code >= 65 && $code <= 90) || ($code >= 97 && $code <= 122);
    }

    private function letterMarker(int $at): int
    {
        $end = $at;
        while ($end - $at < 10 && self::letter($this->code($end))) {
            $end++;
        }
        $after = $this->code($end);
        if ($end === $at || $end - $at > 9 || ($after !== 46 && $after !== 41)) {
            return self::NO_ESCAPE;
        }
        $glued = $this->code($end + 1) === Marks::LBRACE_CODE;
        if (!$glued && !self::blank($this->code($end + 1)) && !self::lineEnd($this->code($end + 1))) {
            return self::NO_ESCAPE;
        }
        $letters = $this->leaf->text($at, $end);
        $roman = strspn($letters, 'ivxlcdm') === strlen($letters)
            || strspn($letters, 'IVXLCDM') === strlen($letters);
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
        if ($value === 37 && $this->insideRawValue($at)) {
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
        if ($value === 42 || $value === 58) {
            return $this->runEnd($at, $value) - $at < 3;
        }

        return in_array($value, [62, 45, 46], true) || ($value >= 48 && $value <= 57) || self::letter($value);
    }

    private function cappedLineEscape(int $at): ?int
    {
        if (!$this->place['capped']) {
            return null;
        }
        $value = $this->code($at);
        if ($value === 43 && $this->restIsBlank($at + 1)) {
            return !$this->place['inQuote'] && $this->leaf->kinds[$at] === PlanLeaf::TEXT ? $at : self::UNDECIDED;
        }
        if (
            ($value === 42 && $this->code($at + 1) === 91)
            || ($value >= 48 && $value <= 57 && $this->code($at + 1) === 41)
        ) {
            return self::UNDECIDED;
        }
        if ($this->opensContainer($at)) {
            return self::NO_ESCAPE;
        }

        return $value === 58 ? $this->cappedColonEscape($at) : null;
    }

    private function cappedColonEscape(int $at): int
    {
        $end = $this->runEnd($at, 58);
        if ($end - $at >= 3 && !$this->restIsBlank($end)) {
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
            !in_array($mark, [42, 43, 45, 46, 41, 58, 62], true)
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
        if ($value >= 33 && $value <= 126 && !self::letter($value) && !($value >= 48 && $value <= 57)) {
            return true;
        }
        $end = $behind;
        while (
            self::letter($this->code($end))
            || ($this->code($end) >= 48 && $this->code($end) <= 57)
        ) {
            $end++;
        }

        return $end > $behind && ($this->code($end) === 46 || $this->code($end) === 41);
    }
}
