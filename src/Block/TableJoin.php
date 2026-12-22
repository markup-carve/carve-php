<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * Joins the continuation rows of a pipe table to their cells (C2-B-175) and reads its span marks, once per table:
 * resolution reads the joined content before the table closes.
 *
 * @internal
 */
final class TableJoin
{
    public function rows(Frame $frame): void
    {
        foreach ($frame->rows as $row) {
            if ($row->cont !== []) {
                $this->of($frame);

                return;
            }
        }
    }

    public function of(Frame $frame): TypedTableSpans
    {
        if ($frame->tableSpans !== null) {
            return $frame->tableSpans;
        }
        $rows = [];
        foreach ($frame->rows as $item) {
            if ($item->isRow) {
                $rows[] = $item;
            }
        }
        $headCount = TableBuilder::count($frame->attrs, 'header-rows');
        $footCount = TableBuilder::count($frame->attrs, 'footer-rows');
        $spans = new TypedTableSpans();
        $emptyBody = $footCount !== null
            && (new TypedTableBodyPlan($frame->attrs, 0))->sections() === [];
        $spans->configure($rows, $headCount, $footCount, $emptyBody);
        $bodyPlan = new TypedTableBodyPlan($frame->attrs, $spans->footStart() - $spans->headRows());
        $spans->prepare($rows, $bodyPlan->starts($spans->headRows()));

        return $frame->tableSpans = $spans;
    }
}
