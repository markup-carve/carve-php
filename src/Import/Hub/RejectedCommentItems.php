<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Where a list item ends beside a comment that `RejectedDjotComments` keeps as text.
 *
 * @internal
 */
final class RejectedCommentItems
{
    public function leaves(string $line): bool
    {
        return $line !== '' && $line[0] !== ' ' && $line[0] !== "\t" && !str_starts_with($line, '{%');
    }

    /**
     * As djot.js, no lazy line continues the open comment of an item, so a line left of the item follows the list.
     *
     * @param array<string> $lines
     * @param int $refusal
     * @param bool $inItem
     *
     * @return int|null The line that ends the item.
     */
    public function end(array $lines, int $refusal, bool $inItem): ?int
    {
        return $inItem && preg_match('/\A(?:[ \t>]|\r?\z|(?:[-*+:]|\(?[0-9A-Za-z]+[.)])(?:[ \t]|\r?\z))/', $lines[$refusal] ?? '') !== 1
            ? $refusal : null;
    }
}
