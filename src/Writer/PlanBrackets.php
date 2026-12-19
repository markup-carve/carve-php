<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * Internal engine type.
 *
 * @internal
 */
final class PlanBrackets
{
    /**
     * @var int
     */
    private const LITERAL = 0;

    /**
     * @var int
     */
    private const ESCAPE_OPENER = 1;

    /**
     * @var int
     */
    private const NO_DECISION = 2;

    /**
     * @var int
     */
    private const DEPTH_CAP = 200;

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

    /**
     * @param int $at
     */
    private function isBracket(int $at): bool
    {
        $kind = $this->leaf->kinds[$at];
        if (
            !in_array($kind, [PlanLeaf::TEXT, PlanLeaf::OPEN, PlanLeaf::CLOSE], true)
            || ($this->leaf->opaque[$at] ?? false)
        ) {
            return false;
        }

        return $kind !== PlanLeaf::TEXT || (($this->escaped[$at] ?? 0) === 0
            && ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ESCAPE);
    }

    /**
     * @param int $at
     */
    private function isReadText(int $at): bool
    {
        return ($this->leaf->kinds[$at] ?? null) === PlanLeaf::TEXT && ($this->escaped[$at] ?? 0) === 0
            && ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ESCAPE;
    }

    /**
     * @param int $at
     */
    public function isFootnoteCaret(int $at): bool
    {
        if ($this->code($at) !== Atom::CARET_CODE || !$this->isReadText($at) || $this->leaf->inNote($at)) {
            return false;
        }

        return !($this->code($at - 1) === Marks::LBRACE_CODE && $this->isReadText($at - 1));
    }

    private function labelEnd(int $at, bool $full = true): int
    {
        if ($full && $this->code($at) === 64) {
            return self::LITERAL;
        }
        $blank = true;
        for ($unit = $at, $count = count($this->leaf->codes); $unit < $count; $unit++) {
            $value = $this->leaf->codes[$unit];
            if ($value === 37) {
                return self::NO_DECISION;
            }
            if ($value === Atom::CLOSE_CODE && ($this->leaf->kinds[$unit - 1] ?? null) !== PlanLeaf::ESCAPE) {
                return $blank && $unit > $at ? self::LITERAL : self::ESCAPE_OPENER;
            }
            if ($value !== 32 && $value !== 9 && $value !== 10) {
                $blank = false;
            }
        }

        return self::LITERAL;
    }

    /**
     * @param int $at
     */
    private function braceReading(int $at): int
    {
        $end = $at;
        $count = count($this->leaf->codes);
        while ($end < $count && $this->isReadText($end)) {
            $end++;
        }
        $text = $this->leaf->text($at, $end);
        $forms = AttributeParser::read($text, 0, strlen($text), new Attrs()) >= 0;
        if ($forms) {
            return self::ESCAPE_OPENER;
        }

        return $end === $count ? self::LITERAL : self::NO_DECISION;
    }

    private function referenceReading(int $opener, int $closer): int
    {
        if ($closer === $opener + 1) {
            return self::NO_DECISION;
        }

        return $this->code($closer + 2) === Atom::CLOSE_CODE
            ? $this->labelEnd($opener + 1, false) : $this->labelEnd($closer + 2);
    }

    /**
     * @param int $opener
     * @param int $closer
     * @param bool $hasKeys
     * @param array<int, int>|null $closes
     */
    private function pairReading(
        int $opener,
        int $closer,
        bool $hasKeys,
        ?array &$closes,
    ): int {
        if ($hasKeys) {
            return self::NO_DECISION;
        }
        if ($this->isFootnoteCaret($opener - 1)) {
            return self::ESCAPE_OPENER;
        }
        if ($this->code($opener + 1) === Atom::CARET_CODE) {
            return self::NO_DECISION;
        }
        $next = $this->code($closer + 1);
        if ($next === Atom::OPEN_CODE && $this->isReadText($closer + 1)) {
            return $this->referenceReading($opener, $closer);
        }
        if ($next === Marks::LBRACE_CODE && $this->isReadText($closer + 1)) {
            return $this->braceReading($closer + 1);
        }
        if ($next === 58) {
            return self::LITERAL;
        }
        if ($next === Atom::TAIL_CODE) {
            return $this->closesOnLine($closer + 2, $closes) ? self::NO_DECISION : self::LITERAL;
        }

        return $next < 0 || !in_array($next, [Atom::TAIL_CODE, Atom::OPEN_CODE, Marks::LBRACE_CODE], true)
            ? self::LITERAL : self::NO_DECISION;
    }

