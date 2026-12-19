<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;

/**
 * The markers of a list (C2-W-042 to C2-W-045) and whether two lists would read as one (C2-W-028).
 *
 * @internal
 */
final class Lists
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LIST_LIST = [NodeType::ListNode, NodeType::ListNode];

    /**
     * C2-B-036: a number marker has at most nine digits.
     *
     * @var int
     */
    private const MAX_DECIMAL = 999999999;

    /**
     * @var array<array{0: int, 1: string}>
     */
    private const ROMAN = [
        [1000, 'm'], [900, 'cm'], [500, 'd'], [400, 'cd'], [100, 'c'], [90, 'xc'], [50, 'l'], [40, 'xl'], [10, 'x'],
        [9, 'ix'], [5, 'v'], [4, 'iv'], [1, 'i'],
    ];

    public function __construct(private State $w)
    {
    }

    /**
     * The marker of each item without the space behind it, and the start value for the attribute line (C2-B-045).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array{0: array<string>, 1: string|null}
     */
    public function markers(Node $node, string $path): array
    {
        $read = $this->w->read;
        $count = count($read->childList($node));
        if (($read->markerKind($node) ?? '') !== 'ordered') {
            return [array_fill(0, $count, $read->markerChar($node) ?? Shape::HYPHEN), null];
        }
        $style = $this->w->read->markerStyle($node) ?? '1';
        $delimiter = $read->markerDelimiter($node) ?? Shape::DOT;
        $start = $read->markerStart($node) ?? 1;
        if ($style !== '1') {
            return $this->letters($style, $delimiter, $start, $count);
        }

        return $this->decimal($node, $path, $delimiter, $start, $count);
    }

    /**
     * C2-W-044: a decimal list, with the bare dot or with written numbers.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $delimiter
     * @param int $start
     * @param int $count
     *
     * @return array{0: array<string>, 1: string|null}
     */
    private function decimal(Node $node, string $path, string $delimiter, int $start, int $count): array
    {
        if ($start > self::MAX_DECIMAL || $start < 0) {
            // C2-W-044, C2-B-219: neither a marker nor a start attribute holds it.
            $this->w->lose($path, 'list', 'marker');
            $start = 1;
        }
        // C2-L-030, C2-L-031: the bare dot for a decimal list with the period, unless the sidecar records numbers.
        $w = $this->w;
        $behindBareDot = $w->bareDotLead !== null && $w->bareDotLead === $w->lead;
        $bare = $delimiter === Shape::DOT && !$behindBareDot && $w->entry($path)?->bare !== false
            && !$this->startsWithDotSpace($node);
        if ($bare) {
            return [array_fill(0, $count, Shape::DOT), $start === 1 ? null : (string)$start];
        }
        $markers = [];
        for ($at = 0; $at < $count; $at++) {
            $markers[] = ($start + $at > self::MAX_DECIMAL ? 1 : $start + $at) . $delimiter;
        }

        return [$markers, null];
    }

    /**
     * C2-W-044: a bare marker cannot precede text opening with ". " without an unplaced escape.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function startsWithDotSpace(Node $node): bool
    {
        foreach ($this->w->read->childList($node) as $item) {
            if ($this->itemStartsWithDotSpace($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $item
     */
    private function itemStartsWithDotSpace(Node $item): bool
    {
        $read = $this->w->read;
        if ($read->isTask($item)) {
            return false;
        }
        $first = $read->childList($item)[0] ?? null;
        if (!$first instanceof Paragraph) {
            return false;
        }
        $text = '';
        foreach ($read->childList($first) as $inline) {
            if (!$inline instanceof ReadonlyText) {
                break;
            }
            $text .= $read->value($inline);
            if (strlen($text) >= 2) {
                break;
            }
        }

        return str_starts_with($text, '. ');
    }

    /**
     * C2-W-045: letters or numerals in sequence; a value no marker holds is the first value of the style.
     *
     * @param string $style
     * @param string $delimiter
     * @param int $start
     * @param int $count
     *
     * @return array{0: array<string>, 1: string|null}
     */
    private function letters(string $style, string $delimiter, int $start, int $count): array
    {
        $first = $this->letter($style, $start);
        $lower = strtolower($style);
        // C2-B-042: a first `i` reads as roman, and a one-letter roman numeral other than `i` as a letter.
        $other = $lower === 'a' ? $start === 9 : $start !== 1 && in_array($start, [5, 10, 50, 100, 500, 1000], true);
        $moved = $first === null || $other;
        $from = $moved ? 1 : $start;
        $markers = [];
        for ($at = 0; $at < $count; $at++) {
            $markers[] = ($this->letter($style, $from + $at) ?? $this->letter($style, 1)) . $delimiter;
        }

        return [$markers, $moved ? (string)$start : null];
    }

    private function letter(string $style, int $value): ?string
    {
        $lower = strtolower($style);
        if ($lower === 'a') {
            $text = $value >= 1 && $value <= 26 ? chr(96 + $value) : null;
        } else {
            $text = $value >= 1 && $value <= 3999 ? $this->roman($value) : null;
        }
        if ($text === null || strlen($text) > Shape::LETTER_MAX) {
            return null;
        }

        return $style === $lower ? $text : strtoupper($text);
    }

    private function roman(int $value): string
    {
        $out = '';
        foreach (self::ROMAN as [$amount, $letters]) {
            while ($value >= $amount) {
                $out .= $letters;
                $value -= $amount;
            }
        }

        return $out;
    }

    /**
     * C2-B-049, C2-B-053: whether the list `b` directly after the list `a` would continue it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $a
     * @param \MarkupCarve\Carve\Ast\Node $b
     *
     * @return bool
     */
    public function sameKind(Node $a, Node $b): bool
    {
        $read = $this->w->read;
        $types = [$read->kind($a), $read->kind($b)];
        if ($types[0] === NodeType::DefinitionList) {
            return $types[1] === NodeType::DefinitionList;
        }
        if ($types !== self::KINDS_LIST_LIST) {
            return false;
        }
        $kind = $read->markerKind($a) ?? '';
        if ($kind !== ($read->markerKind($b) ?? '')) {
            return false;
        }
        if ($kind !== 'ordered') {
            return ($read->markerChar($a) ?? Shape::HYPHEN) === ($read->markerChar($b) ?? Shape::HYPHEN);
        }

        return $this->sameOrderedKind($a, $b);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $a
     * @param \MarkupCarve\Carve\Ast\Node $b
     *
     * @return bool
     */
    private function sameOrderedKind(Node $a, Node $b): bool
    {
        $read = $this->w->read;
        $delimiter = $read->markerDelimiter($b) ?? Shape::DOT;
        if (($read->markerDelimiter($a) ?? Shape::DOT) !== $delimiter) {
            return false;
        }
        $first = $read->markerStyle($a) ?? '1';
        $second = $read->markerStyle($b) ?? '1';

        if ($first === $second) {
            return true;
        }
        if ($first === '1' || $second === '1' || (strtolower($first) !== $first) !== (strtolower($second) !== $second)) {
            return false;
        }
        // C2-W-028: the first written marker of the second list decides whether
        // the parser would keep it in the first list's style.
        $start = $read->markerStart($b) ?? 1;
        [$written] = $this->letters($second, $delimiter, $start, 1);
        $letters = substr(is_string($written[0] ?? null) ? $written[0] : '', 0, -1);

        return strtolower($first) === 'a'
            ? strlen($letters) === 1
            : strlen($letters) === 1 && str_contains(Shape::ROMAN, $letters);
    }
}
