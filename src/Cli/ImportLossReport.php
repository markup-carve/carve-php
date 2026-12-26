<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Option\ImportFormat;

/**
 * The record `import --report-losses` writes: one entry per imported file.
 *
 * @internal
 */
final class ImportLossReport
{
    /**
     * @var list<array{file: string, diagnostics: list<array<string, mixed>>, suppressed: int}>
     */
    private array $files = [];

    public function add(string $file, ImportResult $result, ImportFormat $from, string $input): void
    {
        $entries = [];
        $position = ['offset' => 0, 'line' => 1, 'column' => 1];
        foreach ($result->diagnostics as $entry) {
            if ($entry->channel === Channel::ImportAssessment) {
                continue;
            }
            $data = $entry->jsonSerialize();
            $at = self::placed($entry, $from);
            if ($at !== null) {
                [$data['line'], $data['column']] = Command::location($input, $at, $position);
            }
            $entries[] = $data;
        }
        $this->files[] = ['file' => $file, 'diagnostics' => $entries, 'suppressed' => $result->suppressedDiagnostics];
    }

    /**
     * @param string $path A file, or `-` for standard error.
     * @param resource $err
     *
     * @return bool Whether the report was written.
     */
    public function write(string $path, $err): bool
    {
        $json = json_encode(['files' => $this->files], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if ($path === '-') {
            fwrite($err, $json);

            return true;
        }

        return @file_put_contents($path, $json) !== false;
    }

    /**
     * The entry's start offset where it points into the input. The hub's other offsets point into the HTML it built; an
     * entry it reports at an input line carries that line (carve#7238).
     */
    public static function placed(Diagnostic $entry, ImportFormat $from): ?int
    {
        $placed = $from === ImportFormat::Html || $from === ImportFormat::Bbcode || $entry->sourceLine !== null;

        return $placed ? $entry->range?->startOffset : null;
    }
}
