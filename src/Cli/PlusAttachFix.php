<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\PlusEvent;
use MarkupCarve\Carve\Block\TreeSink;

/**
 * The `plus-attach` fix (C2-W-162): the range from the plus line, or its marker line, through the last region line,
 * replaced with its plus-free reading (C2-B-252, C2-B-253).
 *
 * @internal
 */
final class PlusAttachFix
{
    /**
     * An item marker line whose text is a single `+`.
     *
     * @var string
     */
    private const MARKER_PLUS = '/^[ \t>]*(?:[-*]|\.|[0-9]{1,9}[.)]|[A-Za-z][.)]|[IVXLCDMivxlcdm]{2,9}[.)])[ \t]+'
        . '(?:\[[^\]\n]\][ \t]+)?\+[ \t]*$/';

    /**
     * @param string $source
     *
     * @return array<int, array{0: int, 1: int, 2: string}> Edits by the offset of their plus.
     */
    public static function edits(string $source): array
    {
        $parser = new BlockParser(new TreeSink($source));
        $parser->parse($source);
        $edits = [];
        foreach ($parser->plusEvents as $event) {
            if ($event->refused === null && $event->lines !== []) {
                $edits[$event->ls] = self::edit($source, $event);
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
    private static function edit(string $source, PlusEvent $event): array
    {
        $prefix = $event->prefix;
        $blank = rtrim($prefix, " \t");
        $lines = $event->lines;
        $last = count($lines) - 1;
        $end = $lines[$last][1];
        $texts = [];
        $breaks = [];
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
            $texts[] = trim($text, " \t") === '' ? $blank : $prefix . $text;
            $previous = $le;
        }
        $feed = strpos($source, "\n", $end);
        $texts[] = $feed === false ? '' : substr($source, $feed + 1, 1);
        $out = '';
        foreach ($breaks as $k => $break) {
            $out .= self::escaped($texts[$k], $texts[$k + 1]) . $break;
        }

        return [$event->ls, $end, $out . self::escaped($texts[count($breaks)], $texts[count($breaks) + 1])];
    }

    /**
     * C2-B-253: a produced marker-line plus is written `\+` where the next line could let it take effect.
     *
     * @param string $line
     * @param string $next
     *
     * @return string
     */
    private static function escaped(string $line, string $next): string
    {
        if ($next === '' || str_contains(" \t\r\n", $next[0]) || preg_match(self::MARKER_PLUS, $line) !== 1) {
            return $line;
        }
        $at = (int)strrpos($line, '+');

        return substr($line, 0, $at) . '\\' . substr($line, $at);
    }
}
