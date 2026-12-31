<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use JsonException;

/**
 * A report as JSON. A file name need not be UTF-8, and JSON has no way to hold such a name.
 *
 * @internal
 */
final readonly class ReportJson
{
    /**
     * @param string $path The report as messages name it.
     */
    public function __construct(private string $path)
    {
    }

    /**
     * @param array<string, mixed> $report
     * @param string|null $file The input the report is about, where it is one.
     * @param bool $pretty
     *
     * @throws \MarkupCarve\Carve\Cli\OutputError
     */
    public function encode(array $report, ?string $file = null, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | ($pretty ? JSON_PRETTY_PRINT : 0);
        try {
            return json_encode($report, $flags);
        } catch (JsonException $error) {
            $about = $file === null ? '' : $file . ': ';

            throw new OutputError($this->path . ': cannot be written: ' . $about . $error->getMessage(), 0, $error);
        }
    }
}
