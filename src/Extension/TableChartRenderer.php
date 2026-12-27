<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use InvalidArgumentException;
use LogicException;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Option\RenderMode;
use function count;
use function in_array;

/**
 * The figure of `carve.tableChart`, or the table as the core writes it with a report of why no chart was drawn (C2-X-091).
 *
 * @internal
 */
final readonly class TableChartRenderer implements NeedsHostServices
{
    /**
     * C2-H-062: the figure holds the caption, so it takes these keys of the table.
     *
     * @var list<string>
     */
    private const FIGURE_KEYS = ['lang', 'dir'];

    /**
     * @param string|null $summary The `<summary>` of the `<details>` that holds the table; null writes the table open.
     * @param (\Closure(string): string)|null $build The HTML of the chart from its JSON; null writes the script element.
     * @param \MarkupCarve\Carve\Extension\HostServices|null $services
     */
    public function __construct(private ?string $summary, private ?Closure $build = null, private ?HostServices $services = null)
    {
    }

    public function withServices(HostServices $services): NodeRenderer
    {
        return new self($this->summary, $this->build, $services);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function render(Node $node, RenderHost $host): OutputNode
    {
        $table = $node instanceof BlockExtension ? $node->slots?->items['table'][0] ?? null : null;
        if (!$node instanceof BlockExtension || !$table instanceof Table) {
            throw new InvalidArgumentException(TableChart::NAME . ' holds one table');
        }
        $services = $this->services ?? throw new LogicException(TableChart::NAME . ' renders in an engine only');
        $chart = new ChartTable($table, $services);
        // Checked here, not in the transform: a later transform may change the table, and a note without a use is not rendered.
        $refusal = $chart->refusal();
        if ($refusal !== null) {
            [$at, $reason] = $refusal;
            $services->reportCoreOutput(TableChart::NAME, $at, TableChart::NAME . ' kept the table without a chart: ' . $reason);

            return $host->blocks([$table], $host->blockDepth);
        }
        $name = $chart->caption();
        $marker = $node->withAttrs(new Attributes(null, ['chart'], [['role', 'img'], ['aria-label', $name === '' ? 'chart' : $name]]));
        $line = "\n" . str_repeat('  ', $host->blockDepth);

        return new Element('figure', $host->attributes($this->figure($table), AttributeMode::Block), [
            ...$this->caption($table->caption, $host, $line . '  '),
            new Text($line . '  '),
            new Element('div', $host->attributes($marker), [new Raw($this->marker($chart->json()))]),
            ...$this->table($this->bare($table), $host, $line . '  '),
            new Text($line),
        ]);
    }

    private function marker(string $json): string
    {
        return $this->build !== null ? ($this->build)($json)
            : '<script type="application/json">' . str_replace(['</', '<!--'], ['<\\/', '<\\u0021--'], $json) . '</script>';
    }

    private function figure(Table $table): Table
    {
        $pairs = [];
        foreach ($table->attrs->keyValues ?? [] as $pair) {
            if (in_array(strtolower($pair[0]), self::FIGURE_KEYS, true)) {
                $pairs[] = $pair;
            }
        }

        return $table->withAttrs(new Attributes($table->attrs?->id, ['chart-figure'], $pairs === [] ? null : $pairs));
    }

    private function bare(Table $table): Table
    {
        $attrs = AuthorAttrs::without($table->attrs, self::FIGURE_KEYS)?->withId(null);

        return $table->withAttrs($attrs)->withCaption(null)->withLang(null)->withDir(null);
    }

    /**
     * C2-H-065: one paragraph is written bare, as in the caption of a table without the extension.
     *
     * @return list<\MarkupCarve\Carve\Extension\Output\OutputNode>
     */
    private function caption(?Caption $caption, RenderHost $host, string $line): array
    {
        if ($caption === null) {
            return [];
        }
        $blocks = array_values(array_filter($caption->children, static fn (object $block): bool => !$block instanceof Comment));
        $body = count($blocks) === 1 && $blocks[0] instanceof Paragraph && $blocks[0]->caption === null
            ? [$host->inlines($blocks[0]->children)]
            : [new Text("\n"), $host->blocks($blocks, $host->blockDepth + 2), new Text($line)];

        return [new Text($line), new Element('figcaption', $host->attributes($caption), $body)];
    }

    /**
     * @return list<\MarkupCarve\Carve\Extension\Output\OutputNode>
     */
    private function table(Table $table, RenderHost $host, string $line): array
    {
        if ($this->summary === null) {
            return [new Text("\n"), $host->blocks([$table], $host->blockDepth + 1)];
        }

        return [
            new Text($line), new Element('details', $host->mode === RenderMode::Static ? [new Attribute('open', true)] : [], [
                new Text($line . '  '),
                new Element('summary', [], [new Text($this->summary)]),
                new Text("\n"),
                $host->blocks([$table], $host->blockDepth + 2),
                new Text($line),
            ]),
        ];
    }
}
