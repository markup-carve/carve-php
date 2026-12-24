<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * Where the rounds of a kind rescue stand in one list: the first child the last round asked at, and the rounds before
 * it that moved forward to it.
 *
 * @internal
 */
final class InlineTrack
{
    /**
     * @var string The characters that can take a backslash.
     */
    private const MARKS = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /**
     * @param \MarkupCarve\Carve\Writer\Check\InlineList $list
     * @param int $place
     * @param int $followed
     * @param array<string, true> $kinds What the rounds of the walk asked for so far (`InlineList::kindOf`).
     * @param bool $walks Whether enough rounds moved forward, however often a jump failed since.
     */
    public function __construct(
        public readonly InlineList $list,
        public readonly int $place,
        public readonly int $followed,
        public readonly array $kinds,
        public readonly bool $walks,
    ) {
    }

    /**
     * Whether a jump over rounds of the walk can have lost no request at a child no window saw: from the child of the
     * track on no braced closer inside a child stays bare, and no character that takes a backslash in another node of
     * the same type. Nor can it have placed one that no round asks for, which the order of the rounds decides where a
     * walk of several kinds has a loose closer.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w The state behind the jump.
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $foreseen What the skipped rounds asked for.
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $asked What the round behind the jump asks for, in the group or in its window.
     */
    public function treatsAlike(WriterState $w, array $foreseen, array $asked): bool
    {
        $kinds = $this->kinds;
        foreach ([...$foreseen, ...$asked] as $escape) {
            $kinds[$this->list->kindOf($escape->node, $escape->at)] = true;
        }
        if (count($kinds) > 1 && $this->placesLooseCloser($w, [...$foreseen, ...$asked])) {
            return false;
        }
        $held = array_fill_keys($this->list->keys($asked), true);

        // A round can ask for all characters of a kind at once, those in front of the walk too.
        return !$this->leavesBare($w, array_diff_key($kinds, $this->kinds), $held, 0, $this->place)
            && !$this->leavesBare($w, $kinds, $held, $this->place, count($this->list->nodes), true);
    }

    /**
     * Whether a character of one of the kinds is bare below the children from `$from` up to `$to`, or any braced closer
     * inside one of them where `$closers` is set.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<string, true> $kinds
     * @param array<string, true> $held The places that count as escaped (`InlineList::keys`).
     * @param int $from
     * @param int $to
     * @param bool $closers
     */
    private function leavesBare(WriterState $w, array $kinds, array $held, int $from, int $to, bool $closers = false): bool
    {
        foreach ($kinds === [] && !$closers ? [] : $this->list->texts($from, $to) as $text) {
            $value = $text->value ?? '';
            $inside = $closers && !$this->list->holds($text);
            $length = strlen($value);
            for ($at = strcspn($value, self::MARKS); $at < $length; $at += 1 + strcspn($value, self::MARKS, $at + 1)) {
                if ($w->hasEscape($text, $at) || isset($held[spl_object_id($text) . '.' . $at])) {
                    continue;
                }
                $closes = $inside && ($value[$at + 1] ?? '') === Marks::RBRACE && isset(Tables::BRACED_MARKS[$value[$at]]);
                if ($closes || isset($kinds[$this->list->kindOf($text, $at)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether one of the escapes is for a closer with no escaped opening brace in its child or the one before it.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     */
    private function placesLooseCloser(WriterState $w, array $escapes): bool
    {
        foreach ($escapes as $escape) {
            $place = $this->list->placeOf($escape);
            if ($place !== null && ($escape->node->value[$escape->at + 1] ?? '') === Marks::RBRACE && !$this->hasOpener($w, $place)) {
                return true;
            }
        }

        return false;
    }

    private function hasOpener(WriterState $w, int $place): bool
    {
        foreach ($this->list->texts(max($place - 1, 0), $place + 1) as $text) {
            foreach ($w->escapesOf($text) as $at) {
                if (($text->value[$at] ?? '') === Marks::LBRACE) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The first of these rounds that ask only for kinds `$steps`, the rounds before them, asked for.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $steps
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Escape>> $rounds
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function alike(array $steps, array $rounds): array
    {
        $kinds = [];
        foreach ($steps as $escape) {
            $kinds[$this->list->kindOf($escape->node, $escape->at)] = true;
        }
        foreach ($rounds as $at => $round) {
            foreach ($round as $escape) {
                if (!isset($kinds[$this->list->kindOf($escape->node, $escape->at)])) {
                    return array_slice($rounds, 0, $at);
                }
            }
        }

        return $rounds;
    }
}
