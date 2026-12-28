<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use function count;
use function in_array;

/**
 * C2-X-091: a table read as the labels and the data series of a chart.
 *
 * @internal
 */
final class ChartTable
{
    /**
     * @var list<string>
     */
    private const TYPES = ['bar', 'line', 'pie'];

    /**
     * The JSON number grammar without an exponent, so the authored digits are copied as they are.
     *
     * @var string
     */
    private const NUMBER = '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D';

    /**
     * C2-H-172: the controls that the table does not show either.
     *
     * @var string
     */
    private const BIDI = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private readonly string $chart;

    /**
     * Every row by its number from 1, those of the foot among them.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\TableRow>
     */
    private array $rows = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Node\TableRow>
     */
    private array $head = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Node\TableRow>
     */
    private array $body = [];

    public function __construct(private readonly Table $table, private readonly HostServices $services)
    {
        $this->chart = AuthorAttrs::value($table->attrs, 'chart') ?? '';
        foreach ($table->children as $group) {
            $rows = $group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot ? $group->children : [];
            foreach ($rows as $row) {
                if ($row instanceof TableRow) {
                    $this->add($group, $row);
                }
            }
        }
    }

    private function add(Node $group, TableRow $row): void
    {
        $number = count($this->rows) + 1;
        $this->rows[$number] = $row;
        // `body-header-rows` makes header rows that stand in a body.
        if ($group instanceof TableHead || ($group instanceof TableBody && $this->isHeader($row))) {
            $this->head[$number] = $row;
        } elseif ($group instanceof TableBody) {
            $this->body[$number] = $row;
        }
    }

    private function isHeader(TableRow $row): bool
    {
        foreach ($this->cells($row) as $cell) {
            if (!$cell->header) {
                return false;
            }
        }

        return true;
    }

    /**
     * The first node that breaks a condition of the chart and the reason, or null for a table that can be drawn.
     *
     * @return array{\MarkupCarve\Carve\Ast\Node, string}|null
     */
    public function refusal(): ?array
    {
        if (!in_array($this->chart, self::TYPES, true)) {
            return [$this->table, 'the chart type is not one of ' . implode(', ', self::TYPES)];
        }

        return $this->mergedCell() ?? $this->badShape() ?? $this->badContent();
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Node, string}|null
     */
    private function mergedCell(): ?array
    {
        foreach ($this->rows as $number => $row) {
            foreach ($this->cells($row) as $column => $cell) {
                if ($cell->span !== null || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1) {
                    return $this->at($number, $column, $cell, 'is a merged cell');
                }
            }
        }

        return null;
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Node, string}|null
     */
    private function badShape(): ?array
    {
        $rows = array_values($this->head);
        $header = $rows[0] ?? null;
        if ($header === null) {
            return [$this->table, 'the table has no header row'];
        }
        if (isset($rows[1])) {
            return [$rows[1], 'the table has more than one header row'];
        }
        $cells = $this->cells($header);
        if (count($cells) < 2) {
            return [$header, 'the table has no data column'];
        }
        if ($this->chart === 'pie' && isset($cells[2])) {
            return [$cells[2], 'row ' . array_key_first($this->head) . ', column 3 is a second data column of a pie chart'];
        }
        if ($this->body === []) {
            return [$this->table, 'the table has no data row'];
        }
        foreach ($this->body as $number => $row) {
            if (count($row->children) !== count($cells)) {
                return [$row, "row {$number} has another number of cells than the header row"];
            }
        }

        return null;
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Node, string}|null
     */
    private function badContent(): ?array
    {
        foreach ($this->rows as $number => $row) {
            $isHeader = isset($this->head[$number]);
            if (!$isHeader && !isset($this->body[$number])) {
                continue;
            }
            foreach ($this->cells($row) as $column => $cell) {
                $reason = match (true) {
                    // The corner cell names no series.
                    $isHeader && $column === 0 => null,
                    $isHeader || $column === 0 => $this->isBlank($this->name($cell)) ? 'has no text for the chart' : null,
                    default => $this->badValue($cell),
                };
                if ($reason !== null) {
                    return $this->at($number, $column, $cell, $reason);
                }
            }
        }

        return null;
    }

