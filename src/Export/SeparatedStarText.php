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
        $before = MarkdownSyntax::clean($before);
        $after = MarkdownSyntax::clean($after);
        $first = MarkdownSyntax::clean($first);
        $last = MarkdownSyntax::clean($last);
        if ($before === '' || $after === '' || $first === '' || $last === '') {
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
}
