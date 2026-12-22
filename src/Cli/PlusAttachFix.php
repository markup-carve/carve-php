<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Block\OutlineSink;
use MarkupCarve\Carve\Block\PlusEvent;

/**
 * The `plus-attach` fix (C2-W-162): the range from the plus line, or its marker line, through the last region line,
 * replaced with its plus-free reading (C2-B-252, C2-B-253).
 *
 * @internal
 */
final class PlusAttachFix
{
    /**
     * @param string $source
     *
     * @return array<int, array{0: int, 1: int, 2: string}> Edits by the offset of their plus.
     */
    public function edits(string $source): array
    {
        $edits = [];
        foreach (OutlineSink::read($source)[1] as $event) {
            if ($event->refused === null && $event->lines !== []) {
                $edits[$event->ls] = $this->edit($source, $event);
            }
        }

        return $edits;
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Block\PlusEvent $event
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function edit(string $source, PlusEvent $event): array
    {
        $prefix = $event->prefix;
        $blank = rtrim($prefix, " \t");
        $lines = $event->lines;
        $last = count($lines) - 1;
        $end = $lines[$last][1];
        $texts = [];
        $breaks = [];
        $literal = [false];
        if ($event->marker) {
            [$ls, $le] = $lines[0];
            $texts[] = substr($source, $event->ls, $event->at - $event->ls) . substr($source, $ls, $le - $ls);
            $previous = $le;
            $from = 1;
        } else {
            $texts[] = $blank;
            $previous = $event->le;
            $from = 0;
        }
        for ($k = $from; $k <= $last; $k++) {
            [$ls, $le] = $lines[$k];
            $breaks[] = substr($source, $previous, $ls - $previous);
            $text = substr($source, $ls, $le - $ls);
            $literal[] = isset($event->literal[$ls]);
            $texts[] = trim($text, " \t") === '' ? $blank : $prefix . $text;
            $previous = $le;
        }
        $feed = strpos($source, "\n", $end);
        $texts[] = $feed === false ? '' : substr($source, $feed + 1, 1);
        // C2-B-256: the closer of a body the plus ends stands on its own line above the blank one.
        $out = $event->closer === '' ? '' : $prefix . $event->closer . $breaks[0];
        foreach ($breaks as $k => $break) {
            $out .= ($literal[$k] ? $texts[$k] : $this->escaped($texts[$k], $texts[$k + 1])) . $break;
        }

        $k = count($breaks);

        return [$event->ls, $end, $out . ($literal[$k] ? $texts[$k] : $this->escaped($texts[$k], $texts[$k + 1]))];
    }

    /**
     * C2-B-253: a produced marker-line plus is written `\+` where the next line could let it take effect.
     *
     * @param string $line
     * @param string $next
     *
     * @return string
     */
    private function escaped(string $line, string $next): string
    {
        if ($next === '' || str_contains(" \t\r\n", $next[0]) || !$this->isMarkerPlus($line)) {
            return $line;
        }
        $at = (int)strrpos($line, '+');

        return substr($line, 0, $at) . '\\' . substr($line, $at);
    }

    /**
     * C2-B-241: whether the text of the innermost item marker of the line is a single `+`.
     */
    private function isMarkerPlus(string $line): bool
    {
        $end = strlen(rtrim($line, " \t"));
        $item = false;
        for ($at = strspn($line, " \t"); $at < $end - 1; $at += strspn($line, " \t", $at)) {
            // A term `::` holds inline text only (C2-B-075).
            if ($line[$at] === '>' || ($line[$at] === ':' && $line[$at + 1] === ' ')) {
                $item = false;
                $at++;

                continue;
            }
            $marker = Markers::read($line, $at, $end);
            if ($marker === null) {
                return false;
            }
            $item = true;
            $at = $marker->content;
        }

        return $item && $at === $end - 1 && $line[$at] === '+';
    }
}
