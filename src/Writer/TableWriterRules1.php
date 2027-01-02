<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * @internal
 */
trait TableWriterRules1
{
    public function __construct(private State $w, private Inline $inline)
    {
        $this->shape = new TableShape($w->read);
    }

    /**
     * C2-W-066: the table is written in a delimited form. `$format` is its recorded `sourceFormat`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Layout\SourceFormat|null $format
     * @param bool $spans The table needs span marks, which have no delimited form.
     *
     * @return bool
     */
    public static function writesDelimited(Node $node, ?SourceFormat $format, bool $spans): bool
    {
        return (new TableShape(new NodeRead()))->writesDelimited($node, $format, $spans);
    }

    /**
     * The attribute line of a table: its attributes and the keys its fields need (C2-W-066, C2-W-136).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param bool $delimited
     *
     * @return string
     */
    public function attributeLine(Node $node, string $path, bool $delimited = false): string
    {
        $keys = $this->fieldKeys($node, $path, $delimited);
        $own = [];
        foreach ($this->w->read->keyValues($node) as [$key]) {
            $own[$key] = true;
        }
        $skip = [];
        // C2-W-136: a tree with no spelling beside a kept body key is written from the table fields.
        if ($this->shape->bodyKeysUnspellable($node)) {
            foreach (TableShape::BODY_KEYS as $key) {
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param bool $delimited
     *
     * @return array<array{0: string, 1: string}>
     */
    private function fieldKeys(Node $node, string $path, bool $delimited): array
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
        $groups = $this->shape->groups($node);
        $counts = $this->shape->rowCounts($groups);
        $rest = [];
        $hasFoot = in_array(NodeType::TableFoot, array_column($groups, 0), true);
        // An empty foot has no spelling (C2-W-117), but its count keeps a `footer-rows` of `attrs` from taking body rows.
        if ($counts[NodeType::TableFoot->value] > 0 || ($hasFoot && $this->shape->keptKey($node, 'footer-rows') !== null)) {
            $rest[] = ['footer-rows', (string)$counts[NodeType::TableFoot->value]];
        }
        // C2-W-136: beside a body key that `attrs` keeps, the writer makes none of the three.
        $keptBody = $this->shape->keepsBodyKey($node) && !$this->shape->bodyKeysUnspellable($node);
        $bodies = $keptBody ? [] : $this->shape->bodyFacts($node);
        // C2-W-136, C2-B-187: an empty `body-rows` ends the head above a foot that leads with a row of header cells.
        if (!$keptBody && $bodies === [] && $this->shape->headEndsAboveFoot($groups)) {
            $rest[] = ['body-rows', ''];
        }
        $partitioned = $bodies !== [] && (
            count($bodies) > 1 || $bodies[0]->dataRows === 0 || $bodies[0]->headerRows > 0
            || $bodies[0]->rowHeadColumns !== null
        );
        $bodyHeaders = false;
        if ($partitioned) {
            $rest[] = ['body-rows', implode(',', array_column($bodies, 'dataRows'))];
            if (array_filter($bodies, static fn (TableBodyRows $body): bool => $body->headerRows > 0) !== []) {
                $rest[] = ['body-header-rows', implode(',', array_column($bodies, 'headerRows'))];
                $bodyHeaders = true;
            }
            if (array_filter($bodies, static fn (TableBodyRows $body): bool => $body->rowHeadColumns !== null) !== []) {
                $columns = array_map(
                    static fn (TableBodyRows $body): string => $body->rowHeadColumns === null ? '' : (string)$body->rowHeadColumns,
                    $bodies,
                );
                $rest[] = ['body-header-cols', implode(',', $columns)];
            }
        }
        $head = $counts[NodeType::TableHead->value];
        if ($delimited) {
            if ($this->delimitedHeadKey($path, $counts)) {
                $keys[] = ['header-rows', (string)$head];
            }
        } else {
            // C2-W-066: the count is written wherever the written marks and keys give another head (C2-B-178, C2-B-187).
            $foot = $this->shape->writesNoBody($node, $keptBody, $rest) ? $counts[NodeType::TableFoot->value] : 0;
            if ($this->shape->markedHead($groups, $bodyHeaders, $foot) !== $head) {
                $keys[] = ['header-rows', (string)$head];
            }
        }

        return [...$keys, ...$rest];
    }

    /**
     * Whether a delimited table writes its head count: where it is not the default, or the sidecar records it.
     *
     * @param string $path
     * @param array<string, int> $counts
     */
    private function delimitedHeadKey(string $path, array $counts): bool
    {
        $head = $counts[NodeType::TableHead->value];

        return $head !== min(1, array_sum($counts)) || $this->w->entry($path)?->headerRows === $head;
    }

    /**
     * C2-B-211, C2-B-212: alignment and width lists from the column fields, up to the last column that sets one.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function columnKeys(Node $node, string $path): array
    {
        $aligns = [];
        $valigns = [];
        $widths = [];
        foreach ($this->w->read->columns($node) as $index => $column) {
            $aligns[] = $this->w->read->align($column) ?? '';
            $valign = $this->w->read->valign($column) ?? '';
            if ($valign === 'baseline') {
                $this->w->lose($path . '/columns/' . $index, 'table_column', 'valign');
                $valign = '';
            }
            $valigns[] = $valign;
            $width = $this->w->read->width($column);
            $widths[] = $width === null ? '' : $this->percent($width);
            // C2-W-117: a width that no decimal percentage reads back as keeps its nearest entry and is reported.
            if ($width !== null && (float)end($widths) / 100 !== $width) {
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param bool $prewritten
     *
     * @return void
     */
    public function write(Node $node, string $path, string $prefix, bool $prewritten): void
    {
        // A table in a cell is written while the rows of the table around it are.
        $outer = $this->spans;
        $outerKeeps = $this->keepsBodyKey;
        $outerCovered = $this->covered;
        $this->spans = SpanMarks::of($this->w->read, $node, $path);
        try {
            $this->table($node, $path, $prefix, $prewritten);
        } finally {
            $this->spans = $outer;
            $this->keepsBodyKey = $outerKeeps;
            $this->covered = $outerCovered;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param bool $prewritten
     *
     * @return void
     */
    private function table(Node $node, string $path, string $prefix, bool $prewritten): void
    {
        $format = $this->w->entry($path)?->sourceFormat;
        $delimited = $this->shape->writesDelimited($node, $format, $this->spans !== null);
        if (!$delimited && $this->w->read->columns($node) === [] && $this->shape->hasEmptyRow($node)) {
            $this->w->lose($path, 'table', 'columns');
        }
        $this->spanCounts($node, $path);
        if ($delimited) {
            $this->delimited($node, $path, $prefix, $format === SourceFormat::Tsv ? SourceFormat::Tsv : SourceFormat::Csv, $prewritten);

            return;
        }
        $attributeLine = $this->attributeLine($node, $path);
        if (!$prewritten && $attributeLine !== '') {
            $this->w->emit($prefix, $attributeLine);
        }
        $this->keepsBodyKey = $this->shape->keepsBodyKey($node) && !$this->shape->bodyKeysUnspellable($node);
        $outerTicks = $this->w->text->enterTable();
        $lines = $this->placedLines($node, $path);
        $openTicks = $this->w->text->leaveTable($outerTicks);
        $written = [];
        foreach ($this->w->alignTables ? self::aligned($lines) : $lines as $line) {
            $written[] = $line instanceof TableLine ? $line->joined() : $line;
            $this->w->emit($prefix, end($written));
        }
        // A backtick left to the rounds can still move a row to another group; the rounds report what stays lost.
        if (!$openTicks) {
            $this->loseUnreadGroup($node, $path, $attributeLine, $written);
        }
    }

    /**
     * The lines of a pipe table with each fragment of a covered row below that row, or in the row of its cell where that
     * would split a line otherwise (C2-B-169).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\TableLine|string>
     */
    private function placedLines(Node $node, string $path): array
    {
        $points = $this->w->wrapPoints;
        $starts = $this->w->wrapStarts;
        $losses = $this->w->markLosses();
        $this->covered = new CoveredRows($this->w, $node, $path, $this->spans);
        $this->movedCells = false;
        $lines = $this->lines($node, $path);
        if (!$this->movedCells) {
            return $lines;
        }
        $this->w->wrapPoints = $points;
        $this->w->wrapStarts = $starts;
        $this->w->rollBackLosses($losses);
        $this->covered = new CoveredRows($this->w, $node, $path, $this->spans, true);

        return $this->lines($node, $path);
    }
}
