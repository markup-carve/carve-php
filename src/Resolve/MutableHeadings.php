<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use WeakMap;
use function count;
use function is_string;

/**
 * Resolution methods for the mutable tree.
 *
 * @internal
 */
trait MutableHeadings
{
    /**
     * C2-H-022 to C2-H-025: generated ids in document order, those of footnote bodies after the body in
     * note order; a heading in an unused definition takes none. C2-I-084: the first heading in that same
     * order is the target of its text, and a heading that is not written is no target.
     *
     * @return void
     */
    private function headingIds(): void
    {
        $ranges = $this->body;
        foreach ($this->notes as $note) {
            if ($note->kind === NodeType::Footnote) {
                $at = $this->pos[spl_object_id($note)];
                array_push($ranges, ...$this->noteRanges->ofNote($at, $this->end[$at]));
            }
        }
        foreach ($ranges as [$from, $to]) {
            $this->headingIdsIn($from, $to);
        }
        foreach ($ranges as [$from, $to]) {
            $this->collectHeadings($from, $to);
        }
    }

    /**
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function headingIdsIn(int $at, int $to): void
    {
        $parse = $this->o->parseIds;
        if (!$parse && $this->o->headingIds === HeadingIds::Off) {
            return;
        }
        $published = $this->published;
        $list = $this->headings;
        $count = count($list);
        for ($h = Walk::firstAtOrAfter($list, $at); $h < $count && $list[$h] < $to; $h++) {
            $node = $this->nodes[$list[$h]];
            $attrs = $node->attrs();
            if ($attrs instanceof Attrs && $attrs->id !== null) {
                continue;
            }
            if ($parse) {
                $generated = $node->f['generatedId'] ?? null;
                if (is_string($generated)) {
                    $this->ids->reserve($generated);
                }
            } else {
                $this->generateId($node, $published);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \WeakMap<\MarkupCarve\Carve\Node, string>|null $published
     *
     * @return void
     */
    private function generateId(Node $node, ?WeakMap $published): void
    {
        $slug = Slug::of(PlainText::of($node->children ?? [], quotes: $this->o->textQuotes()), $this->o->headingIds);
        $id = $this->ids->candidate($slug);
        $kept = $published[$node] ?? null;
        // carve#7174: a published id the ids applied so far do not generate is authored, so it is reserved and takes no suffix.
        if ($kept !== null && $kept !== $id) {
            $attrs = $node->attrs();
            $attrs = $attrs instanceof Attrs ? $attrs : new Attrs();
            $attrs->id = $kept;
            $node->f['attrs'] = $attrs;
            $this->ids->reserve($kept);

            return;
        }
        $node->f['generatedId'] = $this->ids->claim($slug);
    }

    /**
     * C2-H-024: a taken id gets `-2`, then `-3`, until it is free.
     *
     * @param string $id
     *
     * @return string
     */
    public function unique(string $id): string
    {
        return $this->ids->claim($id);
    }

    /**
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function collectHeadings(int $at, int $to): void
    {
        $list = $this->headings;
        $count = count($list);
        for ($h = Walk::firstAtOrAfter($list, $at); $h < $count && $list[$h] < $to; $h++) {
            $node = $this->nodes[$list[$h]];
            $id = self::idOf($node);
            if ($id !== null) {
                $this->referenceTargets->heading(PlainText::of($node->children ?? [], quotes: $this->o->textQuotes()), $id);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string|null The authored id, else the generated id of a heading.
     */
    public static function idOf(Node $node): ?string
    {
        $attrs = $node->attrs();
        if ($attrs instanceof Attrs && $attrs->id !== null) {
            return $attrs->id;
        }
        $gen = $node->f['generatedId'] ?? null;

        return is_string($gen) ? $gen : null;
    }
}
