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
     * @param string $path A file, or `-` for standard error.
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    public function __construct(private readonly string $path, private readonly ErrorOutput $err)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\OutputError ! From a name that JSON cannot hold.
     */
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
        $this->files[] = (new ReportJson($this->path))->encode($record, $file->name);
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\OutputError
     */
    public function write(): void
    {
        $json = '{"files":[' . implode(',', $this->files) . "]}\n";
        $written = match ($this->path) {
            '' => false,
            '-' => $this->err->end($json),
            default => @file_put_contents((new FilePath($this->path, 'php://stdout'))->path, $json) === strlen($json),
        };
        if (!$written) {
            throw new OutputError($this->path . ': cannot be written');
        }
    }
}
