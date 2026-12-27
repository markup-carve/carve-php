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
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @var array<int, array{string, list<string>, int}> The name of each file, its entries as JSON and the suppressed losses.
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
            $entries[] = json_encode($data, self::JSON);
        }
        $this->files[] = [$file->name, $entries, $file->result->suppressedDiagnostics];
    }

    /**
     * @param list<list<\MarkupCarve\Carve\Diagnostics\Diagnostic>> $diagnostics What was found after the import of each file.
     */
    public function extend(array $diagnostics): void
    {
        foreach ($diagnostics as $at => $found) {
            foreach ($found as $entry) {
                $this->files[$at][1][] = json_encode($entry, self::JSON);
            }
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\OutputError
     */
    public function write(): void
    {
        $records = [];
        foreach ($this->files as [$name, $entries, $suppressed]) {
            $records[] = '{"file":' . json_encode($name, self::JSON)
                . ',"diagnostics":[' . implode(',', $entries) . '],"suppressed":' . $suppressed . '}';
        }
        $json = '{"files":[' . implode(',', $records) . "]}\n";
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
