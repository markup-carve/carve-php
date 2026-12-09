<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\ImageLine;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * The line-start decisions of the JavaScript writer planner.
 *
 * @phpstan-type Place array{paragraph: bool, inItem: bool, inQuote: bool, inDescriptionList: bool, nested: bool,
 *   item: 'plain'|'task'|null, before: string|null, followed: bool, attributed: bool, documentStart: bool,
 *   line: bool, term: bool, capped: bool}
 *
 * @internal
 */
final class PlanLines
{
    public const NO_ESCAPE = -1;

    public const UNDECIDED = -2;

    /**
     * @phpstan-param Place $place
     */
    public function __construct(private readonly PlanLeaf $leaf, private readonly array $place)
    {
    }

    private function code(int $at): int
    {
        return $this->leaf->codes[$at] ?? -1;
    }

    private static function blank(int $code): bool
    {
        return $code === 32 || $code === 9;
    }

    private static function lineEnd(int $code): bool
    {
        return $code === 10 || $code === -1;
    }

    private function runEnd(int $at, int $code): int
    {
        while ($this->code($at) === $code) {
            $at++;
        }

        return $at;
    }

    private function hasContentBehind(int $at, bool $glued = false): bool
    {
        if (!$glued && $this->code($at) !== 32) {
            return false;
        }
        $end = $glued ? $at + 1 : $at;
        while (self::blank($this->code($end))) {
            $end++;
        }

        return !self::lineEnd($this->code($end));
    }

    private function onlyLineCommentBehind(int $at): bool
    {
        while (self::blank($this->code($at))) {
            $at++;
        }

        return $this->leaf->commentIs($at, PlanLeaf::LINE_COMMENT);
    }

    private function restIsBlank(int $at): bool
    {
        while (self::blank($this->code($at))) {
            $at++;
        }

        return self::lineEnd($this->code($at));
    }

    private function lastOfLine(int $at): int
    {
        $end = $at;
        $length = count($this->leaf->codes);
        while ($end < $length && $this->leaf->codes[$end] !== 10) {
            $end++;
        }
        while ($end > $at && self::blank($this->code($end - 1))) {
            $end--;
        }

        return $end - 1;
    }

    private function lineEndsWith(int $at, int $code): bool
    {
        $last = $this->lastOfLine($at);

        return $last > $at && $this->code($last) === $code;
    }

    private function heading(int $at, int $code): int
    {
        $end = $this->runEnd($at, $code);
        if ($end - $at > 6) {
            return self::NO_ESCAPE;
        }
        if ($this->code($end) === 32) {
            return $at;
        }
        if ($this->code($end) === 9) {
            return self::UNDECIDED;
        }

        return self::lineEnd($this->code($end)) ? self::UNDECIDED : self::NO_ESCAPE;
    }

    private function digits(int $at): int
    {
        $end = $at;
        while ($this->code($end) >= 48 && $this->code($end) <= 57) {
            $end++;
        }
        $mark = $this->code($end);
        if ($end - $at > 9 || ($mark !== 46 && $mark !== 41)) {
            return self::NO_ESCAPE;
        }
        if ($this->code($end + 1) === 123) {
            return $this->markerBlock($end + 1);
        }

        return $this->hasContentBehind($end + 1) ? $end : self::NO_ESCAPE;
    }

    private function bullet(int $at): int
    {
        if ($this->code($at + 1) === 123) {
            return $this->markerBlock($at + 1);
        }

        return $this->hasContentBehind($at + 1) ? $at : self::NO_ESCAPE;
    }

    private function anyLine(int $at, int $code): int
    {
        $end = $this->runEnd($at, $code);
        if ($code === 96) {
            return $end - $at >= 3 && !$this->tickBehind($end) ? $at : self::NO_ESCAPE;
        }
        if ($code === 58) {
            return $end - $at < 3 ? self::NO_ESCAPE : $this->divLine($at, $end);
        }
        if ($code === 37) {
            return $end - $at < 3 ? self::NO_ESCAPE : $this->fence($at, $end);
        }
        if ($code === 42) {
            return $end - $at >= 3 && $this->restIsBlank($end) ? $at : self::NO_ESCAPE;
        }
        if ($code === 124) {
            return $this->pipeLine($at);
        }

        return self::NO_ESCAPE;
    }

    private function tickBehind(int $at): bool
    {
        for (; !self::lineEnd($this->code($at)); $at++) {
            if ($this->code($at) === 96) {
                return true;
            }
        }

        return false;
    }

