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
        return preg_match('/[\p{L}\p{N}]\s*$/uD', $before) === 1
            && preg_match('/^\s*[\p{L}\p{N}]/u', $after) === 1
            && preg_match('/^\s/u', $first) !== 1
            && preg_match('/\s$/uD', $last) !== 1;
    }
}
