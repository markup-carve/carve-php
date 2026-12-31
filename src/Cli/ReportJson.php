<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * A report as JSON. A file name need not be UTF-8, and JSON has no way to hold such a name: U+FFFD stands for what is
 * invalid, as in the names of `GitCommand`.
 *
 * @internal
 */
final readonly class ReportJson
{
    /**
     * @param array<string, mixed> $report
     * @param bool $pretty
     */
    public function encode(array $report, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

        return json_encode($report, $pretty ? $flags | JSON_PRETTY_PRINT : $flags);
    }
}