    private function badValue(TableCell $cell): ?string
    {
        $value = $this->value($cell);
        if ($value === '') {
            return 'is empty';
        }

        return $value !== null && preg_match(self::NUMBER, $value) === 1 ? null : 'is not a plain number';
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Node, string}
     */
    private function at(int $number, int $column, TableCell $cell, string $reason): array
    {
        return [$cell, sprintf('row %d, column %d %s', $number, $column + 1, $reason)];
    }

    /**
     * The Chart.js configuration of a table without a refusal. Text enters it as string values only, never as a key.
     */
    public function json(): string
    {
        $labels = [];
        $columns = [];
        foreach ($this->body as $row) {
            foreach ($this->cells($row) as $column => $cell) {
                if ($column === 0) {
                    $labels[] = $this->quoted($this->name($cell));
                } else {
                    $columns[$column][] = $this->value($cell);
                }
            }
        }
        $datasets = [];
        foreach ($this->head as $row) {
            foreach (array_slice($this->cells($row), 1, preserve_keys: true) as $column => $cell) {
                $datasets[] = '{"label":' . $this->quoted($this->name($cell)) . ',"data":[' . implode(',', $columns[$column] ?? []) . ']}';
            }
        }

        return '{"type":' . $this->quoted($this->chart) . ',"data":{"labels":[' . implode(',', $labels) . '],"datasets":['
            . implode(',', $datasets) . ']}}';
    }

    private function quoted(string $text): string
    {
        return json_encode($text, self::JSON);
    }

    /**
     * The accessible name of the chart: the text of its caption.
     */
    public function caption(): string
    {
        $parts = [];
        foreach ($this->table->caption->children ?? [] as $block) {
            if ($block instanceof Paragraph || $block instanceof Heading) {
                $parts[] = $this->services->writtenText($block->children);
            }
        }

        return $this->trimmed(implode(' ', $parts));
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node\TableCell>
     */
    private function cells(TableRow $row): array
    {
        return array_values(array_filter($row->children, static fn (Node $cell): bool => $cell instanceof TableCell));
    }

    /**
     * The text of a cell that holds text alone, or null: markup such as a deletion would make the value a guess.
     */
    private function value(TableCell $cell): ?string
    {
        $value = '';
        foreach ($cell->children as $block) {
            $part = $block instanceof CellParagraph ? $this->bare($block->children) : null;
            if ($part === null) {
                return null;
            }
            $value .= $part;
        }

        return $value;
    }

    /**
     * The text of inlines that are text alone, also where `roundtrip` marks it as a snippet use.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function bare(array $nodes): ?string
    {
        $value = '';
        foreach ($nodes as $node) {
            $part = match (true) {
                $node instanceof Text => $node->value,
                $node instanceof Span && $node->attrs === null && $this->services->holdsSnippet($node) => $this->bare($node->children),
                default => null,
            };
            if ($part === null) {
                return null;
            }
            $value .= $part;
        }

        return $value;
    }

    /**
     * The plain text of a cell.
     */
    private function name(TableCell $cell): string
    {
        $parts = [];
        foreach ($cell->children as $block) {
            $parts[] = $block instanceof CellParagraph ? $this->services->writtenText($block->children) : $this->blockText($block);
        }

        return (string)preg_replace(self::BIDI, '', implode(' ', $parts));
    }

    /**
     * The texts and titles inside a block that a transform put in a cell.
     */
    private function blockText(Node $block): string
    {
        $parts = [];
        foreach ((new NodeWalker($block))->all() as $node) {
            $inlines = match (true) {
                $node instanceof Admonition, $node instanceof CodeBlock, $node instanceof Directive, $node instanceof Div => $node->title,
                $node instanceof Paragraph, $node instanceof Heading, $node instanceof Line, $node instanceof CellParagraph,
                $node instanceof DefinitionTerm, $node instanceof LeafExtension => $node->children,
                default => null,
            };
            $text = $inlines === null ? '' : $this->trimmed($this->services->writtenText($inlines));
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode(' ', $parts);
    }

    private function isBlank(string $text): bool
    {
        return trim($text) === '' || $this->trimmed($text) === '';
    }

    private function trimmed(string $text): string
    {
        return (string)preg_replace('/\A\p{White_Space}+|\p{White_Space}+\z/u', '', $text);
    }
}
