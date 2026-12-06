<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Block\PlusEvent;

/**
 * `plus-attach`, `plus-refused` and `deprecated-continuation-marker`, read from the plus forms the parse recognized
 * (C2-W-162, C2-W-163).
 *
 * @internal
 */
final class PlusRules
{
    /**
     * A line whose content behind quote marks, indentation and item markers is a single `+` (0.1 continuation).
     *
     * @var string
     */
    private const LEGACY = '/^((?:[ \t>]*|[ \t]*(?:(?:>[ \t]*)|(?:[-*]|\.|[0-9]{1,9}[.)]|[A-Za-z][.)]|[IVXLCDMivxlcdm]{2,9}[.)])[ \t]+)*'
        . '(?:[-*]|\.|[0-9]{1,9}[.)]|[A-Za-z][.)]|[IVXLCDMivxlcdm]{2,9}[.)])(?:[ \t]+\[[ xX]\])?[ \t]+))'
        . '\+[ \t]*\r?$/m';

    /**
     * @var string
     */
    private const MARKER_PREFIX = '/(?:^|[ \t>])(?:[-*+]|\.|[0-9]{1,9}[.)]|[A-Za-z][.)]|[IVXLCDMivxlcdm]{2,9}[.)])'
        . '(?:[ \t]+\[[ xX]\])?[ \t]+$/';

    /**
     * The message index of each refusal reason.
     *
     * @var array<string, int>
     */
    private const REFUSED = [
        PlusEvent::BLANK_ABOVE => 0,
        PlusEvent::NEXT_BLANK => 1,
        PlusEvent::NEXT_INDENTED => 2,
        PlusEvent::COMMENT => 3,
        PlusEvent::OTHER => 4,
    ];

    /**
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<\MarkupCarve\Carve\Block\PlusEvent> $events
     *
     * @return void
     */
    public static function run(Context $c, array $events): void
    {
        $effective = [];
        foreach ($events as $event) {
            if ($event->refused === null) {
                $effective[$event->at] = true;
                if ($c->active('plus-attach')) {
                    $last = $event->lines[count($event->lines) - 1][1] ?? $event->le;
                    $feed = strpos($c->source, "\n", $last);
                    $end = $feed === $last || ($feed === $last + 1 && ($c->source[$last] ?? '') === "\r")
                        ? $feed + 1 : $last;
                    $c->report('plus-attach', $event->ls, $end, '');
                }
            } elseif ($c->active('plus-refused')) {
                $c->report('plus-refused', $event->at, $event->at + 1, '', [], self::REFUSED[$event->refused]);
            }
        }
        if ($c->active('deprecated-continuation-marker') && str_contains($c->source, '+')) {
            self::legacy($c, $effective);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<int, true> $effective
     *
     * @return void
     */
    private static function legacy(Context $c, array $effective): void
    {
        if (preg_match_all(self::LEGACY, $c->source, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return;
        }
        $items = null;
        $line = 0;
        foreach ($matches[1] as [$prefix, $start]) {
            $at = $start + strlen($prefix);
            while (isset($c->lines[$line + 1]) && $c->lines[$line + 1]->start <= $at) {
                $line++;
            }
            if ($c->lines[$line]->opaque) {
                continue;
            }
            if (isset($effective[$at])) {
                continue;
            }
            if (preg_match(self::MARKER_PREFIX, $prefix) === 1) {
                $message = 2;
            } else {
                $items ??= self::itemRanges($c);
                $message = self::inside($items, $at) ? 1 : 0;
            }
            $c->report('deprecated-continuation-marker', $at, $at + 1, '', [], $message);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return array<array{0: int, 1: int}>
     */
    private static function itemRanges(Context $c): array
    {
        $ranges = [];
        foreach ($c->layout->nodes() as $node) {
            $pos = $node['pos'] ?? null;
            if (($node['type'] ?? null) !== 'list_item' || !is_array($pos)) {
                continue;
            }
            $start = $pos['startOffset'] ?? null;
            $end = $pos['endOffset'] ?? null;
            if (is_int($start) && is_int($end)) {
                $ranges[] = [$start, $end];
            }
        }

        return $ranges;
    }

    /**
     * @param array<array{0: int, 1: int}> $ranges
     * @param int $at
     *
     * @return bool
     */
    private static function inside(array $ranges, int $at): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($start <= $at && $at < $end) {
                return true;
            }
        }

        return false;
    }
}