    /**
     * @param-out array<int, int> $closes
     *
     * @param int $at
     * @param array<int, int>|null $closes
     */
    private function closesOnLine(int $at, ?array &$closes): bool
    {
        if ($closes === null) {
            $closes = array_fill(0, count($this->leaf->codes) + 1, 0);
            for ($unit = count($this->leaf->codes) - 1; $unit >= 0; $unit--) {
                $value = $this->leaf->codes[$unit];
                $closes[$unit] = $value === Atom::TAIL_END_CODE ? 1 : ($value === 10 ? 0 : $closes[$unit + 1]);
            }
        }

        return ($closes[$at] ?? 0) === 1;
    }

    /**
     * @param int $at
     * @param array<int, int> $openers
     * @param bool $hasKeys
     * @param array<int, int>|null $closes
     */
    private function closePair(
        int $at,
        array &$openers,
        bool $hasKeys,
        ?array &$closes,
    ): void {
        $opener = array_pop($openers);
        if ($opener === null) {
            return;
        }
        $textOpener = $this->leaf->kinds[$opener] === PlanLeaf::TEXT;
        if ($textOpener !== ($this->leaf->kinds[$at] === PlanLeaf::TEXT)) {
            $this->leaf->undecide('bracket pair');

            return;
        }
        if (!$textOpener) {
            return;
        }
        $reading = $this->pairReading($opener, $at, $hasKeys, $closes);
        if ($reading === self::NO_DECISION || ($reading === self::ESCAPE_OPENER && $openers !== [])) {
            $this->leaf->undecide('bracket pair');

            return;
        }
        if ($reading === self::ESCAPE_OPENER) {
            $this->escaped[$this->keepsBracket($opener, $at) ? $opener - 1 : $opener] = 1;
        }
        $colon = $this->leaf->extensions[$opener] ?? null;
        if ($colon === null) {
            return;
        }
        if ($colon > 0 && ($this->leaf->kinds[$colon - 1] ?? null) !== PlanLeaf::TEXT) {
            $this->leaf->undecide('extension');

            return;
        }
        $this->escaped[$colon] = 1;
    }

    /**
     * @param int $opener
     * @param int $closer
     */
    private function keepsBracket(int $opener, int $closer): bool
    {
        if (!$this->isFootnoteCaret($opener - 1)) {
            return false;
        }
        $last = $closer - 1;
        $next = $this->code($closer + 1);

        return $this->leaf->commentIs($last, PlanLeaf::LINE_COMMENT)
            && !in_array($next, [Atom::TAIL_CODE, Atom::OPEN_CODE, Marks::LBRACE_CODE], true);
    }

    /**
     * @param bool $hasKeys
     */
    public function checkBrackets(bool $hasKeys): void
    {
        $openers = [];
        $closes = null;
        $nodes = 0;
        for ($at = 0, $count = count($this->leaf->codes); $at < $count && $this->leaf->undecided === null; $at++) {
            $kind = $this->leaf->kinds[$at];
            if ($kind === PlanLeaf::OPEN) {
                $nodes++;
            } elseif ($kind === PlanLeaf::CLOSE) {
                $nodes--;
            }
            $value = $this->leaf->codes[$at];
            $this->decideBareCloser($at, $openers, $hasKeys);
            if (($value !== Atom::OPEN_CODE && $value !== Atom::CLOSE_CODE) || !$this->isBracket($at)) {
                continue;
            }
            $this->leaf->cursor = $at;
            if ($value === Atom::OPEN_CODE && count($openers) + $nodes >= self::DEPTH_CAP) {
                $this->leaf->undecide('depth cap');

                return;
            }
            if ($value === Atom::OPEN_CODE) {
                $openers[] = $at;
            } else {
                $this->closePair($at, $openers, $hasKeys, $closes);
            }
        }
        $this->checkSourceLinkBoundary($openers);
    }

