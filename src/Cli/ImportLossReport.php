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
     * Null for standard error, by `-` or by its path.
     */
    private readonly ?WriteTarget $target;

    /**
     * @param string $path A file, or `-` for standard error.
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    public function __construct(private readonly string $path, private readonly ErrorOutput $err)
    {
        $this->target = $path === '-' ? null : (new WriteTarget($path))->orStandardError();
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
        $this->files[] = (new ReportJson())->encode($record);
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\OutputError
     */
    public function write(): void
    {
        $json = '{"files":[' . implode(',', $this->files) . "]}\n";
        if (!($this->target === null ? $this->err->end($json) : $this->target->write($json))) {
            throw new OutputError($this->path . ': cannot be written');
        }
    }
}
