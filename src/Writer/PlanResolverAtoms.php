<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * A cohesive part of the writer plan resolver.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 * @phpstan-import-type CommentDepth from \MarkupCarve\Carve\Writer\PlanResolver
 *
 * @internal
 */
trait PlanResolverAtoms
{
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
            $this->undecidedIf(self::nameUnit($next), 'sigil end');
        } elseif (in_array($type, [NodeType::Code, NodeType::LiteralInline, NodeType::Math, NodeType::RawInline], true)) {
            $this->undecidedIf($next === Atom::TICK_CODE, 'code end');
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
            if ($this->code($at - 1) === Atom::ESCAPE_CODE && ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT) {
                $doubled[] = $at - 1;
            }
        }
        if ($ends !== []) {
            $this->leaf->lastAtomTick = -1;
            $this->leaf->lastBracket = -1;
            foreach ($this->leaf->codes as $at => $code) {
                if ($code === Atom::TICK_CODE && $this->leaf->kinds[$at] === PlanLeaf::ATOM) {
                    $this->leaf->lastAtomTick = $at;
                }
                if ($code === Atom::CLOSE_CODE) {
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
        return $this->leaf->codes[$at] === Atom::OPEN_CODE && $this->code($at + 1) === Atom::CARET_CODE
            && ($this->leaf->kinds[$at + 1] ?? null) === PlanLeaf::TEXT;
    }

    /**
     * @param int $at
     */
    private function startsNoteCandidate(int $at): bool
    {
        return $this->leaf->codes[$at] === Atom::OPEN_CODE && $this->code($at - 1) === Atom::CARET_CODE
            && ($this->leaf->kinds[$at - 1] ?? null) === PlanLeaf::TEXT
            && ($this->escaped[$at - 1] ?? 0) === 0 && ($this->leaf->kinds[$at - 2] ?? null) !== PlanLeaf::ESCAPE;
    }

    /**
     * @param int $at
     */
    private function openMark(int $at): void
    {
        $this->leaf->openDepth++;
        if ($this->leaf->codes[$at] !== Marks::LBRACE_CODE || $this->code($at + 1) !== 95) {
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
            && PlanCharacterClasses::contains($this->code($equals), Tables::ATTR_KEY_REST)
        ) {
            $equals++;
        }
        if (
            ($this->leaf->kinds[$equals] ?? null) !== PlanLeaf::TEXT || $this->code($equals) !== Marks::ATTRIBUTE_SEPARATOR_CODE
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
        $block = $value === Marks::LBRACE_CODE ? $this->attributeBlockEnd($at) : -1;
        if ($block >= 0 && $this->behindHost($at)) {
            $this->hostBlockEscape($at, $block);
        } elseif ($block >= 0) {
            return $this->opaqueBlock($at, $block);
        }
        $this->resolve($at);
        if (str_contains(self::MARKS . Marks::LBRACE, self::ascii($value))) {
            $this->leaf->textMark = true;
        }
        if (
            str_contains(self::MARKS . '{[<!$:@#%&`"\'', self::ascii($value))
            && ($this->leaf->kinds[$at - 1] ?? null) !== PlanLeaf::ESCAPE
        ) {
            $this->leaf->textOpener = true;
        }

        return $at + 1;
    }

    private static function inlineTrigger(int $value): bool
    {
        return str_contains(Atom::DECIDED . Marks::MARKS, self::ascii($value));
    }

    /**
     * @param int $at
     */
    private function attributeBlockEnd(int $at): int
    {
        if ($this->literal($at)) {
            return -1;
        }
        // A quoted value can contain a brace. Keep the last possible close for the reader.
        $end = -1;
        $limit = min(count($this->leaf->codes), $at + self::LONGEST_BLOCK);
        for ($unit = $at + 1; $unit < $limit; $unit++) {
            $code = $this->leaf->codes[$unit];
            if ($code === 10) {
                break;
            }
            if ($code === Marks::RBRACE_CODE) {
                $end = $unit + 1;
            }
        }
        if ($end < 0) {
            return -1;
        }
        $text = $this->writtenText($at, $end);
        $bytes = AttributeParser::read($text, 0, strlen($text), new Attrs());
        if ($bytes < 0) {
            return -1;
        }
        if ($bytes === strlen($text)) {
            return $end;
        }
        $block = $this->leaf->prefixUnits($text, $bytes);
        if (!str_contains($text, '\\')) {
            return $at + $block;
        }
        // A planned backslash occupies a written unit but has no unit of its own in the leaf.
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
                && in_array($next, [Position::DEFER_AFTER_NAME_CODE, Atom::HYPHEN_CODE, Atom::JOINER_CODE], true)
            ) {
                $lengthens = $next === Position::DEFER_AFTER_NAME_CODE ? true : $this->lengthensName($at, $end);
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
        return $value === Atom::JOINER_CODE || PlanCharacterClasses::contains($value, Tables::SIGIL_MENTION_CHARS);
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
        if (Chars::isWord($next) || Chars::inRanges($next, UnicodeTables::UNICODE_MARK_RANGES)) {
            return -1;
        }
        $p = 0;
        $letters = false;
        for (; $p < $length; $p++) {
            $code = $codes[$p];
            if (PlanCharacterClasses::contains($code, Tables::SIGIL_MENTION_CHARS)) {
                $letters = $letters || ($code >= 65 && $code <= 90) || ($code >= 97 && $code <= 122);
            } elseif (
                $code !== Atom::JOINER_CODE || $p === 0 || $codes[$p - 1] === Atom::JOINER_CODE
                || !PlanCharacterClasses::contains($codes[$p + 1] ?? -1, Tables::SIGIL_MENTION_CHARS)
            ) {
                break;
            }
        }
        while ($p > 0 && PlanCharacterClasses::contains($codes[$p - 1], Atom::NAME_TRIM)) {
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
                $kind === PlanLeaf::TEXT && $code === Marks::LBRACE_CODE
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
                $this->leaf->kinds[$at] !== PlanLeaf::ATOM || !PlanCharacterClasses::contains($unit, Atom::QUOTES)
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
            || (!$this->leaf->codes->contains(Atom::OPEN_CODE) && !$this->leaf->codes->contains(Marks::LBRACE_CODE))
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
        if ($read && $code === Atom::OPEN_CODE) {
            $depth['brackets']++;
        } elseif ($read && $code === Atom::CLOSE_CODE && $depth['brackets'] > 0) {
            $depth['brackets']--;
        }
        if ($kind !== PlanLeaf::TEXT || !$read) {
            return;
        }
        if ($code === Atom::OPEN_CODE) {
            $depth['textBrackets']++;
        } elseif ($code === Atom::CLOSE_CODE && $depth['textBrackets'] > 0) {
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
        if ($this->leaf->codes[$at - 1] === Marks::LBRACE_CODE && !$this->literal($at - 1)) {
            $depth['bracesByMark'][$code]++;
            $depth['textBraces']++;
        } elseif ($this->code($at + 1) === Marks::RBRACE_CODE && $depth['bracesByMark'][$code] > 0) {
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
        if ($this->leaf->codes[$at] === Atom::CLOSE_CODE) {
            return $depth['textBraces'] === 0;
        }

        return ($this->leaf->codes[$at] === Marks::RBRACE_CODE || $this->code($at + 1) === Marks::RBRACE_CODE)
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
        if ($this->leaf->codes[$at] === Atom::CLOSE_CODE) {
            return $depth['brackets'] === 0;
        }
        $code = $this->leaf->codes[$at];

        return $code < 128 && str_contains(self::MARKS, self::ascii($code)) && $this->code($at + 1) === Marks::RBRACE_CODE;
    }
}
