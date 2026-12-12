<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Djot discards a standalone attribute group on a definition marker line.
 *
 * @internal
 */
final class DjotTermAttributes
{
    /**
     * A standalone attribute group on a definition marker, including its container markers.
     *
     * @var string
     */
    private const MARKER_GROUP = '/^([ \t]*(?:(?:>[ \t]*)|(?:[-*+][ \t]+)|(?:[0-9]+[.)][ \t]+))*:[ \t]+)(\{[^{}\r\n]*\})([ \t]*)(?=\r?$)/';

    public function stripLine(string $line): string
    {
        if (preg_match(self::MARKER_GROUP, $line, $match) !== 1 || !DjotAttributeOpener::closes([$match[2]])) {
            return $line;
        }

        return $match[1] . str_repeat(' ', strlen($match[2])) . $match[3];
    }
}
