<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use function strlen;

/**
 * Reads CSV or TSV fence content into fields before readonly table rows close.
 *
 * @internal
 */
final class TypedDelimitedRecords
{
    private int $offset = 0;

    private int $recordStart = 0;

    private int $length;

    private bool $trailingEmptyLine = false;

    public ?int $malformedAt = null;

    public function __construct(private string $body, private string $separator)
    {
        $this->length = strlen($body);
    }

    /**
     * @return list<list<string>>
     */
    public function rows(): array
    {
        $rows = [];
        $fields = [];
        $field = '';
        while ($this->offset < $this->length) {
            $char = $this->body[$this->offset];
            if ($char === '"' && $field === '') {
                $this->quoted($field);

                continue;
            }
            if ($char !== $this->separator && $char !== "\n") {
                $field .= $char;
                $this->offset++;

                continue;
            }
            $fields[] = $field;
            $field = '';
            $this->offset++;
            if ($char === "\n") {
                $this->trailingEmptyLine = $this->offset - 1 === $this->recordStart;
                $this->recordStart = $this->offset;
                $rows[] = $fields;
                $fields = [];
            }
        }
        if ($this->recordStart < $this->length) {
            $fields[] = $field;
            $rows[] = $fields;
            $this->trailingEmptyLine = false;
        }
        if ($this->trailingEmptyLine && str_ends_with($this->body, "\n")) {
            array_pop($rows);
        }

        return $rows;
    }

    private function quoted(string &$field): void
    {
        $quote = $this->offset;
        $this->offset++;
        while ($this->offset < $this->length) {
            $end = strpos($this->body, '"', $this->offset);
            if ($end === false) {
                $rest = substr($this->body, $this->offset);
                $field .= str_ends_with($rest, "\n") ? substr($rest, 0, -1) : $rest;
                $this->malformedAt ??= $quote;
                $this->offset = $this->length;

                return;
            }
            $field .= substr($this->body, $this->offset, $end - $this->offset);
            $this->offset = $end + 1;
            if ($this->offset < $this->length && $this->body[$this->offset] === '"') {
                $field .= '"';
                $this->offset++;

                continue;
            }

            return;
        }
        $this->malformedAt ??= $quote;
    }
}
