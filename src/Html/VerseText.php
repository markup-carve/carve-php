<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * The text of a line-block line (C2-H-043), for the engine and the readonly renderer alike.
 *
 * @internal
 */
final class VerseText
{
    /**
     * C2-H-043: a run of spaces and tabs is one `&nbsp;` per column when it leads the line or covers two or more
     * columns, else one space. Columns count from the start of the text node; a tab goes to the next multiple of 4.
     *
     * @param string $value
     * @param bool $lead No earlier node of the line has written anything.
     *
     * @return string
     */
    public function write(string $value, bool $lead): string
    {
        $len = strlen($value);
        $i = strcspn($value, " \t");
        if ($i === $len) {
            return Escape::text($value);
        }
        $lead = $lead && $i === 0;
        if (strpos($value, "\t") === false) {
            // Without a tab a run's width is its length: every space beside another space is a no-break space.
            $out = (string)preg_replace('/ (?= )|(?<= ) /', "\u{00A0}", $value);

            return Escape::text($lead && $out[0] === ' ' ? "\u{00A0}" . substr($out, 1) : $out);
        }
        $out = $i > 0 ? Escape::text(substr($value, 0, $i)) : '';
        // One column per code point; plain ASCII skips the count.
        $multibyte = preg_match('/[\x80-\xFF]/', $value) === 1;
        $col = $multibyte ? $i - (int)preg_match_all('/[\x80-\xBF]/', substr($value, 0, $i)) : $i;
        while ($i < $len) {
            $n = strspn($value, " \t", $i);
            $start = $col;
            for ($end = $i + $n; $i < $end; $i++) {
                $col = $value[$i] === "\t" ? ($col & ~3) + 4 : $col + 1;
            }
            $width = $col - $start;
            $out .= $lead || $width > 1 ? str_repeat('&nbsp;', $width) : ' ';
            $lead = false;
            $n = strcspn($value, " \t", $i);
            if ($n > 0) {
                $part = substr($value, $i, $n);
                $out .= Escape::text($part);
                $col += $multibyte ? $n - (int)preg_match_all('/[\x80-\xBF]/', $part) : $n;
                $i += $n;
            }
        }

        return $out;
    }
}
