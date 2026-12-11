<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use function count;
use function is_int;
use function strlen;

/**
 * A cohesive part of the table builder.
 *
 * @internal
 */
trait TableBuilderBodies
{
    /**
     * @return array<array{rows: int, headers: int, columns: int|null}>|null
     */
    private static function bodyPlan(?Attrs $attrs, int $available): ?array
    {
        $value = $attrs?->exact('body-rows');
        if ($value === null) {
            return null;
        }
        $rows = self::bodyEntries($value, false);
        $headersValue = $attrs->exact('body-header-rows');
        $columnsValue = $attrs->exact('body-header-cols');
        $headers = $headersValue === null ? array_fill(0, count($rows ?? []), 0) : self::bodyEntries($headersValue, false);
        $columns = $columnsValue === null ? array_fill(0, count($rows ?? []), null) : self::bodyEntries($columnsValue, true);
        if (
            $rows === null || $headers === null || $columns === null
            || count($rows) !== count($headers) || count($rows) !== count($columns)
        ) {
            return null;
        }
        $plan = [];
        $used = 0;
        foreach ($rows as $i => $n) {
            $header = $headers[$i];
            if (!is_int($n) || !is_int($header) || $n > $available - $used || $header > $available - $used - $n) {
                return null;
            }
            $used += $n + $header;
            $plan[] = ['rows' => $n, 'headers' => $header, 'columns' => $columns[$i]];
        }

        return $used === $available ? $plan : null;
    }

    /**
     * @return array<int|null>|null
     */
    private static function bodyEntries(string $value, bool $emptyAllowed): ?array
    {
        if (trim($value, " \t") === '' && !$emptyAllowed) {
            return [];
        }
        if ($value === '') {
            return [null];
        }
        $out = [];
        foreach (explode(',', $value) as $raw) {
            $entry = trim($raw, " \t");
            if ($entry === '' && $emptyAllowed) {
                $out[] = null;
            } elseif ($entry !== '' && ctype_digit($entry)) {
                $out[] = (int)$entry;
            } else {
                return null;
            }
        }

        return $out;
    }