    /**
     * @param int $at
     * @param array<int, int> $openers
     * @param bool $hasKeys
     */
    private function decideBareCloser(
        int $at,
        array &$openers,
        bool $hasKeys,
    ): void {
        if (
            $this->code($at) !== Atom::CLOSE_CODE || $this->leaf->kinds[$at] !== PlanLeaf::TEXT
            || ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ESCAPE
        ) {
            return;
        }
        $top = $openers[count($openers) - 1] ?? null;
        if ($top === null || $this->leaf->kinds[$top] !== PlanLeaf::OPEN || !$this->leaf->ownerIs($top, NodeType::Link)) {
            return;
        }
        foreach ($openers as $opener) {
            if ($this->leaf->kinds[$opener] === PlanLeaf::TEXT) {
                if (!$this->escapesOpenersBelow($top, $at, $openers, $hasKeys)) {
                    $this->leaf->undecide('case-five closer');
                }

                return;
            }
        }
    }

    /**
     * @param int $top
     * @param int $at
     * @param array<int, int> $openers
     * @param bool $hasKeys
     */
    private function escapesOpenersBelow(
        int $top,
        int $at,
        array &$openers,
        bool $hasKeys,
    ): bool {
        if ($hasKeys || $this->code($top + 1) === Atom::CARET_CODE) {
            return false;
        }
        $next = $this->code($at + 1);
        if (in_array($next, [Atom::OPEN_CODE, Marks::LBRACE_CODE], true) || !$this->onlyBareCloser($top, $at)) {
            return false;
        }
        $below = array_slice($openers, 0, -1);
        if ($below === [] || !$this->plainTextBetween($below[0], $top)) {
            return false;
        }
        foreach ($below as $opener) {
            if (!$this->plainOpener($opener)) {
                return false;
            }
        }
        foreach ($below as $index => $opener) {
            if ($index === count($below) - 1 || !$this->runContinues($opener)) {
                $this->escaped[$opener] = 1;
            }
        }
        array_splice($openers, 0, count($below));

        return true;
    }

    private function onlyBareCloser(int $top, int $at): bool
    {
        for ($unit = $top + 1; $unit < $at; $unit++) {
            if ($this->isTextBracket($unit)) {
                return false;
            }
        }
        $count = count($this->leaf->codes);
        for ($close = $at + 1; $close < $count && $this->leaf->kinds[$close] !== PlanLeaf::CLOSE; $close++) {
            if ($this->leaf->kinds[$close] !== PlanLeaf::TEXT || $this->isTextBracket($close)) {
                return false;
            }
        }

        return ($this->leaf->owners[$close] ?? null) === $this->leaf->owners[$top] && $this->code($close + 1) === Atom::TAIL_CODE
            && ($this->leaf->kinds[$close + 1] ?? null) === PlanLeaf::ATOM;
    }

    private function runContinues(int $at): bool
    {
        return $this->code($at - 1) === Atom::OPEN_CODE && ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT
            && ($this->leaf->kinds[$at - 2] ?? null) !== PlanLeaf::ESCAPE;
    }

    private function isTextBracket(int $at): bool
    {
        return in_array($this->code($at), [Atom::OPEN_CODE, Atom::CLOSE_CODE], true)
            && ($this->leaf->kinds[$at] ?? null) === PlanLeaf::TEXT;
    }

    private function plainTextBetween(int $from, int $top): bool
    {
        for ($unit = $from; $unit < $top; $unit++) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT || $this->leaf->codes[$unit] === Atom::CLOSE_CODE) {
                return false;
            }
        }

        return true;
    }

    private function plainOpener(int $opener): bool
    {
        $before = $this->code($opener - 1);

        return $before !== Atom::CARET_CODE && $before !== Atom::IMAGE_CODE && $before !== Atom::ESCAPE_CODE
            && !isset($this->leaf->extensions[$opener]) && !$this->leaf->inNote($opener);
    }

    /**
     * @param array<int, int> $openers
     */
    private function checkSourceLinkBoundary(array $openers): void
    {
        if ($this->leaf->undecided === null) {
            foreach ($openers as $at) {
                if (
                    $this->leaf->kinds[$at] === PlanLeaf::TEXT && $at > 0 && $this->code($at - 1) === Atom::CLOSE_CODE
                    && $this->leaf->ownerIs($at - 1, NodeType::Link)
                ) {
                    $this->leaf->undecide('reference boundary');

                    break;
                }
            }
        }
        if ($this->leaf->undecided === null && $openers !== []) {
            $first = $openers[0];
            for ($unit = $first + 1, $count = count($this->leaf->codes); $unit < $count; $unit++) {
                if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT && $this->leaf->ownerIs($unit, NodeType::FootnoteRef)) {
                    $this->leaf->undecide('bracket atom boundary');

                    break;
                }
            }
        }
    }
}