    private function divLine(int $at, int $end): int
    {
        $after = $end;
        while ($this->code($after) === 32) {
            $after++;
        }
        if (self::lineEnd($this->code($after)) || $after > $end) {
            return $at;
        }
        if ($this->code($after) !== 9) {
            return self::NO_ESCAPE;
        }
        while (self::blank($this->code($after))) {
            $after++;
        }

        return self::lineEnd($this->code($after)) ? $at : self::NO_ESCAPE;
    }

    private function fence(int $at, int $end): int
    {
        return $this->code($end) === 32 || self::lineEnd($this->code($end)) ? $at : self::UNDECIDED;
    }

    private function quoteMark(int $at): int
    {
        $next = $this->code($at + 1);
        if ($next === 32 || self::lineEnd($next)) {
            return $at;
        }

        return $next === 9 ? self::UNDECIDED : self::NO_ESCAPE;
    }

    private function bareDot(int $at): int
    {
        if ($this->code($at + 1) === 123) {
            return $this->markerBlock($at + 1);
        }
        if (!$this->hasContentBehind($at + 1)) {
            return self::NO_ESCAPE;
        }
        $content = $at + 1;
        while (self::blank($this->code($content))) {
            $content++;
        }
        $next = $this->code($content + 1);

        return $this->code($content) === 46 && self::blank($next) ? self::NO_ESCAPE : $at;
    }

    private function markerBlock(int $at): int
    {
        return $this->braceBlocksEnd($at) === self::NO_ESCAPE ? self::NO_ESCAPE : self::UNDECIDED;
    }