    /**
     * @param array<array{rows: int, headers: int, columns: int|null}>|null $plan
     * @param int $head
     *
     * @return array<int, true>
     */
    private static function bodyStarts(?array $plan, int $head): array
    {
        $out = [];
        if ($plan === null) {
            return $out;
        }
        $at = $head;
        foreach ($plan as $i => $body) {
            if ($i > 0) {
                $out[$at] = true;
            }
            $at += $body['rows'] + $body['headers'];
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $groups
     * @param array<array{rows: int, headers: int, columns: int|null}>|null $plan
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function partitionBodies(array $groups, ?array $plan): array
    {
        if ($plan === null) {
            return $groups;
        }
        $out = [];
        $split = false;
        foreach ($groups as $group) {
            if ($group->kind === NodeType::TableBody) {
                array_push($out, ...self::splitBodyGroup($group, $plan));
                $split = true;
            } else {
                if (!$split && $group->kind === NodeType::TableFoot) {
                    foreach ($plan as $body) {
                        $out[] = self::emptyBody($body);
                    }
                    $split = true;
                }
                $out[] = $group;
            }
        }
        if (!$split) {
            foreach ($plan as $body) {
                $out[] = self::emptyBody($body);
            }
        }

        return $out;
    }

    /**
     * @param array{rows: int, headers: int, columns: int|null} $entry
     */
    private static function emptyBody(array $entry): Node
    {
        $body = Node::of(NodeType::TableBody, []);
        if ($entry['columns'] !== null) {
            $body->f['rowHeadColumns'] = $entry['columns'];
        }

        return $body;
    }

    /**
     * @param \MarkupCarve\Carve\Node $group
     * @param array<array{rows: int, headers: int, columns: int|null}> $plan
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function splitBodyGroup(Node $group, array $plan): array
    {
        $bodies = array_map(self::emptyBody(...), $plan);
        $index = 0;
        $inBody = 0;
        $last = count($plan) - 1;
        foreach ($group->children ?? [] as $child) {
            if ($child->kind === NodeType::TableRow) {
                while ($index < $last && $inBody >= $plan[$index]['rows'] + $plan[$index]['headers']) {
                    $index++;
                    $inBody = 0;
                }
                if ($inBody < $plan[$index]['headers']) {
                    foreach ($child->children ?? [] as $cell) {
                        // C2-A-092: a span mark keeps `header` false.
                        if (!isset($cell->f['span'])) {
                            $cell->f['header'] = true;
                        }
                    }
                }
                $inBody++;
            }
            $body = $bodies[$index];
            $body->children[] = $child;
            // C2-A-154: a continued row has no position, and its group still spans it, as groups() does.
            $start = $child->start >= 0 ? $child->start : $child->layout['startOffset'] ?? -1;
            $end = $child->start >= 0 ? $child->end : $child->layout['endOffset'] ?? -1;
            if (is_int($start) && $start >= 0 && is_int($end)) {
                $body->start = $body->start < 0 ? $start : min($body->start, $start);
                $body->end = max($body->end, $end);
            }
        }

        return $bodies;
    }

    /**
     * Distributes rows and comments over head, body and foot (C2-A-086, C2-B-187).
     *
     * @param array<\MarkupCarve\Carve\Block\TableItem> $items
     * @param array<\MarkupCarve\Carve\Node> $rowNodes
     * @param int $head
     * @param int|null $foot
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function groups(array $items, array $rowNodes, int $head, ?int $foot): array
    {
        $total = count($rowNodes);
        $footStart = $foot === null || $foot <= 0 ? $total : max($head, $total - $foot);
        $groups = [];
        $trailing = [];
        $current = null;
        $lastRow = null;
        $kind = null;
        $r = 0;
        foreach ($items as $item) {
            if (!$item->isRow) {
                $comment = Node::span(NodeType::Comment, $item->start, $item->end);
                $comment->f['form'] = 'line';
                $comment->f['value'] = NodeFactory::v($item->value);
                // C2-A-086: a comment before a continuation stays in the row's group.
                $beforeContinuation = $lastRow !== null && $lastRow->continuationEnd > $lastRow->end
                    && $item->start < $lastRow->continuationEnd;
                if (($r >= $total && !$beforeContinuation) || $current === null) {
                    $trailing[] = $comment;

                    continue;
                }
                $current->children[] = $comment;
                $current->end = max($current->end, $item->end);

                continue;
            }
            $want = $r < $head ? NodeType::TableHead : ($r >= $footStart ? NodeType::TableFoot : NodeType::TableBody);
            if ($want !== $kind) {
                $current = Node::of($want, []);
                $groups[] = $current;
                $kind = $want;
            }
            $current->children[] = $rowNodes[$r];
            $lastRow = $item;
            if ($item->start >= 0) {
                if ($current->start < 0) {
                    $current->start = $item->start;
                }
                $current->end = max($item->end, $item->continuationEnd);
            }
            $r++;
        }

        return array_merge($groups, $trailing);
    }

    /**
     * Makes the table of a delimited fence (C2-B-180, C2-B-181, C2-B-209, C2-B-221).
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param string $body
     * @param string $sep
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function delimited(Frame $f, string $body, string $sep): Node
    {
        $malformed = false;
        $malformedAt = -1;
        $records = self::records($body, $sep, $malformed, $malformedAt);
        if ($malformed) {
            // C2-B-181
            $f->findings[] = ['delimited-table-malformed', self::bodySourceOffset($f, $malformedAt)];
        }
        $attrs = $f->attrs;
        $declared = self::count($attrs, 'header-rows');
        $total = count($records);
        $head = min($declared ?? 1, $total);
        $width = 0;
        $rowNodes = [];
        $items = [];
        foreach ($records as $r => $fields) {
            $width = max($width, count($fields));
            $row = Node::of(NodeType::TableRow, []);
            foreach ($fields as $value) {
                $cell = Node::of(NodeType::TableCell, []);
                $cell->f['header'] = $r < $head;
                $para = Node::of(NodeType::CellParagraph, []);
                if ($value !== '') {
                    $text = Node::of(NodeType::Text);
                    $text->f['value'] = $value;
                    $para->children[] = $text;
                }
                $cell->children[] = $para;
                $row->children[] = $cell;
            }
            $rowNodes[] = $row;
            $items[] = new TableItem(true, -1, -1);
        }
        $table = Node::span(NodeType::Table, $f->start, $f->end);
        // C2-L-023, C2-L-057
        $table->layout['sourceFormat'] = $sep === ',' ? 'csv' : 'tsv';
        if ($declared !== null) {
            $table->layout['headerRows'] = $head;
        }
        $table->f['columns'] = self::columns($width, $attrs);
        $foot = self::count($attrs, 'footer-rows');
        $bodyCount = $total - ($foot === null ? $total : max($head, $total - $foot));
        $plan = self::bodyPlan($attrs, $total - $head - $bodyCount);
        $table->children = self::partitionBodies(self::groups($items, $rowNodes, $head, $foot), $plan);
        foreach ($table->children as $group) {
            $group->start = -1;
            $group->end = -1;
        }
        if ($attrs !== null) {
            $attrs->removeExact('table');
            self::consumeKeys($attrs, $plan);
            $attrs->applyTo($table);
        }

        return $table;
    }

    private static function bodySourceOffset(Frame $frame, int $offset): int
    {
        for ($i = 0, $n = count($frame->spans); $i + 1 < $n; $i += 2) {
            $length = $frame->spans[$i + 1] - $frame->spans[$i];
            if ($offset <= $length) {
                return $frame->spans[$i] + $offset;
            }
            $offset -= $length + 1;
        }

        return $frame->start;
    }

    /**
     * Splits a delimited body into records of fields; a double quote quotes a field, `""` is a quote.
     *
     * @param string $body
     * @param string $sep
     * @param bool $malformed Set when a quote is not closed (C2-B-181).
     * @param int $malformedAt Offset of the unclosed quote in the body.
     *
     * @return array<array<string>>
     */
    private static function records(string $body, string $sep, bool &$malformed, int &$malformedAt): array
    {
        $records = [];
        $fields = [];
        $field = '';
        $n = strlen($body);
        $k = 0;
        $recordStart = 0;
        $emptyLine = false;
        $stop = $sep . "\n\"";
        while ($k < $n) {
            $m = strcspn($body, $stop, $k);
            $field .= substr($body, $k, $m);
            $k += $m;
            if ($k >= $n) {
                break;
            }
            $ch = $body[$k];
            if ($ch === '"' && $field !== '') {
                $field .= '"';
                $k++;

                continue;
            }
            if ($ch === '"') {
                $quote = $k;
                $k = self::quotedField($body, $k + 1, $field, $malformed);
                if ($malformed && $malformedAt < 0) {
                    $malformedAt = $quote;
                }

                continue;
            }
            $fields[] = $field;
            $field = '';
            $k++;
            if ($ch === "\n") {
                $emptyLine = $k - 1 === $recordStart;
                $recordStart = $k;
                $records[] = $fields;
                $fields = [];
            }
        }
        if ($field !== '' || $fields !== []) {
            $fields[] = $field;
            $records[] = $fields;
            $emptyLine = false;
        }
        // C2-B-226: only an empty line at the end is dropped, not a quoted empty cell (C2-W-066).
        if ($emptyLine && str_ends_with($body, "\n")) {
            array_pop($records);
        }

        return $records;
    }

    /**
     * C2-B-181: an unclosed quote runs to the end of the body, without its final line ending.
     *
     * @param string $body
     * @param int $k
     * @param string $field
     * @param bool $malformed
     *
     * @return int
     */
    private static function quotedField(string $body, int $k, string &$field, bool &$malformed): int
    {
        $n = strlen($body);
        while ($k < $n) {
            $q = strpos($body, '"', $k);
            if ($q === false) {
                $malformed = true;
                $rest = substr($body, $k);
                $field .= str_ends_with($rest, "\n") ? substr($rest, 0, -1) : $rest;

                return $n;
            }
            $field .= substr($body, $k, $q - $k);
            if ($q + 1 < $n && $body[$q + 1] === '"') {
                $field .= '"';
                $k = $q + 2;

                continue;
            }

            return $q + 1;
        }
        $malformed = true;

        return $n;
    }
}
