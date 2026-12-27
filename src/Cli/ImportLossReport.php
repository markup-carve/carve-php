<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The record `import --report-losses` writes: one entry per imported file.
 *
 * @internal
 */
final class ImportLossReport
{
    /**
     * @var array<int, \MarkupCarve\Carve\Cli\ImportedFile>
     */
    private array $files = [];

    /**
     * @var resource
     */
    private $err;

    /**
     * @param string $path A file, or `-` for standard error.
     * @param resource $err
     */
    public function __construct(private readonly string $path, $err)
    {
        $this->err = $err;
    }

    public function add(ImportedFile $file): void
    {
        $this->files[] = $file;
    }

    /**
     * @param list<list<\MarkupCarve\Carve\Diagnostics\Diagnostic>> $diagnostics What was found after the import of each file.
     */
    public function extend(array $diagnostics): void
    {
        foreach ($this->files as $at => $file) {
            $this->files[$at] = $file->withDiagnostics($diagnostics[$at]);
        }
    }

    private function entry(ImportedFile $file): string
    {
        $entries = [];
        foreach ($file->losses() as [$entry, $at]) {
            $data = $entry->jsonSerialize();
            if ($at !== null) {
                [$data['line'], $data['column']] = $at;
            }
            $entries[] = $data;
        }
        $record = ['file' => $file->name, 'diagnostics' => $entries, 'suppressed' => $file->result->suppressedDiagnostics];

        return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\OutputError
     */
    public function write(): void
    {
        $json = '{"files":[' . implode(',', array_map($this->entry(...), $this->files)) . "]}\n";
        $written = match ($this->path) {
            '' => false,
            '-' => @fwrite($this->err, $json),
            default => @file_put_contents($this->path, $json),
        };
        if ($written !== strlen($json)) {
            throw new OutputError($this->path . ': cannot be written');
        }
    }
}