    private function hyphenLine(int $at): int
    {
        $end = $this->runEnd($at, 45);
        $fence = $this->place['documentStart'] && $end - $at === 3;
        if ($end - $at >= 3 && !$fence && $this->hasContentBehind($end - 1, true)) {
            return self::NO_ESCAPE;
        }
        if ($end - $at < 3 || !$this->place['documentStart']) {
            return $this->bullet($at);
        }
        for ($unit = $at; $unit < $end; $unit++) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT) {
                return self::UNDECIDED;
            }
        }

        return $this->bullet($at);
    }

    private function pipeLine(int $at): int
    {
        $close = $at + 1;
        while (!self::lineEnd($this->code($close)) && $this->code($close) !== 124) {
            $close++;
        }
        if ($this->code($close) !== 124) {
            return self::NO_ESCAPE;
        }
        if ($this->lineEndsWith($at, 124)) {
            return $this->leaf->kinds[$this->lastOfLine($at)] === PlanLeaf::TEXT ? $at : self::UNDECIDED;
        }
        $last = $at;
        for ($unit = $at + 1, $length = count($this->leaf->codes); $unit < $length && $this->leaf->codes[$unit] !== 10; $unit++) {
            if ($this->leaf->codes[$unit] === 124) {
                $last = $unit;
            }
        }
        if ($last === $at) {
            return self::NO_ESCAPE;
        }

        return $this->leaf->kinds[$last] !== PlanLeaf::TEXT || $this->mayCloseRow($last + 1)
            ? self::UNDECIDED : self::NO_ESCAPE;
    }

    private function mayCloseRow(int $at): bool
    {
        $brace = $this->code($at) === 32 && $this->code($at + 1) === 123 ? $at + 1 : $at;
        $unit = $this->code($brace) === 123 ? $this->braceBlocksEnd($brace) : $at;
        if ($unit < 0) {
            return $unit === self::UNDECIDED;
        }
        $blanks = $unit;
        while (self::blank($this->code($unit))) {
            $unit++;
        }
        $value = $this->code($unit);

        return self::lineEnd($value) || ($unit > $blanks && $value === 37 && $this->code($unit + 1) === 37);
    }

    private function braceBlocksEnd(int $at): int
    {
        if (($this->leaf->kinds[$at] ?? null) === PlanLeaf::OPEN) {
            return self::NO_ESCAPE;
        }
        $end = $at;
        $close = -1;
        $length = count($this->leaf->codes);
        while ($end < $length && $this->leaf->codes[$end] !== 10) {
            if ($this->leaf->codes[$end] === 125) {
                $close = $end;
            }
            $end++;
        }
        for ($unit = $at; $unit < $close; $unit++) {
            $value = $this->leaf->codes[$unit];
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT || $value === 34 || $value === 39 || $value === 92) {
                return self::UNDECIDED;
            }
        }
        $text = $this->leaf->text($at, $end);
        $block = 0;
        while (($text[$block] ?? '') === '{') {
            $next = AttributeParser::read($text, $block, strlen($text), new Attrs());
            if ($next < 0) {
                return $block === 0 ? self::NO_ESCAPE : $at + $block;
            }
            $block = $next;
        }

        return $at + $block;
    }

    private function percent(int $at): int
    {
        return $this->code($at + 1) === 37 ? $at : self::NO_ESCAPE;
    }

    private function firstLine(int $at): int
    {
        $value = $this->code($at);
        if ($value === 35 || $value === 61) {
            return $this->heading($at, $value);
        }
        if ($value >= 48 && $value <= 57) {
            return $this->digits($at);
        }

        return match ($value) {
            62 => $this->quoteMark($at),
            45 => $this->hyphenLine($at),
            42 => $this->runEnd($at, 42) - $at >= 3
                ? $this->anyLine($at, 42) : $this->starLine($at),
            46 => $this->bareDot($at),
            58 => $this->colon($at),
            default => $this->otherLine($at, $value, true),
        };
    }

    private function colon(int $at): int
    {
        $end = $this->runEnd($at, 58);
        if ($end - $at >= 3) {
            return $this->divLine($at, $end);
        }
        if ($end - $at === 2) {
            return $this->twoColons($at, $end);
        }
        if (!self::blank($this->code($end)) && !self::lineEnd($this->code($end))) {
            return self::NO_ESCAPE;
        }

        return $this->place['before'] === 'definition_list' || $this->place['inDescriptionList']
            ? self::UNDECIDED : self::NO_ESCAPE;
    }

    /**
     * A term mark, or a leaf extension line (C2-B-238) when the whole line reads as one.
     */
    private function twoColons(int $at, int $end): int
    {
        $next = $this->code($end);
        if ($next === 32) {
            return $at;
        }
        if ($next === 9) {
            return self::UNDECIDED;
        }
        $line = $this->leaf->text($at, $this->lastOfLine($at) + 1);

        return LineShapes::leafExtension($line, 0, strlen($line)) === null ? self::NO_ESCAPE : $at;
    }

    private function laterColon(int $at): int
    {
        $run = $this->runEnd($at, 58) - $at;
        if ($this->place['term'] && $run < 3) {
            return self::NO_ESCAPE;
        }

        return $this->place['inItem'] && $run === 2 ? self::NO_ESCAPE : $this->colon($at);
    }

    private function laterLine(int $at): int
    {
        $value = $this->code($at);
        if ($value === 123) {
            return self::NO_ESCAPE;
        }
        if ($this->place['inDescriptionList'] && $value === 58) {
            return $this->laterColon($at);
        }
        if ($this->place['inItem'] && $value >= 48 && $value <= 57) {
            return $value === 49 && $this->code($at + 1) < 48 ? $this->digits($at) : self::NO_ESCAPE;
        }
        if ($this->place['inItem'] && ($value === 45 || $value === 42 || $value === 46)) {
            return $this->firstLine($at);
        }
        if ($value === 42 && $this->runEnd($at, 42) - $at < 3) {
            return self::NO_ESCAPE;
        }
        if (!$this->place['inItem'] && self::letter($value)) {
            return self::NO_ESCAPE;
        }

        return $this->otherLine($at, $value, false);
    }

    private function otherLine(int $at, int $value, bool $first): int
    {
        return match ($value) {
            96, 58, 42, 124 => $this->anyLine($at, $value),
            37 => $this->percent($at),
            32, 9 => self::UNDECIDED,
            91 => $this->bracketLine($at, $first),
            123 => $this->braceLine($at, $first),
            94 => $this->caption($at, $first),
            default => $this->letterMarker($at),
        };
    }

    private function caption(int $at, bool $first): int
    {
        if ($this->code($at + 1) !== 9 && !$this->hasContentBehind($at + 1)) {
            return self::NO_ESCAPE;
        }
        if ($this->code($at + 1) === 32 && !$this->onlyLineCommentBehind($at + 1)) {
            return $at;
        }
        if ($first) {
            return $this->place['before'] !== null ? self::UNDECIDED : self::NO_ESCAPE;
        }
        if (!$this->mayBeBlockImage($at)) {
            return self::NO_ESCAPE;
        }
        $unit = $at - 2;
        for (; $unit >= 0 && $this->leaf->codes[$unit] !== 10; $unit--) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT && $this->leaf->kinds[$unit] !== PlanLeaf::ESCAPE) {
                return self::UNDECIDED;
            }
        }
        if ($this->code($unit + 1) !== 33) {
            return self::NO_ESCAPE;
        }
        $above = $this->leaf->text($unit + 1, $at - 1);

        return ImageLine::isImageOnly($above, 0, strlen($above)) ? self::UNDECIDED : self::NO_ESCAPE;
    }

    private function mayBeBlockImage(int $end): bool
    {
        $depth = 0;
        for ($unit = 0; $unit < $end; $unit++) {
            $kind = $this->leaf->kinds[$unit];
            if ($kind === PlanLeaf::OPEN && $depth++ === 0 && !$this->leaf->ownerIs($unit, NodeType::Image)) {
                return false;
            }
            if ($kind === PlanLeaf::CLOSE) {
                $depth--;
            } elseif ($kind !== PlanLeaf::OPEN && $depth === 0 && !$this->blankOrImage($unit)) {
                return false;
            }
        }

        return true;
    }

    private function blankOrImage(int $unit): bool
    {
        $kind = $this->leaf->kinds[$unit];
        $value = $this->leaf->codes[$unit];
        if ($kind === PlanLeaf::TEXT) {
            return self::blank($value) || $value === 10;
        }
        $type = $this->leaf->ownerType($unit);
        if ($type === NodeType::Math) {
            return $this->leaf->read->display($this->leaf->nodeAt($unit));
        }

        return $kind !== PlanLeaf::ATOM
            || in_array($type, [NodeType::Image, NodeType::Comment, NodeType::SoftBreak, NodeType::HardBreak], true);
    }

    private function attributeLine(int $at, bool $first): int
    {
        if (self::bracedOpener($this->code($at + 1)) || !$this->lineEndsWith($at, 125)) {
            return self::NO_ESCAPE;
        }
        if (!$first) {
            return self::UNDECIDED;
        }
        [$line, $whole] = $this->textOfLine($at);
        if (!$whole) {
            return self::UNDECIDED;
        }
        if (!LineShapes::attributeLine($line, 0, strlen($line), new Attrs())) {
            return str_starts_with($line, '{{') || self::mayTakeEscape($line)
                ? self::UNDECIDED : self::NO_ESCAPE;
        }
        $below = $at + strlen($line) + 1;
        $next = $this->nextStructuralLine($below);
        if ($next > count($this->leaf->codes)) {
            return $this->place['attributed'] || $next > $below ? $at
                : ($this->place['followed'] ? self::UNDECIDED : self::NO_ESCAPE);
        }
        [$after, $afterWhole] = $this->textOfLine($next);

        return $afterWhole && LineShapes::attributeLine($after, 0, strlen($after), new Attrs())
            ? self::UNDECIDED : $at;
    }

    private function braceLine(int $at, bool $first): int
    {
        if ($first && !$this->place['nested'] && $this->code($at + 1) === 36) {
            $definition = $this->snippetDefinitionLine($at);
            if ($definition !== self::NO_ESCAPE) {
                return $this->place['attributed'] ? self::UNDECIDED : $definition;
            }
        }

        return $this->attributeLine($at, $first);
    }

    private function snippetDefinitionLine(int $at): int
    {
        $end = $this->textEnd($at);
        $text = $this->leaf->text($at, $end);
        $marker = Syntax::marker($text, 0, strlen($text));
        if ($marker === null) {
            $cut = $end < count($this->leaf->codes) && $this->leaf->codes[$end] !== 10;

            return $cut && Syntax::nameEnd($text, 2, strlen($text)) > 0
                ? self::UNDECIDED : self::NO_ESCAPE;
        }
        for ($unit = $at; $unit < $at + $marker[2]; $unit++) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT) {
                return self::UNDECIDED;
            }
        }
        if ($marker[3] || $this->code($at + $marker[2]) !== 32) {
            return self::NO_ESCAPE;
        }
        for (
            $unit = $at + $marker[2] + 1, $length = count($this->leaf->codes);
            $unit < $length && $this->leaf->codes[$unit] !== 10; $unit++
        ) {
            if ($this->leaf->kinds[$unit] !== PlanLeaf::TEXT || !self::blank($this->leaf->codes[$unit])) {
                return $at;
            }
        }

        return self::NO_ESCAPE;
    }

    private function nextStructuralLine(int $start): int
    {
        $next = $start;
        $length = count($this->leaf->codes);
        while ($this->leaf->commentIs($next, PlanLeaf::LINE_COMMENT)) {
            while ($next < $length && $this->leaf->codes[$next] !== 10) {
                $next++;
            }
            $next++;
        }

        return $next;
    }

    private static function mayTakeEscape(string $line): bool
    {
        return strpbrk($line, "\"'\\") !== false;
    }

    private static function bracedOpener(int $code): bool
    {
        return $code >= 0 && $code < 128 && str_contains('*+,-/^~=', chr($code));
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
            strlen($shape) < 4 || $shape[0] !== '[' || $shape[2] !== ']'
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
        $glued = $this->code($end + 1) === 123;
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
