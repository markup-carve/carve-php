<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait TableWriterRules1
{
    public function __construct(private State $w, private Inline $inline)
    {
    }

    /**
     * The attribute line of a table: its attributes and the keys its fields need (C2-W-066, C2-W-136).
     *
     * @param array<mixed> $node
     * @param string $path
     * @param bool $delimited
     *
     * @return string
     */
    public function attributeLine(array $node, string $path, bool $delimited = false): string
    {
        $keys = $this->fieldKeys($node, $path, $delimited);
        $own = [];
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        foreach (is_array($attrs['keyValues'] ?? null) ? $attrs['keyValues'] : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null)) {
                $own[$pair[0]] = true;
            }
        }
        $skip = [];
        // C2-W-136: a tree with no spelling beside a kept body key is written from the table fields.
        if (self::bodyKeysUnspellable($node)) {
            foreach (self::BODY_KEYS as $key) {
                if (isset($own[$key])) {
                    $skip[] = $key;
                    $this->w->lose($path, 'table', 'attrs');
                    unset($own[$key]);
                }
            }
        }
        foreach ($keys as [$key]) {
            if (isset($own[$key])) {
                $skip[] = $key;
                $this->w->lose($path, 'table', 'attrs');
            }
        }
        if ($delimited) {
            $skip[] = 'table';
        }

        return BraceBlock::of($node, [
            'preKeys' => $delimited ? [['table', '']] : [],
            'keys' => $keys,
            'keysAfterAttrs' => true,
            'skipKeys' => $skip,
        ]);
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param bool $delimited
     *
     * @return array<array{0: string, 1: string}>
     */
    private function fieldKeys(array $node, string $path, bool $delimited): array
    {
        $keys = [];
        [$aligns, $valigns, $widths] = $this->columnKeys($node, $path);
        if ($aligns !== '') {
            $keys[] = ['aligns', $aligns];
        }
        if ($valigns !== '') {
            $keys[] = ['valigns', $valigns];
        }
        if ($widths !== '') {
            $keys[] = ['widths', $widths];
        }
        $groups = self::groups($node);
        $counts = self::rowCounts($groups);
        $rest = [];
        if (in_array('table_foot', array_column($groups, 0), true)) {
            $rest[] = ['footer-rows', (string)$counts['table_foot']];
        }
        // C2-W-136: beside a body key that `attrs` keeps, the writer makes none of the three.
        $keptBody = self::keepsBodyKey($node) && !self::bodyKeysUnspellable($node);
        $bodies = $keptBody ? [] : self::bodyFacts($node);
        // C2-W-136, C2-B-187: an empty `body-rows` ends the head above a foot that leads with a row of header cells.
        if (!$keptBody && $bodies === [] && self::headEndsAboveFoot($groups)) {
            $rest[] = ['body-rows', ''];
        }
        $partitioned = $bodies !== [] && (
            count($bodies) > 1 || $bodies[0]['dataRows'] === 0 || $bodies[0]['headerRows'] > 0
            || $bodies[0]['rowHeadColumns'] !== null
        );
        $bodyHeaders = false;
        if ($partitioned) {
            $rest[] = ['body-rows', implode(',', array_column($bodies, 'dataRows'))];
            if (array_filter($bodies, static fn (array $body): bool => $body['headerRows'] > 0) !== []) {
                $rest[] = ['body-header-rows', implode(',', array_column($bodies, 'headerRows'))];
                $bodyHeaders = true;
            }
            if (array_filter($bodies, static fn (array $body): bool => $body['rowHeadColumns'] !== null) !== []) {
                $columns = array_map(
                    static fn (array $body): string => $body['rowHeadColumns'] === null ? '' : (string)$body['rowHeadColumns'],
                    $bodies,
                );
                $rest[] = ['body-header-cols', implode(',', $columns)];
            }
        }
        $head = $counts['table_head'];
        if ($delimited) {
            $fact = $this->w->fact($path, 'headerRows');
            if ($head !== min(1, array_sum($counts)) || ($fact === $head)) {
                $keys[] = ['header-rows', (string)$head];
            }
        } else {
            // C2-W-066: the count is written wherever the written marks and keys give another head (C2-B-178, C2-B-187).
            $foot = self::writesNoBody($node, $keptBody, $rest) ? $counts['table_foot'] : 0;
            if (self::markedHead($groups, $bodyHeaders, $foot) !== $head) {
                $keys[] = ['header-rows', (string)$head];
            }
        }

        return [...$keys, ...$rest];
    }

    /**
     * C2-B-178, C2-B-187: the head that the written rows give without `header-rows`, where `$bodyHeaders` drops the
     * header marks of each body's leading header rows and `$foot` is the foot an empty `body-rows` ends the head above.
     *
     * @param array<array{0: string, 1: array<array<string, mixed>>}> $groups
     * @param bool $bodyHeaders
     * @param int $foot
     *
     * @return int
     */
    private static function markedHead(array $groups, bool $bodyHeaders, int $foot): int
    {
        $head = 0;
        $total = 0;
        $open = true;
        foreach ($groups as [$type, $rows]) {
            $stripped = $bodyHeaders && $type === 'table_body' ? self::leadingHeaderRows($rows) : 0;
            foreach ($rows as $index => $row) {
                $total++;
                // A mark in the head is written with a header mark (C2-W-063), so a row of marks reads as a header row.
                if ($open && $index >= $stripped && self::leadingHeaderRows([$row], $type === 'table_head') === 1) {
                    $head++;
                } else {
                    $open = false;
                }
            }
        }
        if ($foot > 0 && $foot <= $total) {
            $head = min($head, $total - $foot);
        }

        return $head;
    }

    /**
     * C2-B-187, C2-B-230: the written keys hold an empty `body-rows` that takes effect, so it ends the head above the
     * foot. Made keys stand where `attrs` keeps no body key (C2-W-136).
     *
     * @param array<mixed> $node
     * @param bool $kept The body keys of `attrs` are written.
     * @param array<array{0: string, 1: string}> $made
     *
     * @return bool
     */
    private static function writesNoBody(array $node, bool $kept, array $made): bool
    {
        $written = [];
        foreach (self::BODY_KEYS as $key) {
            $written[$key] = $kept ? self::keptKey($node, $key) : null;
        }
        foreach ($made as [$key, $value]) {
            if (array_key_exists($key, $written)) {
                $written[$key] = $value;
            }
        }

        return $written['body-rows'] !== null && trim($written['body-rows'], " \t") === ''
            && ($written['body-header-rows'] === null || trim($written['body-header-rows'], " \t") === '')
            && $written['body-header-cols'] === null;
    }

    /**
     * @param array<mixed> $node
     *
     * @return bool
     */
    private static function keepsBodyKey(array $node): bool
    {
        foreach (self::BODY_KEYS as $key) {
            if (self::keptKey($node, $key) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-136: beside a kept body key, more than one body, an empty body or a `rowHeadColumns` has no spelling.
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private static function bodyKeysUnspellable(array $node): bool
    {
        if (!self::keepsBodyKey($node)) {
            return false;
        }
        $bodies = self::bodyFacts($node);
        if (count($bodies) > 1) {
            return true;
        }

        return $bodies !== [] && ($bodies[0]['dataRows'] + $bodies[0]['headerRows'] === 0 || $bodies[0]['rowHeadColumns'] !== null);
    }

    /**
     * The value of a table key that `attrs` keeps (C2-B-227), or null.
     *
     * @param array<mixed> $node
     * @param string $key
     *
     * @return string|null
     */
    private static function keptKey(array $node, string $key): ?string
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        foreach (is_array($attrs['keyValues'] ?? null) ? $attrs['keyValues'] : [] as $pair) {
            if (is_array($pair) && ($pair[0] ?? null) === $key) {
                return is_string($pair[1] ?? null) ? $pair[1] : '';
            }
        }

        return null;
    }

    /**
     * @param array<array{0: string, 1: array<array<string, mixed>>}> $groups
     *
     * @return bool
     */
    private static function headEndsAboveFoot(array $groups): bool
    {
        $headIsMarked = true;
        foreach ($groups as [$type, $rows]) {
            if ($type === 'table_head' && self::leadingHeaderRows($rows, true) !== count($rows)) {
                $headIsMarked = false;
            }
            if ($type === 'table_foot') {
                return $headIsMarked && $rows !== [] && self::leadingHeaderRows([$rows[0]]) === 1;
            }
        }

        return false;
    }

    /**
     * C2-W-136: record the data rows and leading header rows of each body.
     *
     * @param array<mixed> $node
     *
     * @return array<array{dataRows: int, headerRows: int, rowHeadColumns: int|null}>
     */
    private static function bodyFacts(array $node): array
    {
        $bodies = array_values(array_filter(
            is_array($node['children'] ?? null) ? $node['children'] : [],
            static fn (mixed $group): bool => is_array($group) && ($group['type'] ?? null) === NodeType::TableBody,
        ));
        $facts = [];
        foreach ($bodies as $body) {
            $rows = array_values(array_filter(
                is_array($body['children'] ?? null) ? $body['children'] : [],
                static fn (mixed $row): bool => is_array($row) && ($row['type'] ?? null) === NodeType::TableRow,
            ));
            $headers = self::leadingHeaderRows($rows);
            $facts[] = [
                'dataRows' => count($rows) - $headers,
                'headerRows' => $headers,
                'rowHeadColumns' => is_int($body['rowHeadColumns'] ?? null) ? $body['rowHeadColumns'] : null,
            ];
        }

        return $facts;
    }

    /**
     * @param array<mixed> $rows
     * @param bool $marksAreHeaders A row of span marks alone counts as a header row.
     */
    private static function leadingHeaderRows(array $rows, bool $marksAreHeaders = false): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['type'] ?? null) !== NodeType::TableRow) {
                continue;
            }
            $cells = array_values(array_filter(
                is_array($row['children'] ?? null) ? $row['children'] : [],
                static fn (mixed $cell): bool => is_array($cell) && ($cell['type'] ?? null) === NodeType::TableCell,
            ));
            // C2-W-136: a span mark has no header mark of its own, so it neither makes nor breaks a header row.
            $isHeader = static fn (array $cell): bool => ($cell['header'] ?? false) === true;
            $headerOrMark = static fn (array $cell): bool => $isHeader($cell) || isset($cell['span']);
            if (
                (!$marksAreHeaders && array_filter($cells, $isHeader) === [])
                || count(array_filter($cells, $headerOrMark)) !== count($cells)
            ) {
                break;
            }
            $count++;
        }

        return $count;
    }

    /**
     * C2-B-211, C2-B-212: alignment and width lists from the column fields, up to the last column that sets one.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function columnKeys(array $node, string $path): array
    {
        $aligns = [];
        $valigns = [];
        $widths = [];
        foreach (is_array($node['columns'] ?? null) ? $node['columns'] : [] as $index => $column) {
            $aligns[] = is_array($column) && is_string($column['align'] ?? null) ? $column['align'] : '';
            $valign = is_array($column) && is_string($column['valign'] ?? null) ? $column['valign'] : '';
            if ($valign === 'baseline') {
                $this->w->lose($path . '/columns/' . $index, 'table_column', 'valign');
                $valign = '';
            }
            $valigns[] = $valign;
            $width = is_array($column) ? ($column['width'] ?? null) : null;
            $widths[] = is_int($width) || is_float($width) ? $this->percent((float)$width) : '';
            // C2-W-117: a width that no decimal percentage reads back as keeps its nearest entry and is reported.
            if ((is_int($width) || is_float($width)) && (float)end($widths) / 100 !== (float)$width) {
                $this->w->lose($path, 'table', 'columns');
            }
        }

        return [$this->listKey($aligns, $path), $this->listKey($valigns, $path), $this->listKey($widths, $path)];
    }

    /**
     * C2-W-117, C2-B-212: the shortest plain decimal percentage that reads back as the width, as carve-js writes it.
     *
     * @param float $width
     *
     * @return string
     */
    private function percent(float $width): string
    {
        $key = pack('E', $width);
        if (isset($this->percents[$key])) {
            return $this->percents[$key];
        }
        $percent = $width * 100;
        $text = null;
        for ($digits = 1; $digits < 17 && $text === null; $digits++) {
            $candidate = self::plainDecimal((float)sprintf('%.' . ($digits - 1) . 'e', $percent));
            if ((float)$candidate / 100 === $width) {
                $text = $candidate;
            }
        }
        if (count($this->percents) >= self::PERCENT_CACHE) {
            $this->percents = [];
        }

        return $this->percents[$key] = $text ?? self::plainDecimal($percent);
    }

    /**
     * The shortest digits that read back as `$value`, in plain decimal notation (JavaScript `String(number)` with its
     * exponent expanded).
     *
     * @param float $value
     *
     * @return string
     */
    private static function plainDecimal(float $value): string
    {
        if ($value === 0.0) {
            return '0';
        }
        // `serialize_precision` -1 gives the shortest digits that read back; another setting takes the search.
        $text = ini_get('serialize_precision') === '-1' ? var_export($value, true) : self::shortestDigits($value);
        $exponentAt = strcspn($text, 'eE');
        $mantissa = substr($text, 0, $exponentAt);
        $sign = $mantissa[0] === '-' ? '-' : '';
        $mantissa = ltrim($mantissa, '-');
        $point = strpos($mantissa, '.');
        $whole = $point === false ? $mantissa : substr($mantissa, 0, $point);
        $digits = $whole . ($point === false ? '' : substr($mantissa, $point + 1));
        $shifted = strlen($whole) + (int)substr($text, $exponentAt + 1);
        $trimmed = ltrim($digits, '0');
        $shifted -= strlen($digits) - strlen($trimmed);
        $digits = rtrim($trimmed, '0');
        if ($shifted <= 0) {
            return $sign . '0.' . str_repeat('0', -$shifted) . $digits;
        }
        if ($shifted >= strlen($digits)) {
            return $sign . $digits . str_repeat('0', $shifted - strlen($digits));
        }

        return $sign . substr($digits, 0, $shifted) . '.' . substr($digits, $shifted);
    }

    private static function shortestDigits(float $value): string
    {
        for ($precision = 1; $precision < 17; $precision++) {
            $text = sprintf('%.' . ($precision - 1) . 'e', $value);
            if ((float)$text === $value) {
                return $text;
            }
        }

        return sprintf('%.16e', $value);
    }

    /**
     * @param array<string> $entries
     * @param string $path
     *
     * @return string
     */
    private function listKey(array $entries, string $path): string
    {
        while ($entries !== [] && end($entries) === '') {
            array_pop($entries);
        }
        if (in_array('', $entries, true)) {
            // C2-B-211: an empty entry makes the whole value invalid.
            $this->w->lose($path, 'table', 'columns');

            return '';
        }

        return implode(',', $entries);
    }

    /**
     * Every row group in source order; a table may hold several bodies (C2-W-136).
     *
     * @param array<mixed> $node
     *
     * @return array<array{0: string, 1: array<array<string, mixed>>}>
     */
    private static function groups(array $node): array
    {
        $groups = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $group) {
            if (
                !is_array($group) || !(($group['type'] ?? null) instanceof NodeType)
                || !in_array($group['type']->value, self::GROUPS, true)
            ) {
                continue;
            }
            $rows = [];
            foreach (is_array($group['children'] ?? null) ? $group['children'] : [] as $row) {
                if (is_array($row) && ($row['type'] ?? null) === NodeType::TableRow) {
                    $rows[] = $row;
                }
            }
            $groups[] = [$group['type']->value, $rows];
        }

        return $groups;
    }

    /**
     * @param array<array{0: string, 1: array<array<string, mixed>>}> $groups
     *
     * @return array<string, int>
     */
    private static function rowCounts(array $groups): array
    {
        $counts = array_fill_keys(self::GROUPS, 0);
        foreach ($groups as [$type, $rows]) {
            $counts[$type] += count($rows);
        }

        return $counts;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param bool $prewritten
     *
     * @return void
     */
    public function write(array $node, string $path, string $prefix, bool $prewritten): void
    {
        // A table in a cell is written while the rows of the table around it are.
        $outer = $this->spans;
        $outerKeeps = $this->keepsBodyKey;
        $this->spans = SpanMarks::of($node, $path);
        try {
            $this->table($node, $path, $prefix, $prewritten);
        } finally {
            $this->spans = $outer;
            $this->keepsBodyKey = $outerKeeps;
        }
    }

    /**
     * C2-W-066: the table is written in a delimited form. `$format` is its recorded `sourceFormat`.
     *
     * @param array<mixed> $node
     * @param mixed $format
     * @param bool $spans The table needs span marks, which have no delimited form.
     *
     * @return bool
     */
    public static function writesDelimited(array $node, mixed $format, bool $spans): bool
    {
        $rows = array_sum(self::rowCounts(self::groups($node)));
        $wanted = in_array($format, ['csv', 'tsv'], true) || ($format === null && self::pipeCannotSpell($node));

        return $rows === 0 || ($wanted && !$spans && self::allowsDelimited($node));
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param bool $prewritten
     *
     * @return void
     */
    private function table(array $node, string $path, string $prefix, bool $prewritten): void
    {
        $format = $this->w->fact($path, 'sourceFormat');
        $delimited = self::writesDelimited($node, $format, $this->spans !== null);
        $this->spanCounts($node, $path);
        if ($delimited) {
            $this->delimited($node, $path, $prefix, is_string($format) && $format !== 'pipe' ? $format : 'csv', $prewritten);

            return;
        }
        $attributeLine = $this->attributeLine($node, $path);
        if (!$prewritten && $attributeLine !== '') {
            $this->w->emit($prefix, $attributeLine);
        }
        $this->keepsBodyKey = self::keepsBodyKey($node) && !self::bodyKeysUnspellable($node);
        $outerTicks = $this->w->text->enterTable();
        $lines = $this->lines($node, $path);
        $openTicks = $this->w->text->leaveTable($outerTicks);
        $written = [];
        foreach ($this->w->alignTables ? self::aligned($lines) : $lines as $line) {
            $written[] = is_array($line) ? self::joined($line) : $line;
            $this->w->emit($prefix, end($written));
        }
        // A backtick left to the rounds can still move a row to another group; the rounds report what stays lost.
        if (!$openTicks) {
            $this->loseUnreadGroup($node, $path, $attributeLine, $written);
        }
    }
}
