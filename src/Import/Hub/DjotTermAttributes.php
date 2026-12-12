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
    private const MARKER_GROUP = '/^([ \t]*(?:(?:>[ \t]*)|(?:[-*+][ \t]+)|(?:[0-9]+[.)][ \t]+))*:[ \t]+)(\{[^{}\r\n]*\})([ \t]*)(?=\r?$)/m';

    public static function strip(string $source): string
    {
        return preg_replace_callback(self::MARKER_GROUP, static function (array $match): string {
            if (!DjotAttributeOpener::closes([$match[2]])) {
                return $match[0];
            }

            return $match[1] . str_repeat(' ', strlen($match[2])) . $match[3];
        }, $source) ?? $source;
    }
}
