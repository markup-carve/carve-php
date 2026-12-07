<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Node;

/**
 * Internal: the tree edits the navigation extensions share (the carve-js `navigation/common.ts`).
 *
 * @internal
 */
final class NavTree
{
    public static function text(string $value): Node
    {
        $node = new Node('text');
        $node->f['value'] = $value;

        return $node;
    }

    /**
     * Indents each line of `$html` by `$depth` levels of two spaces, except the content of a `<pre>`.
     */
    public static function indent(string $html, int $depth): string
    {
        $pad = str_repeat('  ', $depth);
        $pre = false;
        $out = [];
        foreach (explode("\n", $html) as $line) {
            $out[] = $pre || $line === '' ? $line : $pad . $line;
            if (preg_match('/<pre[\s>]/u', $line) === 1) {
                $pre = true;
            }
            if (str_contains($line, '</pre>')) {
                $pre = false;
            }
        }

        return implode("\n", $out);
    }
}
