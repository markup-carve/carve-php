<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Option\ImportFormat;

/**
 * One imported input, and where its losses are.
 *
 * @internal
 */
final readonly class ImportedFile
{
    public function __construct(
        public string $name,
        public ImportResult $result,
        private ImportFormat $from,
        private string $input,
    ) {
    }

    /**
     * @return list<array{\MarkupCarve\Carve\Diagnostics\Diagnostic, array{int, int}|null}> Each loss (C2-T-025) with its
     *   line and column in the input.
     */
    public function losses(): array
    {
        $losses = [];
        foreach ($this->entries() as $entry) {
            if ($entry[0]->channel === Channel::RenderLoss) {
                $losses[] = $entry;
            }
        }

        return $losses;
    }

    /**
     * @return list<array{\MarkupCarve\Carve\Diagnostics\Diagnostic, array{int, int}|null}> Each entry but the construct
     *   assessments, with its line and column in the input.
     */
    private function entries(): array
    {
        $entries = [];
        $position = ['offset' => 0, 'line' => 1, 'column' => 1];
        foreach ($this->result->diagnostics as $entry) {
            if ($entry->channel === Channel::ImportAssessment) {
                continue;
            }
            $at = $this->offset($entry);
            $entries[] = [$entry, $at === null ? null : Command::location($this->input, $at, $position)];
        }

        return $entries;
    }

    /**
     * The entry's start offset where it points into the input. The hub's other offsets point into the HTML it built; an
     * entry it reports at an input line carries that line (carve#7238).
     */
    private function offset(Diagnostic $entry): ?int
    {
        $placed = $this->from === ImportFormat::Html || $this->from === ImportFormat::Bbcode || $entry->sourceLine !== null;

        return $placed ? $entry->range?->startOffset : null;
    }

    public function writeDiagnostics(ErrorOutput $err): void
    {
        foreach ($this->entries() as [$entry, $at]) {
            $where = $this->name . ($at === null ? '' : ':' . $at[0] . ':' . $at[1]);
            $err->write($where . ': ' . $entry->severity->value . ' ' . $entry->code->value . ' ' . $entry->message . "\n");
        }
    }
}
