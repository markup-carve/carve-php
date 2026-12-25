<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The source of the body a fragment spells out: from its first content, which opens the body before the tag does, to
 * its last closer.
 *
 * @internal
 */
final class BodyRange
{
    /**
     * @var string
     */
    private const HIDDEN = '<(script|style|title|template|noscript)\b.*?(?:</\1\s*>|\z)';

    /**
     * What stands before the content: metadata, whitespace, comments, a doctype and stray closers.
     *
     * @var string
     */
    private const LEAD = '~\G(?:' . self::HIDDEN . '|<(?:meta|link|base)\b[^>]*+>?|\s++|<!--.*?(?:-->|\z)|<!doctype[^>]*+>?'
        . '|</(?!body[\s/>]|br[\s/>])[^>]*+>?)~is';

    /**
     * @var string
     */
    private const TAG = '~' . self::HIDDEN . '|<!--.*?(?:-->|\z)|(?<open><body(?=[\s/>]))|(?<close></body(?=[\s/>])[^>]*+>?)~is';

    /**
     * @return array{int, int}|null Null without a body tag.
     */
    public function of(string $html): ?array
    {
        if (stripos($html, '<body') === false) {
            return null;
        }
        $start = 0;
        while (preg_match(self::LEAD, $html, $match, 0, $start) === 1) {
            $start += strlen($match[0]);
        }
        $opened = false;
        $end = strlen($html);
        $at = $start;
        while (preg_match(self::TAG, $html, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $at) === 1) {
            $at = $match[0][1] + strlen((string)$match[0][0]);
            $opened = $opened || $match['open'][0] !== null;
            $end = $match['close'][0] === null ? $end : $at;
        }

        return $opened ? [$start, $end] : null;
    }
}
