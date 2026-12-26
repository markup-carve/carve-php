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
     * @var list<string> The entry of each file, as JSON.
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
        $entries = [];
        foreach ($file->losses() as [$entry, $at]) {
            $data = $entry->jsonSerialize();
            if ($at !== null) {
                [$data['line'], $data['column']] = $at;
            }
            $entries[] = $data;
        }
        $record = ['file' => $file->name, 'diagnostics' => $entries, 'suppressed' => $file->result->suppressedDiagnostics];
        $this->files[] = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\OutputError
     */
    public function write(): void
    {
        $json = '{"files":[' . implode(',', $this->files) . "]}\n";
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
