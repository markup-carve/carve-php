<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-B-169, C2-W-117: the cells of a row are split before their content is read, so a pipe in a verbatim value that would
 * end its cell takes a backslash, which the value then holds too.
 *
 * @internal
 */
enum ValuePipes
{
    case Bare;

    // Those that split the value when it stands alone.
    case Splitting;

    // Those inside a pair of backtick runs too: a run of the value can pair with one of another cell.
    case All;

    public function in(string $written): string
    {
        $spelled = match ($this) {
            self::Bare => $written,
            self::Splitting => self::outsideCode($written),
            self::All => preg_replace('/\\\\.(*SKIP)(*FAIL)|\|/s', '\\\\|', $written),
        };

        return $spelled ?? $written;
    }

    /**
     * A backslash for each pipe outside a code span, past an escaped character and a backtick run without a closing run.
     */
    public static function outsideCode(string $text): string
    {
        return preg_replace('/(?:\\\\.|(`+)(?!`).*?[^`]\1(?!`)|`+)(*SKIP)(*FAIL)|\|/s', '\\\\|', $text) ?? $text;
    }
}
