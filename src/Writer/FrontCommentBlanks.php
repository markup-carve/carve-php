<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;

/**
 * C2-W-117: the blanks at the end of a comment in front of the rows of a table. Such a comment leaves the table, which
 * is reported for it alone, so the comparison of the table does not reach the value.
 *
 * @internal
 */
final readonly class FrontCommentBlanks
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * `$written`, the write of `$tree`, with the reports that it lacks.
     */
    public function with(Document $tree, WriteResult $written): WriteResult
    {
        $reported = [];
        $entries = $written->diagnostics;
        foreach ($entries as $entry) {
            $reported[(string)$entry->path] = $entry->code->value === 'structure-unspellable';
        }
        $loss = new LossEntry();
        foreach (array_keys($reported, true, true) as $path) {
            $table = $this->read->at($tree, (string)$path);
            foreach ($table instanceof Table ? (new FrontComments($this->read, $table, (string)$path))->front : [] as $at => $comment) {
                $value = rtrim($comment->value, " \t");
                if (
                    $value !== $comment->value && !isset($reported[$at]) && !isset($reported[$at . '/value'])
                    && str_contains($written->source, rtrim('%% ' . $value, " \t") . "\n")
                ) {
                    $entries[] = $loss->field($comment, $at, 'value');
                }
            }
        }

        return $entries === $written->diagnostics ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, $entries));
    }
}
