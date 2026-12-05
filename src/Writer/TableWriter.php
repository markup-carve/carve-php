<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Tables as Carve source (C2-W-061 to C2-W-068, C2-W-118, C2-W-135, C2-W-136): a pipe table, or a delimited table where
 * the sidecar records that form or the table has no rows.
 *
 * @internal
 */
final class TableWriter
{
    use TableWriterRules1;
    use TableWriterRules2;
    use TableWriterRules3;
    use TableWriterRules4;

    /**
     * @var array<string, string>
     */
    private const ALIGN_MARKS = ['left' => '<', 'right' => '>', 'center' => '~'];

    /**
     * @var array<string, string>
     */
    private const VALIGN_MARKS = ['top' => '^', 'middle' => '~', 'bottom' => 'v'];

    /**
     * @var array<string>
     */
    private const GROUPS = ['table_head', 'table_body', 'table_foot'];

    /**
     * C2-W-145: the marks of the span counts of the table being written, or null where it needs none.
     */
    private ?SpanMarks $spans = null;

    /**
     * The paths of the mark cells of the group being written that join nothing (C2-B-173).
     *
     * @var array<string, true>
     */
    private array $blocked = [];

    /**
     * The cells of the row being written whose backtick runs take the backslash of their kind (C2-B-169), by index.
     *
     * @var array<int, true>
     */
    private array $tickedCells = [];

    /**
     * Whether `attrs` of the table being written keeps a body key the writer makes none beside (C2-W-136).
     */
    private bool $keepsBodyKey = false;

    /**
     * Whether the cell being written is one of `$tickedCells`.
     */
    private bool $tickedRow = false;

    /**
     * Whether the row being written escapes the backticks of its quoted titles.
     */
    private bool $tickedTitles = false;

    /**
     * @var int
     */
    private const PERCENT_CACHE = 256;

    /**
     * @var array<string>
     */
    private const BODY_KEYS = ['body-rows', 'body-header-rows', 'body-header-cols'];

    /**
     * Width entries already written, by the bytes of the width.
     *
     * @var array<string, string>
     */
    private array $percents = [];
}
