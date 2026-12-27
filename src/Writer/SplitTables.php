<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-124: a comment in front of the rows leaves its table in the source, and the read-back names the whole table for it.
 * Beside another loss in the table the comment is named; alone, the report of the table stands for it (CC-9371).
 *
 * @internal
 */
final class SplitTables
{
    /**
     * The reports taken back, by the path of the table.
     *
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $taken = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Writer\FrontComments>
     */
    private array $comments = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\TableFrames $frames
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports of the write.
     */
    public function __construct(private readonly NodeRead $read, private readonly TableFrames $frames, private readonly array $entries)
    {
    }

    /**
     * The reports without those of a table that differs in the place of its comments and in fields with a report alone.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Table> $tables The supplied tables.
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function unsplit(array $tables, array $read): array
    {
        $kept = [];
        $fields = $this->fields();
        foreach ($this->entries as $entry) {
            $path = (string)$entry->path;
            $at = $entry->code->value === 'structure-unspellable' ? $this->frames->indexOf($path) : null;
            if ($at !== null && isset($read[$at])) {
                $comments = new FrontComments($this->read, $tables[$at], $path);
                if ($comments->front !== [] && $this->isHeld($comments->table, $read[$at]->table, $fields[$path] ?? null)) {
                    $this->taken[$path] = $entry;
                    $this->comments[$path] = $comments;

                    continue;
                }
            }
            $kept[] = $entry;
        }

        return $kept;
    }

    /**
     * The fields of each table and its caption with a report of their own, by the path of the table.
     *
     * @return array<string, \MarkupCarve\Carve\Writer\ReportedFields>
     */
    private function fields(): array
    {
        $fields = [];
        foreach ($this->entries as $entry) {
            $path = $entry->code->value === 'field-unspellable' ? (string)$entry->path : '';
            for ($at = $this->above($path); $at !== ''; $at = $this->above($at)) {
                $steps = explode('/', substr($path, strlen($at) + 1));
                if ($steps[0] !== 'children' && $this->frames->indexOf($at) !== null) {
                    ($fields[$at] ??= new ReportedFields())->add($steps);
                }
            }
        }

        return $fields;
    }

    private function isHeld(Table $wanted, Table $back, ?ReportedFields $fields): bool
    {
        return $fields === null ? $this->frames->holdsTable($wanted, $back)
            : $this->frames->holdsTable($fields->removedFrom($this->read, $wanted), $fields->removedFrom($this->read, $back));
    }

    private function above(string $path): string
    {
        return substr($path, 0, (int)strrpos($path, '/'));
    }

    /**
     * `$written` with each comment that left its place, or with the report of the table where no other loss stands in it.
     */
    public function settled(Node $tree, WriteResult $written): WriteResult
    {
        if ($this->taken === []) {
            return $written;
        }
        $left = [];
        foreach ($this->comments as $comments) {
            $left += $comments->front + $comments->moved;
        }
        $entries = array_filter($written->diagnostics, static fn (Diagnostic $entry): bool => !isset($left[(string)$entry->path]));
        $whole = [];
        $lossy = [];
        foreach ($entries as $entry) {
            $path = (string)$entry->path;
            $whole[$path] = true;
            for ($at = $this->above($path); $at !== '' && !isset($lossy[$at]); $at = $this->above($at)) {
                $lossy[$at] = true;
            }
        }
        $loss = new LossEntry();
        foreach (array_diff_key($this->taken, $whole) as $path => $entry) {
            $comments = $this->comments[$path];
            if (!isset($lossy[$path]) && $comments->moved === []) {
                $entries[] = $entry;

                continue;
            }
            foreach ($comments->front + $comments->moved as $at => $comment) {
                $entries[] = $loss->node($comment, $at);
            }
        }

        return new WriteResult($written->source, EntryOrder::sort($tree, array_values($entries)));
    }
}
