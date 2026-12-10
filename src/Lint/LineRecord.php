<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use stdClass;

/**
 * One source line as the data rules read it. Declared fields keep a large document's records far smaller than a
 * dynamic property table, which PHP makes for every declared field once one dynamic field is added.
 *
 * @internal
 */
final class LineRecord extends stdClass
{
    public string $attribute_scan_text = '';

    /**
     * @var list<int>
     */
    public array $unformed_bracket_pair_ends = [];

    /**
     * @var array<string>|null The ancestor types, made on first read; null until then.
     */
    public ?array $ancestors = null;

    /**
     * @var array<string>|null The ancestor paths, made on first read.
     */
    public ?array $ancestor_ids = null;

    public ?self $prev = null;

    public ?self $prev2 = null;

    public ?self $next = null;

    public ?self $next2 = null;

    /**
     * @param int $number
     * @param int $start
     * @param int $end
     * @param string $text
     * @param string $body
     * @param int $body_start
     * @param int $body_end
     * @param bool $blank
     * @param string $leaf
     * @param string $leaf_id
     * @param bool $leaf_first
     * @param int $leaf_start
     * @param self|null $leaf_head
     * @param self|null $leaf_next
     * @param self|null $table_above
     * @param self|null $table_below
     * @param string|null $table_path
     * @param string|null $row_path
     * @param bool $attached_here
     * @param bool $closes_container
     * @param string $ancestor_path
     * @param int $quote_depth
     * @param int|null $quote_marks
     * @param bool $quote_prefix
     * @param string $raw_body
     * @param bool|null $lazy
     * @param array<\stdClass> $open_colon The colon runs open on the line.
     * @param string $path
     * @param string $shape
     * @param bool $own_closer
     */
    public function __construct(
        public int $number,
        public int $start,
        public int $end,
        public string $text,
        public string $body,
        public int $body_start,
        public int $body_end,
        public bool $blank,
        public string $leaf,
        public string $leaf_id,
        public bool $leaf_first,
        public int $leaf_start,
        public ?self $leaf_head,
        public ?self $leaf_next,
        public ?self $table_above,
        public ?self $table_below,
        public ?string $table_path,
        public ?string $row_path,
        public bool $attached_here,
        public bool $closes_container,
        public string $ancestor_path,
        public int $quote_depth,
        public ?int $quote_marks,
        public bool $quote_prefix,
        public string $raw_body,
        public ?bool $lazy,
        public array $open_colon,
        public bool $own_closer,
        public string $shape,
        public string $path,
    ) {
    }
}
