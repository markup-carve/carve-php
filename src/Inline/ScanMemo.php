<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\AttributeMemo;

/**
 * What the searches of a scan found in the text of a content. Each answer depends on the text alone, so the scans of
 * one content share it, and a part that starts behind a failed search does not search the rest again.
 *
 * @internal
 */
final class ScanMemo
{
    /**
     * The last search for each needle: from where, and the offset found or -1.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public array $next = [];

    /**
     * Backtick run length to the run starts in order.
     *
     * @var array<int, array<int>>|null
     */
    public ?array $runs = null;

    /**
     * The last label read, by whether a line comment cuts it: from where to where its close holds, and that close.
     *
     * @var array{0: array{int, int, int}, 1: array{int, int, int}}
     */
    public array $labels = [[-1, -1, -1], [-1, -1, -1]];

    /**
     * @var array{0: int, 1: int}
     */
    public array $xref = [-1, -1];

    public ?LinkTail $tails = null;

    public ?AttributeMemo $attributes = null;

    /**
     * The brackets, braces, stars and slashes of the text, which may count toward the depth cap (C2-I-118).
     */
    public ?int $capMarks = null;
}
