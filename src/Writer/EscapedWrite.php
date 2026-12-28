<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * A write of `StrayCode` in which two characters that are no markup stand for the escaped backticks.
 *
 * @internal
 */
final readonly class EscapedWrite
{
    public WriteResult $result;

    /**
     * @param string $source The source with the stand-ins.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array{string, string} $marks The stand-ins of a backtick and of its backslash.
     */
    public function __construct(private string $source, array $diagnostics, private array $marks)
    {
        $this->result = new WriteResult(str_replace($marks, [Atom::TICK, Atom::ESCAPE], $source), $diagnostics);
    }

    /**
     * The write with the reports of the table cells that the escapes join.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read of the source.
     */
    public function withJoinedCells(Document $tree, Document $read): WriteResult
    {
        $cells = new JoinedCells(
            $tree,
            $this->result->diagnostics,
            fn (string $value): string => str_replace([...$this->marks, Atom::ESCAPE], [Atom::TICK, '', ''], $value),
        );
        $losses = $cells->losses(fn (): Document => (new ReadbackParse())->tree($this->source), $read);
        foreach ($this->result->diagnostics as $entry) {
            unset($losses[(string)$entry->path]);
        }

        return $losses === [] ? $this->result
            : new WriteResult($this->result->source, EntryOrder::sort($tree, [...$this->result->diagnostics, ...array_values($losses)]));
    }
}
