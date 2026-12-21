<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Table;

/**
 * C2-W-088. Index the source once for the call, using the reader's record boundaries.
 * The reader accounts for both physical and virtual prefixes before parsing quoted fields.
 *
 * @internal
 */
final class AuthoredDelimitedRows
{
    /**
     * @var array<int, array<int, string>> Quoted row endings by table offset and record number.
     */
    private array $ends = [];

    public function __construct(public readonly string $source, CompareSession $compare, NodeRead $read)
    {
        $shape = new TableShape($read);
        $pending = [$compare->positioned($source)];
        while (($node = array_pop($pending)) !== null) {
            if ($node instanceof Table) {
                $this->index($node, $shape, $read);

                continue;
            }
            foreach ($read->childList($node) as $child) {
                $pending[] = $child;
            }
        }
    }

    private function index(Table $table, TableShape $shape, NodeRead $read): void
    {
        $pos = $table->pos;
        if ($pos === null) {
            return;
        }
        $slice = substr($this->source, $pos->startOffset, $pos->endOffset - $pos->startOffset);
        if (!str_contains($slice, "\r\"") || !preg_match('/^[ \t>]*+`{3,}[^\n]*\n/m', $slice, $open, PREG_OFFSET_CAPTURE)) {
            return;
        }
        $body = substr($slice, $open[0][1] + strlen($open[0][0]));
        $lines = explode("\n", str_replace("\r\n", "\n", $body));
        $line = 0;
        $record = 0;
        foreach ($shape->groups($table) as [, $rows]) {
            foreach ($rows as $row) {
                $last = '';
                foreach ($read->childList($row) as $cell) {
                    $last = $shape->plainCell($cell) ?? '';
                    $line += substr_count($last, "\n");
                }
                if (isset($lines[$line]) && str_ends_with($lines[$line], "\r\"")) {
                    $this->ends[$pos->startOffset][$record] = $last;
                }
                $line++;
                $record++;
            }
        }
    }

    /**
     * @return array<int, string>
     */
    public function endings(int $offset): array
    {
        return $this->ends[$offset] ?? [];
    }
}
