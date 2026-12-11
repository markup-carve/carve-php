<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Keeps a source that combines table continuation and inline footnotes on the readonly route until the two renderers
 * agree on it. Other default source can use the internal source renderer without constructing readonly nodes.
 *
 * @internal
 */
final class SourceRoute
{
    public static function internal(string $source): bool
    {
        if (!str_contains($source, '^[')) {
            return true;
        }
        $footnoteInBlock = false;
        foreach (explode("\n", $source) as $line) {
            if (trim($line) === '') {
                $footnoteInBlock = false;

                continue;
            }
            if (($footnoteInBlock || str_contains($line, '^[')) && preg_match('/^\s*(?:>\s*)?\+(?:\s|\{)/', $line) === 1) {
                return false;
            }
            $footnoteInBlock = $footnoteInBlock || str_contains($line, '^[');
        }

        return true;
    }
}
