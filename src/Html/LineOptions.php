<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Attrs;

/**
 * The line options of a code block, which stay on its `<pre>` where a caption or a renderer takes the rest.
 *
 * @internal
 */
final class LineOptions
{
    /**
     * @var array<string>
     */
    public const LINE_KEYS = ['data-line-start', 'data-highlight'];

    /**
     * @var array<string>
     */
    public const RENDERER_KEYS = ['data-line-start', 'data-highlight', 'alt', 'inline'];

    /**
     * C2-H-063, C2-H-211: the line options of a captioned code block stay on its `<pre>`, the rest go on the figure.
     *
     * @param \MarkupCarve\Carve\Attrs $attrs
     * @param array<string> $keys
     *
     * @return array{0: \MarkupCarve\Carve\Attrs, 1: \MarkupCarve\Carve\Attrs|null}
     */
    public static function split(Attrs $attrs, array $keys = self::LINE_KEYS): array
    {
        $line = null;
        $outer = null;
        foreach ($attrs->classes as $i => $class) {
            if ($class === 'line-numbers') {
                $line ??= new Attrs();
                $outer ??= clone $attrs;
                $line->classes[] = $class;
                unset($outer->classes[$i]);
            }
        }
        foreach ($attrs->pairs as $i => $pair) {
            if (in_array(strtolower($pair[0]), $keys, true)) {
                $line ??= new Attrs();
                $outer ??= clone $attrs;
                $line->pairs[] = $pair;
                unset($outer->pairs[$i]);
            }
        }
        if ($line === null) {
            return [$attrs, null];
        }
        $outer->classes = array_values($outer->classes);
        $outer->pairs = array_values($outer->pairs);

        return [$outer, $line];
    }
}
