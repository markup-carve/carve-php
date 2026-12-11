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
    private function separatedStarText(string $before, string $after, string $first, string $last): bool
    {
        $before = $this->emittedStarText($before);
        $after = $this->emittedStarText($after);
        $first = $this->emittedStarText($first);
        $last = $this->emittedStarText($last);
        if (
            $first === '' || $last === '' || preg_match('/^\p{White_Space}*$/uD', $before) === 1
            || preg_match('/^\p{White_Space}*$/uD', $after) === 1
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

    private function emittedStarText(string $text): string
    {
        return strpbrk($text, "\r\x7f\xc2") === false ? $text : MarkdownSyntax::clean($text);
    }
}
