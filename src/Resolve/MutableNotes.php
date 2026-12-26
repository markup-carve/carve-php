<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use function count;
use function is_string;

/**
 * Resolution methods for the mutable tree.
 *
 * @internal
 */
trait MutableNotes
{
    /**
     * C2-H-087: references of the body first, in document order, then those inside the notes, note by
     * note in number order. An unused definition is never visited.
     *
     * @return void
     */
    private function numberFootnotes(): void
    {
        $definitions = [];
        foreach ($this->nodes as $i => $node) {
            if ($node->kind === NodeType::Footnote) {
                $definitions[] = [$i, $this->end[$i]];
            }
        }
        $definitionMarks = [];
        $definitionIndex = 0;
        foreach ($this->noteMarks as $mark) {
            while (isset($definitions[$definitionIndex]) && $definitions[$definitionIndex][1] <= $mark) {
                $definitionIndex++;
            }
            if (isset($definitions[$definitionIndex]) && $mark >= $definitions[$definitionIndex][0]) {
                $definitionMarks[$mark] = true;
            }
        }
        foreach ($this->body as [$from, $to]) {
            $this->noteRefs($from, $to, $definitionMarks);
        }
        // The queue grows while it is read: a note can reference a later note.
        $i = 0;
        while (isset($this->notes[$i])) {
            $at = $this->pos[spl_object_id($this->notes[$i])] ?? null;
            if ($at !== null) {
                foreach ($this->noteRanges->ofNote($at, $this->end[$at]) as [$from, $to]) {
                    $this->noteRefs($from, $to);
                }
            }
            $i++;
        }
    }

    /**
     * The references in a range; an inline footnote's content waits for its turn as a note.
     *
     * @param int $from
     * @param int $to
     * @param array<int, true> $definitionMarks Marks inside definitions excluded from the body pass.
     *
     * @return void
     */
    private function noteRefs(int $from, int $to, array $definitionMarks = []): void
    {
        $marks = $this->noteMarks;
        $count = count($marks);
        for ($m = Walk::firstAtOrAfter($marks, $from); $m < $count; $m++) {
            $i = $marks[$m];
            if ($i >= $to) {
                break;
            }
            if ($i < $from) {
                continue;
            }
            if (isset($definitionMarks[$i])) {
                continue;
            }
            $node = $this->nodes[$i];
            if ($node->kind === NodeType::InlineFootnote) {
                $this->notes[] = $node;
                $node->f['number'] = $this->footnoteNumbers->inline();
                $from = $this->end[$i];

                continue;
            }
            $key = $node->f['key'] ?? null;
            $definition = is_string($key) ? $this->definition($node, $key, 'footnote') : null;
            if ($definition !== null) {
                $node->noteDefinition = $definition;
                [$number, $first] = $this->footnoteNumbers->definition(spl_object_id($definition));
                if ($first) {
                    $this->notes[] = $definition;
                }
                $node->f['number'] = $number;
            }
        }
    }
}
