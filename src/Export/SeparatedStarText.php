<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * The common boundary test for both Markdown inline exporters.
 *
 * @internal
 */
trait SeparatedStarText
{
    /**
     * Whitespace on one side joins the runs; on both sides only a strong inside emphasis reads back (`***b***`,
     * carve#8069).
     */
    private function separatedStarText(string $before, string $after, string $first, string $last, bool $strong): bool
    {
        $before = $this->emittedStarText($before);
        $after = $this->emittedStarText($after);
        $first = $this->emittedStarText($first);
        $last = $this->emittedStarText($last);
        $blankBefore = preg_match('/^\p{White_Space}*$/uD', $before) === 1;
        $blankAfter = preg_match('/^\p{White_Space}*$/uD', $after) === 1;
        if (
            $first === '' || $last === '' || $before === '' || $after === ''
            || (($blankBefore || $blankAfter) && !($strong && $blankBefore && $blankAfter))
        ) {
            return false;
        }
        if (preg_match('/^[\p{L}\p{N}]/u', $first) === 1 && preg_match('/[\p{L}\p{N}]$/uD', $last) === 1) {
            return true;
        }

        return MarkdownSyntax::flanks(
            MarkdownSyntax::charBefore($before, strlen($before)),
            MarkdownSyntax::charAt($first, 0),
            true,
        ) && MarkdownSyntax::flanks(
            MarkdownSyntax::charBefore($last, strlen($last)),
            MarkdownSyntax::charAt($after, 0),
            false,
        );
    }

    /**
     * carve#8190: the inner mark touches the enclosing delimiter on one side (`**a *b***`). The text side must be
     * non-blank, and the inner run there must pair only one way for every reader, or it could close or open the
     * enclosing run.
     */
    private function touchingStarText(string $text, string $first, string $last, bool $atOpening): bool
    {
        $text = $this->emittedStarText($text);
        $first = $this->emittedStarText($first);
        $last = $this->emittedStarText($last);
        if ($first === '' || $last === '' || preg_match('/^\p{White_Space}*$/uD', $text) === 1) {
            return false;
        }
        if ($atOpening) {
            return preg_match('/^\p{White_Space}/u', $first) !== 1
                && $this->runPairsOneWay(MarkdownSyntax::charBefore($last, strlen($last)), MarkdownSyntax::charAt($text, 0), false);
        }

        return preg_match('/\p{White_Space}$/uD', $last) !== 1
            && $this->runPairsOneWay(MarkdownSyntax::charBefore($text, strlen($text)), MarkdownSyntax::charAt($first, 0), true);
    }

    private function runPairsOneWay(string $before, string $after, bool $opening): bool
    {
        return MarkdownSyntax::flanks($before, $after, $opening) && !MarkdownSyntax::flanks($before, $after, !$opening, true);
    }

    private function emittedStarText(string $text): string
    {
        return strpbrk($text, "\r\x7f\xc2") === false ? $text : MarkdownSyntax::clean($text);
    }
}
