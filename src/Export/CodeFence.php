<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\CarveOptionError;

/**
 * A code fence that the fenced content cannot close.
 *
 * @internal
 */
final class CodeFence
{
    /**
     * The shortest fence of `$marker`, three at least, that is longer than every run of it opening a line of
     * `$content`, so no content line closes the fence. C2-B-109: a Carve closer may stand at any column.
     *
     * @param string $content
     * @param string $marker A backtick or a tilde.
     * @param string $indent The pattern of the space a closer may have before it.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError For another marker.
     *
     * @return string
     */
    public static function safe(string $content, string $marker = '`', string $indent = '[ \t]*+'): string
    {
        if ($marker !== '`' && $marker !== '~') {
            throw new CarveOptionError('marker', 'a backtick or a tilde');
        }
        $longest = 0;
        if (preg_match_all('/^' . $indent . '(' . preg_quote($marker, '/') . '+)/m', $content, $m) > 0) {
            foreach ($m[1] as $run) {
                $longest = max($longest, strlen($run));
            }
        }

        return str_repeat($marker, max(3, $longest + 1));
    }
}
