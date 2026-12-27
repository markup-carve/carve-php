<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * What a run of the command line reports about all its files.
 *
 * @internal
 */
final class RunReports
{
    /**
     * An output of the run holds escaped raw HTML that no note named yet.
     *
     * @var bool
     */
    public bool $rawHtmlEscaped = false;

    /**
     * C2-H-052: once per run.
     *
     * @param resource $err
     */
    public function noteRawHtml($err): void
    {
        if ($this->rawHtmlEscaped) {
            fwrite($err, ColdRenderCommand::RAW_HTML_NOTE);
        }
        $this->rawHtmlEscaped = false;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<array<string, mixed>> $records
     * @param array<array<string, mixed>> $includeRecords
     * @param resource $err
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function write(array $values, array $records, array $includeRecords, $err): void
    {
        $onStandardError = '';
        foreach (['report-losses' => $records, 'report-includes' => $includeRecords] as $flag => $entries) {
            $path = $values[$flag] ?? null;
            if (!is_string($path)) {
                continue;
            }
            $report = json_encode(['files' => $entries], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            if ($path === '-') {
                $onStandardError .= $report;
            } elseif (@file_put_contents($path, $report) === false) {
                throw new InputError($path . ': cannot be written', 'output-unwritable');
            }
        }
        // C2-T-015: a report on standard error ends it.
        if ($onStandardError !== '') {
            $this->noteRawHtml($err);
            fwrite($err, $onStandardError);
        }
    }
}
